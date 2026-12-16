<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\FinancialLedgerEntry;
use App\Models\Commercial\NotificationLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Stripe\StripeClient;
use UnexpectedValueException;

/**
 * Makes a drafted Phase 7 invoice into a presented document, once.
 *
 * Finalization is the point at which a number is consumed, the ledger recognises a receivable and a customer
 * can be told they owe money, so everything that could still be wrong has to be checked before it happens:
 * a document whose Stripe sync failed is refused, a calculation with an unapproved tax treatment is refused,
 * and a stored document that no longer agrees with the live computation is refused rather than quietly
 * re-priced. Nothing here is reversible; corrections go through a credit note.
 *
 * Stripe is finalized outside the database transaction and the rows are only written once it has answered, so
 * a slow or failed remote call never holds a lock on financial rows and never leaves a locally-finalized
 * document that Stripe has never heard of.
 */
class InvoiceFinalizationService
{
    /** Which revenue account a charge type earns. An unmapped charge type is never guessed at. */
    private const REVENUE_ACCOUNTS = FinancialLedgerService::REVENUE_ACCOUNTS;

    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly InvoiceCalculationService $calculator,
        private readonly DocumentNumberService $numbers,
        private readonly FinancialLedgerService $ledger,
        private readonly HubBookingFeeService $hubFees,
        private readonly InvoicePdfService $pdf,
    ) {
    }

    /**
     * Finalize a document and post its issuance movement.
     *
     * @return array{document: BusinessInvoice, zero_value: bool, ledger: int, number: string|null, notification: bool}
     */
    public function finalize(BusinessInvoice $document, ?StripeClient $stripe = null, bool $notify = true): array
    {
        $this->gates->require('invoice_ledger', 'finalizing invoice ' . $document->id);

        if ($document->isFinalized()) {
            return ['document' => $document, 'zero_value' => false, 'ledger' => 0, 'number' => $document->number, 'notification' => false];
        }

        $subscription = $document->subscription;
        if ($subscription === null) {
            throw new UnexpectedValueException('Invoice ' . $document->id . ' has no subscription, so its period cannot be verified.');
        }

        $this->assertPresentable($document);
        $calculation = $this->assertStillAgrees($document, $subscription);

        $zero = $calculation->totalMinor() <= 0;
        $remote = null;

        if ($stripe !== null && $document->stripe_invoice_id) {
            // Held with auto_advance off: the existing collection scheduler stays the only thing that charges a
            // recurring invoice, and a zero-value cycle is never charged at all.
            $remote = $stripe->invoices->finalizeInvoice($document->stripe_invoice_id, ['auto_advance' => false],
                ['idempotency_key' => 'motonos-p7-finalize-' . $document->id]);
        }

        $result = DB::transaction(function () use ($document, $subscription, $calculation, $zero, $remote, $notify) {
            $this->adoptRemote($document, $remote);

            $document->forceFill([
                'status' => $zero ? 'paid' : 'open',
                // The payment lane only ever holds the four approved states, all of which describe money that is
                // still owed. Whether a document is settled is what `status` says, so a zero-value cycle is
                // closed through status = paid and its lane is left alone rather than inventing a fifth state.
                'payment_state' => $document->payment_state ?: 'payment_pending',
                'finalized_at' => now(),
                'issued_at' => $document->issued_at ?? now(),
                'remaining_minor' => $zero ? 0 : max(0, (int) $document->total_minor - (int) $document->paid_minor),
                'paid_minor' => $zero ? (int) $document->total_minor : (int) $document->paid_minor,
                'currency' => strtoupper($calculation->currency),
            ])->save();

            // The number is consumed here, not at draft time: an abandoned draft must not burn a number, and a
            // document Stripe has already named is never given a competing second one.
            if (!$document->number) {
                $document->forceFill([
                    'number' => $this->numbers->next('invoice', CarbonImmutable::instance($document->issued_at)),
                    'number_source' => 'motono',
                ])->save();
            }

            $posted = $this->postIssuance($document, $calculation, $zero);
            $this->settleCredits($document, $calculation);

            // The hub fee ledger is told the invoice exists before the PDF, so a fee can never be presented as
            // uncollected on a document that has already billed it.
            $this->hubFees->confirmInvoiceFinalized((string) $document->stripe_invoice_id);

            $path = $this->pdf->store($document);
            if ($path !== null) {
                $document->forceFill(['document_path' => $path])->save();
            }

            return ['ledger' => $posted, 'notification' => $notify ? $this->queueNotification($document) : false];
        });

        return [
            'document' => $document->refresh(),
            'zero_value' => $zero,
            'number' => $document->number,
            'ledger' => $result['ledger'],
            'notification' => $result['notification'],
        ];
    }

    /**
     * A document can only be presented when nothing about it is still unresolved. Each refusal names the thing
     * an operator has to fix, because a blocked finalize that explains nothing is worse than no gate at all.
     */
    private function assertPresentable(BusinessInvoice $document): void
    {
        if ($document->sync_status === 'sync_failed') {
            throw new UnexpectedValueException(
                'Invoice ' . $document->id . ' does not agree with Stripe and cannot be finalized. Differences: '
                . implode(' ', (array) $document->sync_notes ?: ['Stripe reconciliation outstanding.'])
            );
        }

        if ($document->sync_status === 'pending_sync') {
            throw new UnexpectedValueException(
                'Invoice ' . $document->id . ' has not been reconciled with Stripe yet; run the sync before finalizing.'
            );
        }

        if ($document->needs_review) {
            throw new UnexpectedValueException('Invoice ' . $document->id . ' is flagged for review and cannot be finalized.');
        }
    }

    /** Recompute the period and refuse to present a document whose figures no longer match it. */
    private function assertStillAgrees(BusinessInvoice $document, BusinessSubscription $subscription): InvoiceCalculationResult
    {
        $calculation = $this->calculator->calculate(
            $subscription,
            CarbonImmutable::instance($document->period_start),
            CarbonImmutable::instance($document->period_end),
            false,
            [
                'invoice_reference' => (string) $document->stripe_invoice_id,
                // The draft claimed its debit notes when it was produced, so the recomputation has to see them too;
                // without this the document would refuse to finalize against a charge it is itself collecting.
                'collecting_invoice_id' => (int) $document->id,
                'include_credits' => $this->gates->open('auto_collect'),
            ]
        );

        if (!$calculation->isFinalizable()) {
            throw new UnexpectedValueException(
                'Invoice ' . $document->id . ' cannot be finalized: ' . implode(' ', $calculation->blockers())
            );
        }

        $stored = [
            'subtotal_minor' => (int) $document->subtotal_minor,
            'discount_minor' => (int) $document->discount_minor,
            'net_minor' => (int) $document->net_minor,
            'tax_minor' => (int) $document->tax_minor,
            'total_minor' => (int) $document->total_minor,
            'credit_applied_minor' => (int) $document->credit_applied_minor,
        ];
        $current = [
            'subtotal_minor' => $calculation->subtotalMinor(),
            'discount_minor' => $calculation->discountMinor(),
            'net_minor' => $calculation->netMinor(),
            'tax_minor' => $calculation->taxMinor(),
            'total_minor' => $calculation->totalMinor(),
            'credit_applied_minor' => $calculation->creditAppliedMinor(),
        ];
        if ($stored !== $current) {
            $drift = [];
            foreach ($current as $field => $value) {
                if ($value !== $stored[$field]) {
                    $drift[] = $field . ' ' . $stored[$field] . ' -> ' . $value;
                }
            }
            throw new UnexpectedValueException(
                'Invoice ' . $document->id . ' no longer matches its source data (' . implode(', ', $drift)
                . '). Re-generate the document instead of finalizing a stale one.'
            );
        }

        if ($document->calculation_reference !== $calculation->reference()) {
            // Same totals from different lines is still a different document, and presenting it would make the
            // stored lines disagree with the printed ones.
            throw new UnexpectedValueException(
                'Invoice ' . $document->id . ' was computed from ' . $document->calculation_reference . ' but the period now computes '
                . $calculation->reference() . '. Re-generate the document instead of finalizing a stale one.'
            );
        }

        return $calculation;
    }

    /**
     * The issuance movement: what the customer owes, what was earned and what VAT is due, all from the figures
     * stored on the lines rather than recomputed from the catalogue.
     *
     * @return int the number of ledger rows posted (a replay posts nothing new)
     */
    private function postIssuance(BusinessInvoice $document, InvoiceCalculationResult $calculation, bool $zero): int
    {
        $revenue = $vat = [];
        foreach ($calculation->lines as $line) {
            $account = self::REVENUE_ACCOUNTS[$line['charge_type']] ?? null;
            if ($account === null) {
                throw new UnexpectedValueException('Charge type ' . $line['charge_type'] . ' has no approved revenue account.');
            }
            $revenue[$account] = ($revenue[$account] ?? 0) + (int) $line['net_amount'];

            if ((int) $line['tax_amount'] > 0) {
                $key = $line['tax_classification'] . ':' . $line['tax_rate_bps'];
                $vat[$key] ??= ['amount' => 0, 'classification' => (string) $line['tax_classification'], 'rate_bps' => (int) $line['tax_rate_bps']];
                $vat[$key]['amount'] += (int) $line['tax_amount'];
            }
        }

        $group = 'invoice:' . $document->id . ':issued';
        $entries = [];

        // A zero-value cycle earns nothing and owes nothing, so there is no movement to record. Posting zero
        // rows would make the statement show a document that has no financial effect.
        if (!$zero) {
            $entries[] = $this->entry($document, 'receivable', (int) $calculation->totalMinor(), 1, null, null, $group, 'Invoice total raised');
        }

        foreach ($revenue as $account => $amount) {
            if ($amount > 0) {
                $entries[] = $this->entry($document, $account, $amount, 1, null, null, $group, 'Revenue recognised on invoice ' . $document->id);
            }
        }
        foreach ($vat as $key => $bucket) {
            $entries[] = $this->entry($document, 'vat_control', $bucket['amount'], 1, $bucket['classification'], $bucket['rate_bps'], $group, 'Output VAT on invoice ' . $document->id);
        }

        if (!$entries) {
            return 0;
        }

        $this->ledger->postGroup($group, $entries);

        return FinancialLedgerEntry::query()->where('entry_group', $group)->count();
    }

    /**
     * Account credit settles the invoice; it is a payment, so it moves the receivable and the customer's credit
     * balance and never touches revenue or VAT.
     */
    private function settleCredits(BusinessInvoice $document, InvoiceCalculationResult $calculation): void
    {
        foreach ($calculation->payments() as $index => $payment) {
            $amount = (int) $payment['amount_minor'];
            if ($amount <= 0) {
                continue;
            }

            $group = 'invoice:' . $document->id . ':credit-applied';
            $this->ledger->postGroup($group, [
                $this->entry($document, 'receivable', $amount, -1, null, null, $group, 'Account credit applied to invoice ' . $document->id, 'business_credit', [
                    'source' => $payment['type'] ?? 'business_credit',
                ]),
                [
                    'idempotency_key' => $group . ':credit:' . $index,
                    'business_id' => (int) $document->business_id,
                    'document_type' => 'business_credit',
                    'account' => 'customer_credit',
                    'sign' => -1,
                    'amount_minor' => $amount,
                    'currency' => strtoupper($calculation->currency),
                    'description' => 'Credit consumed by invoice ' . $document->id,
                ],
            ]);
        }
    }

    /**
     * @param array<string, mixed>|null $remote
     */
    private function adoptRemote(BusinessInvoice $document, ?object $remote): void
    {
        if ($remote === null) {
            return;
        }

        $document->forceFill([
            'number' => $remote->number ?: $document->number,
            'number_source' => $remote->number ? 'stripe' : $document->number_source,
            'hosted_invoice_url' => $remote->hosted_invoice_url ?? $document->hosted_invoice_url,
            'invoice_pdf' => $remote->invoice_pdf ?? $document->invoice_pdf,
            'due_date' => isset($remote->due_date) ? CarbonImmutable::createFromTimestampUTC($remote->due_date) : $document->due_date,
            'paid_minor' => (int) ($remote->amount_paid ?? $document->paid_minor),
            'stripe_updated_at' => now(),
        ])->save();
    }

    /**
     * Claim the right to notify before anything is sent: the unique (event, document_type, document_id) key means
     * a replayed webhook or a retried job cannot email the same invoice twice.
     */
    private function queueNotification(BusinessInvoice $document): bool
    {
        $claimed = NotificationLog::query()->insertOrIgnore([
            'event' => 'invoice.finalized',
            'document_type' => 'invoice',
            'document_id' => (int) $document->id,
            'business_id' => (int) $document->business_id,
            'channel' => 'email',
            'status' => 'queued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $claimed > 0;
    }

    /** @return array<string, mixed> one ledger entry, always tied to the document that caused it */
    private function entry(BusinessInvoice $document, string $account, int $amount, int $sign, ?string $classification, ?int $rateBps, string $group, string $description, ?string $documentType = null, array $metadata = []): array
    {
        $entry = [
            'idempotency_key' => $group . ':' . $account . ':' . ($classification ?: 'any') . ':' . ($rateBps ?? 0),
            'entry_group' => $group,
            'business_id' => (int) $document->business_id,
            'business_subscription_id' => (int) $document->business_subscription_id,
            'invoice_id' => (int) $document->id,
            'document_type' => $documentType ?? 'invoice',
            'document_id' => (int) $document->id,
            'account' => $account,
            'sign' => $sign,
            'amount_minor' => abs($amount),
            'currency' => strtoupper((string) $document->currency),
            'service_period_start' => $document->period_start,
            'service_period_end' => $document->period_end,
            'description' => $description,
        ];

        if ($classification !== null) {
            $entry['tax_classification'] = $classification;
            $entry['tax_rate_bps'] = (int) $rateBps;
        }
        if ($metadata) {
            $entry['metadata'] = $metadata;
        }

        return $entry;
    }
}
