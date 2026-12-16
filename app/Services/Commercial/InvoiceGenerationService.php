<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\InvoiceItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stripe\StripeClient;
use UnexpectedValueException;

/**
 * Turns a computed billing period into a Motonos invoice document that exists in the database.
 *
 * It deliberately stops short of finalizing anything: finalization is what makes a document legally
 * presented, so it belongs in InvoiceFinalizationService, after Stripe has agreed with the numbers. This
 * service therefore writes a draft, reserves the source rows so they cannot be invoiced twice, and asks
 * Stripe to carry the same money. Nothing here posts to the ledger, because a draft that is abandoned
 * must leave no receivable behind.
 *
 * The recurring invoice is never invented a second time. When the subscription already has a Stripe
 * invoice for the period - which is what the existing collection path and webhook produce - that invoice
 * is adopted. Only a document with no Stripe equivalent at all gets a fresh Stripe draft.
 */
class InvoiceGenerationService
{
    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialSettings $settings,
        private readonly InvoiceCalculationService $calculator,
        private readonly HubBookingFeeService $hubFees,
        private readonly StripeInvoiceSyncService $sync,
    ) {
    }

    /**
     * Compute, reserve, store and sync the cycle document for one billing period.
     *
     * Safe to call repeatedly: the idempotency key means the same period yields the same document, the same
     * Stripe reference means a line is never attached twice, and the reservation of hub fees is itself
     * idempotent per reference.
     *
     * @return array{document: BusinessInvoice, calculation: InvoiceCalculationResult, sync: array<string, mixed>|null}
     */
    public function forSubscription(BusinessSubscription $subscription, StripeClient $stripe, ?object $invoice = null, ?CarbonImmutable $periodStart = null, ?CarbonImmutable $periodEnd = null): array
    {
        $this->gates->require('invoice_ledger', 'generating a subscription invoice');

        if (!$subscription->stripe_customer_id) {
            throw new UnexpectedValueException('Subscription ' . $subscription->id . ' has no Stripe customer, so no invoice can be raised.');
        }

        [$periodStart, $periodEnd] = $invoice === null
            ? $this->calculator->billingPeriod($subscription, $periodStart)
            : [
                $periodStart ?? CarbonImmutable::createFromTimestampUTC($invoice->period_start ?? now()->timestamp, 'UTC'),
                $periodEnd ?? CarbonImmutable::createFromTimestampUTC($invoice->period_end ?? now()->timestamp, 'UTC'),
            ];

        $key = 'p7-invoice-sub-' . $subscription->id . '-' . $periodStart->timestamp;
        $existing = BusinessInvoice::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            // The document was already produced for this period. A finalized one is never re-synced: its numbers
            // are history, and touching it would be an edit rather than a retry.
            if ($existing->isFinalized()) {
                return ['document' => $existing, 'calculation' => $this->recalculate($existing, $subscription), 'sync' => null];
            }

            return $this->syncOnly($stripe, $existing, $invoice ?? $stripe->invoices->retrieve($existing->stripe_invoice_id), $subscription);
        }

        // A stable reference is needed before the calculation runs, because reserving hub fees and attaching
        // Stripe lines both key off it.
        $invoice ??= $this->adoptOrOpen($stripe, $subscription, $periodStart, $periodEnd, $key);

        $calculation = $this->calculator->calculate($subscription, $periodStart, $periodEnd, false, [
            'invoice_reference' => (string) $invoice->id,
            // Applying account credit is a collection decision, not an arithmetic one, so it needs its own gate.
            'include_credits' => $this->gates->open('auto_collect'),
        ]);

        $this->reserve($subscription, $invoice, $calculation);

        $document = DB::transaction(function () use ($subscription, $invoice, $calculation, $key, $periodStart, $periodEnd) {
            $document = BusinessInvoice::query()->updateOrCreate(
                ['stripe_invoice_id' => (string) $invoice->id],
                [
                    'business_subscription_id' => (int) $subscription->id,
                    'business_id' => (int) $subscription->business_id,
                    'number' => $invoice->number ?? null,
                    // Stripe numbers the invoices it raises; a Motonos number is only minted at finalization
                    // when Stripe has not supplied one, so a document never carries two competing numbers.
                    'number_source' => ($invoice->number ?? null) ? 'stripe' : 'motono',
                    'invoice_kind' => 'subscription',
                    'currency' => strtoupper($calculation->currency),
                    'subtotal_minor' => $calculation->subtotalMinor(),
                    'net_minor' => $calculation->netMinor(),
                    'discount_minor' => $calculation->discountMinor(),
                    'tax_minor' => $calculation->taxMinor(),
                    'total_minor' => $calculation->totalMinor(),
                    'paid_minor' => (int) ($invoice->amount_paid ?? 0),
                    'remaining_minor' => max(0, $calculation->totalMinor() - (int) ($invoice->amount_paid ?? 0)),
                    'credit_applied_minor' => $calculation->creditAppliedMinor(),
                    'status' => (string) ($invoice->status ?? 'draft'),
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'issued_at' => isset($invoice->created) ? CarbonImmutable::createFromTimestampUTC($invoice->created) : now(),
                    'due_date' => isset($invoice->due_date) ? CarbonImmutable::createFromTimestampUTC($invoice->due_date) : null,
                    'hosted_invoice_url' => $invoice->hosted_invoice_url ?? null,
                    'invoice_pdf' => $invoice->invoice_pdf ?? null,
                    'supplier_snapshot' => $this->settings->supplierSnapshot(),
                    'customer_snapshot' => $this->customerSnapshot($subscription),
                    'tax_snapshot' => $calculation->taxSnapshot,
                    'sync_status' => 'pending_sync',
                    'payment_state' => 'payment_pending',
                    'calculation_reference' => $calculation->reference(),
                    'idempotency_key' => $key,
                    'needs_review' => !$calculation->isFinalizable(),
                ]
            );

            $this->storeLines($document, $calculation);

            return $document;
        });

        $sync = $this->syncTo($stripe, $document, $invoice, $calculation, $subscription);
        $this->claimDebts($document, $calculation);

        return ['document' => $document, 'calculation' => $calculation, 'sync' => $sync];
    }

    /**
     * Draft the Motonos document for a Stripe invoice that already exists - the renewal draft Stripe raises at
     * the start of a cycle, or one a webhook mirrored. This is the entry point the scheduler uses, and it opens
     * nothing remotely: Phase 7 must never be the thing that creates a second recurring invoice for a period.
     *
     * @return array{document: BusinessInvoice, calculation: InvoiceCalculationResult, sync: array<string, mixed>|null}
     */
    public function forInvoice(StripeClient $stripe, BusinessSubscription $subscription, object $invoice): array
    {
        return $this->forSubscription($subscription, $stripe, $invoice);
    }

    /**
     * Write the computed lines onto a document. Keyed so a retry updates the row it already created instead of
     * adding a second charge for the same source.
     */
    public function storeLines(BusinessInvoice $document, InvoiceCalculationResult $calculation, array $lineIds = []): void
    {
        foreach ($calculation->lines as $index => $line) {
            $reference = 'p7-line-' . $index . '-' . ($line['source_type'] ?? 'item') . '-' . ($line['source_id'] ?? $index);

            $attributes = [
                'invoice_id' => (int) $document->id,
                'source_type' => $line['source_type'] ?? null,
                'source_id' => isset($line['source_id']) ? (int) $line['source_id'] : null,
                'charge_type' => (string) $line['charge_type'],
            ];

            InvoiceItem::query()->updateOrCreate($attributes, [
                'business_id' => (int) $document->business_id,
                'trade_unit_id' => isset($line['trade_unit_id']) ? (int) $line['trade_unit_id'] : null,
                'price_id' => isset($line['price_id']) ? (int) $line['price_id'] : null,
                'quantity' => (int) $line['quantity'],
                'unit_amount' => (int) $line['unit_amount'],
                'original_amount' => (int) $line['original_amount'],
                'discount_rate_bps' => (int) $line['discount_rate_bps'],
                'discount_amount' => (int) $line['discount_amount'],
                'net_amount' => (int) $line['net_amount'],
                'tax_rate_bps' => (int) $line['tax_rate_bps'],
                'tax_classification' => (string) $line['tax_classification'],
                'tax_amount' => (int) $line['tax_amount'],
                'gross_amount' => (int) $line['gross_amount'],
                'currency' => strtoupper((string) ($line['currency'] ?? $calculation->currency)),
                'description' => (string) ($line['description'] ?? $line['charge_type']),
                'service_period_start' => $line['service_period_start'] ?? $document->period_start,
                'service_period_end' => $line['service_period_end'] ?? $document->period_end,
                'stripe_invoice_line_id' => $lineIds[$index] ?? null,
                'metadata' => [
                    'reference' => $reference,
                    'calculation' => $line['calculation'] ?? null,
                    'pricing' => $line['tax']['pricing_mode'] ?? null,
                    'tax_source' => $line['tax_source'] ?? 'computed',
                    'policy_version' => $line['tax']['policy_version'] ?? null,
                    'tax_rate_id' => $line['tax']['rate_id'] ?? null,
                    'needs_approval' => (bool) ($line['tax']['needs_approval'] ?? false),
                    'approval_reason' => $line['tax']['reason'] ?? null,
                    'discount_programme_id' => $line['discount_programme_id'] ?? null,
                ],
            ]);
        }
    }

    /**
     * Claim the source rows the invoice is about, before anything is written. Reserving first is what makes a
     * concurrent settlement or a second invoice attempt produce nothing rather than a duplicate charge.
     */
    private function reserve(BusinessSubscription $subscription, object $invoice, InvoiceCalculationResult $calculation): void
    {
        // Hub fees: the existing ledger transitions accrued -> reserved_for_monthly_invoice per booking and
        // returns the rows it already reserved, so a retry re-presents the same set.
        $this->hubFees->prepareForInvoice(
            (int) $subscription->business_id,
            $calculation->periodStart,
            $calculation->periodEnd,
            (string) $invoice->id
        );

        // Capacity charges are only claimed once the proration gate has been approved, and only if the write
        // side of that ledger exists at all (gap B).
        if ($this->gates->open('mid_period_prorate') && Schema::hasTable('commercial_capacity_charges')) {
            $ids = [];
            foreach ($calculation->lines as $line) {
                if (($line['source_type'] ?? null) === 'capacity_charge') {
                    $ids[] = (int) $line['source_id'];
                }
            }
            if ($ids) {
                DB::table('commercial_capacity_charges')
                    ->whereIn('id', $ids)
                    ->whereNull('stripe_invoice_id')
                    ->update(['stripe_invoice_id' => (string) $invoice->id, 'updated_at' => now()]);
            }
        }

        // Debit notes are not reserved here: claiming one needs the local document id, so it happens in
        // claimDebts once the row exists. Everything above is keyed on the Stripe invoice alone.
    }

    /**
     * Bind outstanding debit notes to the document that is collecting them. The unique
     * (collection_invoice_id, invoice_item_id) key is what makes this a one-time claim: a second invoice cannot
     * collect the same debit note, and the first one keeps the row it already owns.
     */
    private function claimDebts(BusinessInvoice $document, InvoiceCalculationResult $calculation): void
    {
        if (! Schema::hasTable('commercial_debit_notes')) {
            return;
        }

        foreach ($calculation->lines as $line) {
            if (($line['source_type'] ?? null) !== 'debit_note') {
                continue;
            }

            // Keyed on the id column by name: `whereKey()` only exists on an Eloquent builder, and a raw query
            // builder reads any unknown `whereX()` as a dynamic where on a `x` column, so the claim would match
            // nothing and leave the note unclaimed while the invoice still carried its line.
            DB::table('commercial_debit_notes')->where('id', (int) $line['source_id'])
                ->whereNull('collection_invoice_id')
                ->update(['collection_invoice_id' => (int) $document->id, 'status' => 'collecting', 'updated_at' => now()]);
        }
    }

    /**
     * The Stripe invoice for this period. A draft the collection path or a webhook already made is adopted;
     * only a period with no Stripe object at all gets one opened here.
     */
    private function adoptOrOpen(StripeClient $stripe, BusinessSubscription $subscription, CarbonImmutable $periodStart, CarbonImmutable $periodEnd, string $key): object
    {
        $mirror = BusinessInvoice::query()
            ->where('business_subscription_id', $subscription->id)
            ->where('period_start', $periodStart)
            ->where('period_end', $periodEnd)
            ->latest('id')
            ->first();

        if ($mirror !== null && $mirror->idempotency_key === null) {
            return $stripe->invoices->retrieve($mirror->stripe_invoice_id);
        }

        return $stripe->invoices->create([
            'customer' => $subscription->stripe_customer_id,
            'currency' => strtolower($this->settings->currency()),
            'auto_advance' => false,
            'metadata' => [
                'motonos_p7_invoice' => $key,
                'business_id' => (string) $subscription->business_id,
            ],
        ], ['idempotency_key' => $key . '-open']);
    }

    /**
     * Attach the computed lines to Stripe and record whether Stripe agrees. Every Stripe call happens outside a
     * database transaction, so a slow or failing remote never holds a lock on a financial row.
     *
     * @return array<string, mixed>
     */
    private function syncTo(StripeClient $stripe, BusinessInvoice $document, object $invoice, InvoiceCalculationResult $calculation, BusinessSubscription $subscription): array
    {
        if ($calculation->totalMinor() <= 0) {
            // A zero-value cycle has nothing for Stripe to bill; finalization marks it settled without ever
            // asking for a PaymentIntent (section 11/293).
            $this->sync->record($document, [
                'status' => 'synced',
                'differences' => [],
                'expected' => ['subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0],
            ]);
            $this->storeLines($document, $calculation);

            return [
                'attached' => 0,
                'adopted' => 0,
                'skipped' => 0,
                'linked' => [],
                'line_ids' => [],
                'expected' => ['subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0],
                'tax_modes' => [],
                'notes' => ['zero value cycle: nothing is attached to Stripe'],
            ];
        }

        $result = $this->sync->attach($stripe, $invoice, $document, $calculation, $subscription);
        $verification = $this->sync->verify($stripe, (string) $invoice->id, $calculation, $result['expected']);
        $this->sync->record($document, $verification);

        // stripe_invoice_line_id is history, not a gate, so it is written after the verification rather than
        // being part of the decision to block.
        $this->storeLines($document, $calculation, $result['line_ids']);

        return $result + ['verification' => $verification];
    }

    /** A document that already exists but has not been synced yet: re-run only the Stripe side. */
    private function syncOnly(StripeClient $stripe, BusinessInvoice $document, object $invoice, BusinessSubscription $subscription): array
    {
        $calculation = $this->recalculate($document, $subscription, (string) $invoice->id);
        // A retry has to claim its sources just as a first pass does. Source data can appear while the document
        // sits as a draft - a hub fee released back from a failed electronic attempt, for instance - and attaching
        // it without reserving would leave it accrued and still available to a settlement or a second invoice.
        // prepareForInvoice is idempotent per reference, so a plain retry re-presents the same set.
        $this->reserve($subscription, $invoice, $calculation);

        $sync = $this->syncTo($stripe, $document, $invoice, $calculation, $subscription);
        // Only the money columns move, and only on a draft. A retry can find source data that changed while the
        // document was open - a hub fee released back from a failed electronic attempt, for instance - and leaving
        // the header on the old figures would make finalization refuse a document whose lines it just attached.
        $this->applyAmounts($document, $invoice, $calculation);
        // A debit note raised after the first pass is collected by this same document, so its claim has to be
        // made here too; the unique collection key keeps a later invoice from taking the note as well.
        $this->claimDebts($document, $calculation);

        return ['document' => $document, 'calculation' => $calculation, 'sync' => $sync];
    }

    /** Move the stored figures of an un-presented document onto the computation it was just re-synced to. */
    private function applyAmounts(BusinessInvoice $document, object $invoice, InvoiceCalculationResult $calculation): void
    {
        $document->forceFill([
            'currency' => strtoupper($calculation->currency),
            'subtotal_minor' => $calculation->subtotalMinor(),
            'net_minor' => $calculation->netMinor(),
            'discount_minor' => $calculation->discountMinor(),
            'tax_minor' => $calculation->taxMinor(),
            'total_minor' => $calculation->totalMinor(),
            'paid_minor' => (int) ($invoice->amount_paid ?? 0),
            'remaining_minor' => max(0, $calculation->totalMinor() - (int) ($invoice->amount_paid ?? 0)),
            'credit_applied_minor' => $calculation->creditAppliedMinor(),
            'tax_snapshot' => $calculation->taxSnapshot,
            'calculation_reference' => $calculation->reference(),
            // A review flag raised by the sync is never cleared by a re-computation; a fresh blocker always sticks.
            'needs_review' => (bool) $document->needs_review || !$calculation->isFinalizable(),
        ])->save();
    }

    /** The current computation for a stored document's period, with the same gate decisions as generation. */
    private function recalculate(BusinessInvoice $document, BusinessSubscription $subscription, string $reference = ''): InvoiceCalculationResult
    {
        return $this->calculator->calculate(
            $subscription,
            CarbonImmutable::parse($document->period_start, 'UTC'),
            CarbonImmutable::parse($document->period_end, 'UTC'),
            false,
            [
                'invoice_reference' => $reference ?: (string) $document->stripe_invoice_id,
                // A debit note this document already claimed must stay in its totals, or recomputing the period
                // would drop a line the draft carries and finalization would refuse its own document.
                'collecting_invoice_id' => (int) $document->id,
                'include_credits' => $this->gates->open('auto_collect'),
            ]
        );
    }

    /** @return array<string, mixed> who the customer was at issue time, snapshotted so history cannot move */
    private function customerSnapshot(BusinessSubscription $subscription): array
    {
        $business = DB::table('users')->where('id', $subscription->business_id)->first();

        return [
            'business_id' => (int) $subscription->business_id,
            'name' => $business->name ?? null,
            'email' => $business->email ?? null,
            'stripe_customer_id' => (string) $subscription->stripe_customer_id,
            'vat_number' => $business->vat_number ?? null,
        ];
    }
}
