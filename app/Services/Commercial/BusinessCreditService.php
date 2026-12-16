<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessCredit;
use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\CreditApplication;
use App\Models\Commercial\CreditNote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stripe\StripeClient;
use RuntimeException;

/**
 * Account credit: money the business is owed that has not been paid back out.
 *
 * The rule that shapes this service is that a balance is never stored. There is no `remaining_amount` column to
 * edit, because an editable balance and the transactions behind it drift apart the first time two screens write
 * to it. The spendable amount is always the sum of the ledger's customer_credit entries, so "what can I use?" and
 * "why?" have one answer.
 *
 * Applying credit is a settlement, not a discount: it moves the receivable and the customer's credit balance and
 * never touches revenue or VAT. That is also why it needs the collection gate - spending credit is how money
 * stops being owed.
 */
class BusinessCreditService
{
    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialLedgerService $ledger,
        private readonly StripeEventProjectionService $findings,
    ) {
    }

    /**
     * Turn an issued credit note into account credit. Keyed on the note, so a retried issue cannot grant twice:
     * the unique (source_type, credit_note_id) index is the enforcement, not a lookup that could race itself.
     */
    public function grant(CreditNote $note): BusinessCredit
    {
        $this->gates->require('documents', 'granting account credit from credit note ' . $note->id);

        if ((string) $note->status !== 'issued') {
            throw new RuntimeException('Credit note ' . $note->id . ' has not been issued, so it cannot become credit.');
        }

        $amount = (int) $note->total_minor;
        if ($amount <= 0) {
            throw new RuntimeException('A credit note worth nothing cannot create account credit.');
        }

        $existing = BusinessCredit::query()->where('source_type', 'credit_note')->where('credit_note_id', $note->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $creditId = DB::transaction(function () use ($note, $amount) {
            $id = (int) DB::table('commercial_business_credits')->insertGetId([
                'business_id' => (int) $note->business_id,
                'source_type' => 'credit_note',
                'credit_note_id' => (int) $note->id,
                'invoice_id' => $note->invoice_id ? (int) $note->invoice_id : null,
                'currency' => strtoupper((string) $note->currency),
                'original_amount_minor' => $amount,
                'status' => 'available',
                'issued_at' => now(),
                // Decision 7 of the specification: credit does not expire until an expiry policy is approved, so
                // the column exists and stays null rather than carrying an invented default.
                'expires_at' => null,
                'reason' => 'Credit note ' . ($note->number ?: $note->id),
                'created_by' => $note->approved_by ? (int) $note->approved_by : null,
                'metadata' => json_encode([
                    'credit_note_id' => (int) $note->id,
                    'settlement_method' => $note->settlement_method,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->ledger->postGroup('business-credit:' . $id . ':granted', [[
                'idempotency_key' => 'business-credit:' . $id . ':granted',
                'business_id' => (int) $note->business_id,
                'document_type' => 'business_credit',
                'document_id' => $id,
                'invoice_id' => $note->invoice_id ? (int) $note->invoice_id : null,
                'account' => 'customer_credit',
                'sign' => 1,
                'amount_minor' => $amount,
                'currency' => strtoupper((string) $note->currency),
                'description' => 'Account credit granted by credit note ' . ($note->number ?: $note->id),
            ]]);

            return $id;
        });

        $note->forceFill(['business_credit_id' => $creditId])->save();

        return BusinessCredit::query()->findOrFail($creditId);
    }

    /** What the business may spend, derived from the ledger every time. */
    public function available(int $businessId): int
    {
        if (!Schema::hasTable('commercial_financial_ledger')) {
            return 0;
        }

        return max(0, $this->ledger->balance($businessId, 'customer_credit'));
    }

    /**
     * Spend credit against an open invoice. The ledger ceiling is what makes this safe: a receivable may be
     * reduced to zero and no further, so credit cannot be applied twice to the same money even if two requests
     * arrive at once.
     */
    public function apply(BusinessCredit $credit, BusinessInvoice $document, int $amountMinor, AdjustmentActor $actor, ?string $note = null): CreditApplication
    {
        $this->gates->require('auto_collect', 'applying account credit to invoice ' . $document->id);

        if ((int) $credit->business_id !== (int) $document->business_id) {
            throw new RuntimeException('Credit ' . $credit->id . ' belongs to another business and cannot settle this invoice.');
        }

        if (!$document->isFinalized() || $document->status === 'void' || $document->status === 'uncollectible') {
            throw new RuntimeException('Only a presented, unpaid-or-partial invoice can take account credit.');
        }

        if ($amountMinor <= 0) {
            throw new RuntimeException('Applying account credit needs a positive amount.');
        }

        // The dedupe identity is resolved before the balance check, because the two answer different questions. A
        // request that already succeeded is the same settlement arriving again, and refusing it with "only 0 credit
        // is available" would tell an operator that their own applied credit had vanished. Only a genuinely new ask
        // has to be measured against what is left.
        $key = 'p7-credit-apply-' . $credit->id . '-' . $document->id . '-' . $amountMinor;
        $settled = CreditApplication::query()->where('idempotency_key', $key)->first();
        if ($settled !== null && (string) $settled->status === 'applied') {
            return $settled;
        }

        $available = $this->available((int) $credit->business_id);
        if ($amountMinor > $available) {
            throw new RuntimeException("Only {$available} minor units of credit are available; {$amountMinor} was requested.");
        }

        // The application row is written first and the ledger second: the unique key means a retried request
        // lands on the same row, and the ledger group is keyed by it, so the movement cannot be doubled.
        $application = CreditApplication::query()->firstOrCreate(
            ['idempotency_key' => $key],
            [
                'business_credit_id' => (int) $credit->id,
                'business_id' => (int) $credit->business_id,
                'invoice_id' => (int) $document->id,
                'amount_minor' => $amountMinor,
                'currency' => strtoupper((string) $credit->currency),
                'application_date' => now()->toDateString(),
                'status' => 'requested',
                'requested_by' => $actor->id ?: null,
                'note' => $note,
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );

        if ((string) $application->status === 'applied') {
            return $application;
        }

        DB::transaction(function () use ($application, $credit, $document, $amountMinor) {
            $this->ledger->postGroup('credit-application:' . $application->id, [
                [
                    'idempotency_key' => 'credit-application:' . $application->id . ':receivable',
                    'business_id' => (int) $document->business_id,
                    'document_type' => 'invoice',
                    'document_id' => (int) $document->id,
                    'invoice_id' => (int) $document->id,
                    'account' => 'receivable',
                    'sign' => -1,
                    'amount_minor' => $amountMinor,
                    'currency' => strtoupper((string) $document->currency),
                    'description' => 'Account credit settled against invoice ' . ($document->number ?: $document->id),
                ],
                [
                    'idempotency_key' => 'credit-application:' . $application->id . ':credit',
                    'business_id' => (int) $document->business_id,
                    'document_type' => 'business_credit',
                    'document_id' => (int) $credit->id,
                    'account' => 'customer_credit',
                    'sign' => -1,
                    'amount_minor' => $amountMinor,
                    'currency' => strtoupper((string) $document->currency),
                    'description' => 'Credit consumed by invoice ' . ($document->number ?: $document->id),
                ],
            ]);

            // The new total is computed once and used for both columns: reading credit_applied_minor after the
            // fill would leave remaining_minor short by this very application, and an invoice that says it is still
            // owed in full while the ledger says otherwise is the drift this whole service exists to prevent.
            $applied = (int) $document->credit_applied_minor + $amountMinor;

            $application->forceFill([
                'status' => 'applied',
                'applied_at' => now(),
                'updated_at' => now(),
            ])->save();

            $document->forceFill([
                'credit_applied_minor' => $applied,
                'remaining_minor' => max(0, (int) $document->total_minor - $applied - (int) $document->paid_minor),
                'updated_at' => now(),
            ])->save();
        });

        return $application->refresh();
    }

    /**
     * Compare what the ledger says the business is owed against what Stripe says, and report the difference.
     *
     * Stripe's customer balance is negative when the customer is owed money, so the sign is normalised here
     * rather than at the finding. Nothing is corrected: an automatic top-up in either direction would be the
     * platform inventing money.
     *
     * @return array{handled: bool, local_minor: int, stripe_minor: int|null, action: string}
     */
    public function reconcile(StripeClient $stripe, int $businessId): array
    {
        $this->gates->require('invoice_ledger', 'reconciling the credit balance of business ' . $businessId);

        $customer = (string) BusinessSubscription::query()
            ->where('business_id', $businessId)
            ->whereNotNull('stripe_customer_id')
            ->orderByDesc('id')
            ->value('stripe_customer_id');

        if ($customer === '') {
            return ['handled' => false, 'local_minor' => $this->available($businessId), 'stripe_minor' => null, 'action' => 'no_customer'];
        }

        // The amount is read back from Stripe, never taken from a local guess or an event payload.
        $balance = $stripe->customers->retrieve($customer)->balance ?? 0;
        $remote = (int) $balance;
        $stripeCredit = max(0, -$remote);
        $local = $this->available($businessId);

        if ($stripeCredit === $local) {
            return ['handled' => true, 'local_minor' => $local, 'stripe_minor' => $stripeCredit, 'action' => 'agrees'];
        }

        $this->findings->reportFinding('credit', 'business_credit', [
            'business_id' => $businessId,
            'stripe_reference' => $customer,
            'field' => 'customer_credit_balance',
            'local' => (string) $local,
            'remote' => (string) $stripeCredit,
            'severity' => $local > $stripeCredit ? 'critical' : 'warning',
            'detail' => 'Stripe holds a customer credit balance of ' . $stripeCredit . ' minor units for ' . $customer
                . ' but the Motonos ledger has derived ' . $local . '. No balance was adjusted.',
        ]);

        return ['handled' => true, 'local_minor' => $local, 'stripe_minor' => $stripeCredit, 'action' => 'reported_difference'];
    }
}
