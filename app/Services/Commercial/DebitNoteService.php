<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\DebitNote;
use App\Models\Commercial\InvoiceItem;
use App\Models\Commercial\TaxRate;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Charging a customer for something an issued invoice did not collect.
 *
 * Stripe has no debit note object, so the document lives here and is collected one of two ways: as a line on the
 * next consolidated invoice (the planned default of decision 5) or on an invoice of its own. Which one it is, is
 * decided once, at issue, and enforced afterwards - a charge that could be picked up by both lanes would be billed
 * twice, which is precisely the failure this document exists to correct.
 *
 * The most important behaviour is the money this service does not move. A `next_invoice` debit is a promise, not a
 * supply: the revenue, the VAT and the receivable are recognised by InvoiceFinalizationService at the moment the
 * invoice carrying the line is presented, because that invoice is what the customer is actually billed. Posting
 * them here as well would put one charge on the ledger twice and make the statement disagree with both the
 * documents and the bank. Issuing a debit note therefore writes no ledger entries at all; it moves a document into
 * the lane the billing engine reads.
 *
 * VAT comes from the same engine as every other charge and is frozen onto the note when it is drafted. Where the
 * treatment is not approved - tax switched off, an unmapped charge type, no rate in force - the draft is kept and
 * flagged `needs_review` with the reason, because an operator must be able to see the charge they are waiting on,
 * but it cannot be issued: a document that guesses at VAT is a VAT return that guesses.
 */
class DebitNoteService
{
    /** Where the money is collected. `standalone` is drafted but not yet issuable (open decision 5). */
    public const COLLECTIONS = ['next_invoice', 'standalone'];

    /** The same approved reason vocabulary a credit note is held to; free text belongs in the description. */
    public const REASONS = CreditNoteService::REASONS;

    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialSettings $settings,
        private readonly TaxCalculationService $tax,
        private readonly DiscountCalculationService $rounding,
        private readonly DocumentNumberService $numbers,
        private readonly FinancialAdjustmentService $adjustments,
        private readonly PaymentLedgerService $payments,
    ) {
    }

    /**
     * Draft a debit note.
     *
     * `$amountMinor` is the charge as listed, exactly as an invoice line is listed: under tax_exclusive pricing it
     * is the figure VAT is added to, and the stored total is what the customer is eventually asked for.
     *
     * @param array{reason?: string, description?: string, charge_type?: string, collection_method?: string,
     *              invoice_item_id?: int, business_id?: int, idempotency_key?: string, at?: DateTimeInterface|string} $options
     */
    public function raise(?BusinessInvoice $document, int $amountMinor, AdjustmentActor $actor, array $options = []): DebitNote
    {
        $this->gates->require('documents', 'raising a debit note');

        $reason = (string) ($options['reason'] ?? '');
        if (!in_array($reason, self::REASONS, true)) {
            throw new RuntimeException("A debit note needs an approved reason; '{$reason}' is not one of " . implode(', ', self::REASONS) . '.');
        }

        // Decision 5 leaves `standalone` open, but the column exists and an operator may legitimately want to queue
        // a charge for the day that path is approved. What is not allowed is issuing one, which issue() refuses.
        $collection = (string) ($options['collection_method'] ?? 'next_invoice');
        if (!in_array($collection, self::COLLECTIONS, true)) {
            throw new RuntimeException(
                "'" . $collection . "' is not a collection method this platform recognises; a debit note is collected as " . implode(', ', self::COLLECTIONS) . '.'
            );
        }

        $chargeType = (string) ($options['charge_type'] ?? 'adjustment');
        if (!array_key_exists($chargeType, FinancialLedgerService::REVENUE_ACCOUNTS)) {
            throw new RuntimeException(
                "Charge type '{$chargeType}' has no approved revenue account, so a debit note carrying it could not be posted; the approved types are "
                . implode(', ', array_keys(FinancialLedgerService::REVENUE_ACCOUNTS)) . '.'
            );
        }

        if ($amountMinor <= 0) {
            throw new RuntimeException(
                'A debit note needs a positive amount in minor units; reducing what a customer owes is a credit note, never a negative debit.'
            );
        }

        $item = null;
        if (!empty($options['invoice_item_id'])) {
            $item = InvoiceItem::query()->whereKey((int) $options['invoice_item_id'])->first();
            if ($item === null) {
                throw new RuntimeException('Invoice line ' . (int) $options['invoice_item_id'] . ' does not exist, so there is nothing to correct.');
            }
            if ($document !== null && (int) $item->invoice_id !== (int) $document->id) {
                throw new RuntimeException(
                    'Line ' . (int) $item->id . ' belongs to invoice ' . (int) $item->invoice_id . ', not invoice ' . (int) $document->id . '; a debit may only correct a line on the document it names.'
                );
            }
            $document ??= BusinessInvoice::query()->whereKey((int) $item->invoice_id)->first();
        }

        $businessId = (int) ($document?->business_id ?? ($options['business_id'] ?? 0));
        if ($businessId <= 0) {
            throw new RuntimeException('A debit note has to belong to a business; give it the invoice it corrects or the business it charges.');
        }

        if ($document === null && !DB::table('users')->where('id', $businessId)->exists()) {
            throw new RuntimeException("Business {$businessId} does not exist, so no charge can be raised against it.");
        }

        if ($document !== null && !$document->isFinalized()) {
            throw new RuntimeException(
                'Invoice ' . (int) $document->id . ' has not been presented, so it has not undercharged anybody; correct the document after it is issued, not before.'
            );
        }

        // The dedupe identity is resolved before the one-correction-per-line rule, because the two answer different
        // questions. A retried request from the same person for the same correction is that same draft arriving
        // again, and refusing it would turn a double-click into an error message. Only a genuinely different ask on
        // an already-corrected line is the double-billing risk the guard below exists to stop.
        $key = (string) ($options['idempotency_key'] ?? $this->signature($businessId, $amountMinor, $chargeType, $collection, $item, $actor, (string) ($options['description'] ?? '')));

        $existing = DebitNote::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        if ($item !== null && $this->alreadyDebited((int) $item->id)) {
            throw new RuntimeException(
                'Line ' . (int) $item->id . ' already carries an outstanding debit note; finish or void that correction before raising a second one on the same line.'
            );
        }

        $at = $this->moment($options['at'] ?? null);
        $quote = $this->quoteFor($item, $chargeType, $amountMinor, $at);

        return DebitNote::create([
            'business_id' => $businessId,
            'business_subscription_id' => $document && $document->business_subscription_id ? (int) $document->business_subscription_id : null,
            'original_invoice_id' => $document ? (int) $document->id : null,
            'invoice_item_id' => $item ? (int) $item->id : null,
            'reason' => $reason,
            'charge_type' => $chargeType,
            'description' => $options['description'] ?? null,
            'currency' => strtoupper((string) ($document?->currency ?? $this->settings->get('currency', 'GBP'))),
            'net_minor' => $quote['net_minor'],
            'tax_minor' => $quote['tax_minor'],
            'total_minor' => $quote['gross_minor'],
            'tax_rate_bps' => (int) $quote['rate_bps'],
            'tax_classification' => (string) $quote['classification'],
            'collection_method' => $collection,
            'status' => 'draft',
            // An unapproved VAT treatment is visible, not silently zeroed: the operator sees the charge that is
            // waiting on a decision instead of wondering why a figure never appeared.
            'needs_review' => !empty($quote['needs_approval']),
            // `tax_source` says which branch the VAT came from and is written by both quoting paths, so the snapshot
            // carries one provenance key rather than two that can disagree.
            'tax_snapshot' => $quote + ['charge_type' => $chargeType],
            'idempotency_key' => $key,
            'metadata' => [
                'raised_by' => $actor->isPerson() ? $actor->id : null,
                'invoice_number' => $document?->number,
                'supplier' => $this->settings->supplierSnapshot(),
            ],
        ]);
    }

    /** Send a drafted note for approval. Kept here so callers never have to know the lifecycle vocabulary. */
    public function submit(DebitNote $note, AdjustmentActor $actor, ?string $reason = null): string
    {
        return $this->adjustments->submit('debit_note', (int) $note->id, $actor, $reason);
    }

    /**
     * The reason this note would be refused if someone clicked Issue, or null when nothing blocks it. A read-only
     * preview for the detail page - `issue()` re-checks every rule, including the re-quote, and remains the only
     * authority - so an operator is told about an open decision instead of discovering it through a failure.
     */
    public function issueObstacle(DebitNote $note): ?string
    {
        if ($note->collection_method === 'standalone') {
            return 'It is marked for a standalone invoice, and the platform has no approved adjustment-invoice '
                . 'document yet (open decision 5). Collect it on the next consolidated invoice instead.';
        }

        if ($note->needs_review) {
            return 'It needs review: '
                . ((string) (((array) $note->tax_snapshot)['reason'] ?? 'the VAT treatment is not approved')) . '.';
        }

        return null;
    }

    /**
     * Put the charge into the collection lane.
     *
     * No ledger entries are written here on purpose, and the tests assert that: the money a debit note represents
     * is recognised by the invoice that presents it, so an issuance that also posted revenue would double-count it.
     *
     * @return array{note: DebitNote, number: string|null, ledger: int, collection_method: string}
     */
    public function issue(DebitNote $note, ?AdjustmentActor $actor = null): array
    {
        $this->gates->require('documents', 'issuing debit note ' . $note->id);
        $actor ??= AdjustmentActor::system('debit note issue');

        // Already in a lane that bills the customer: a replay changes nothing, writes nothing and mints no number.
        if (in_array((string) $note->status, ['issued', 'collecting', 'collected'], true)) {
            return $this->outcome($note, 0);
        }

        if ((string) $note->status !== 'processing') {
            $this->adjustments->assertStageIs('debit_note', (int) $note->id, ['approved']);
        }

        if ($note->collection_method === 'standalone') {
            throw new RuntimeException(
                'Debit note ' . (int) $note->id . ' is marked for a standalone invoice, and the platform has no approved '
                . 'adjustment-invoice document yet (open decision 5). Collect it on the next consolidated invoice instead.'
            );
        }

        if ($note->needs_review) {
            $reason = (string) (((array) $note->tax_snapshot)['reason'] ?? 'the VAT treatment is not approved');

            throw new RuntimeException("Debit note {$note->id} cannot be issued while it needs review: {$reason}.");
        }

        // Approved does not mean still correct: a draft can sit in the queue for a week, and a row edited in that
        // time must not become a document. The stored listed amount is re-quoted through the same engine.
        $recomputed = $this->requote($note);
        $stored = ['net_minor' => (int) $note->net_minor, 'tax_minor' => (int) $note->tax_minor, 'total_minor' => (int) $note->total_minor];
        if ($stored !== ['net_minor' => $recomputed['net_minor'], 'tax_minor' => $recomputed['tax_minor'], 'total_minor' => $recomputed['gross_minor']]) {
            throw new RuntimeException(
                'Debit note ' . (int) $note->id . ' no longer adds up (' . json_encode($stored) . ' stored vs '
                . json_encode($recomputed['net_minor']) . ' + ' . json_encode($recomputed['tax_minor'])
                . ' for its own rate and classification. Cancel it and raise a new note.'
            );
        }

        $this->adjustments->begin('debit_note', (int) $note->id, $actor);

        DB::transaction(function () use ($note, $recomputed, $actor) {
            $this->adjustments->assertStageIs('debit_note', (int) $note->id, ['processing']);

            $note->forceFill([
                // Spent at issue, like every other document: an abandoned draft must not burn a number, and a gap
                // in the sequence is then evidence that a document existed and was withdrawn.
                'number' => $note->number ?: $this->numbers->next('debit_note', CarbonImmutable::instance($note->issued_at ?? now())),
                'issued_at' => $note->issued_at ?? now(),
                'tax_snapshot' => (array) $note->tax_snapshot + ['issued_from' => $recomputed],
            ])->save();

            $this->adjustments->complete('debit_note', (int) $note->id, 'issued', $actor);
        });

        return $this->outcome($note->refresh(), 0);
    }

    /**
     * Record that an invoice has actually paid for the debits it claimed.
     *
     * Driven by the ledger rather than by a status label: until the receivable on the collecting invoice is gone,
     * nothing has been collected, and calling a debit `collected` early would hide a charge that is still due.
     */
    public function collect(BusinessInvoice $document, ?AdjustmentActor $actor = null): int
    {
        if (!Schema::hasTable('commercial_debit_notes') || !$this->gates->open('documents')) {
            return 0;
        }

        if ($this->payments->receivable((int) $document->id) > 0) {
            return 0;
        }

        $notes = DebitNote::query()->where('collection_invoice_id', (int) $document->id)->where('status', 'collecting')->get();
        $actor ??= AdjustmentActor::system('invoice settled');

        foreach ($notes as $note) {
            DB::transaction(function () use ($note, $document, $actor) {
                $this->adjustments->advance('debit_note', (int) $note->id, 'collected', $actor,
                    'Collected on invoice ' . ($document->number ?: $document->id));

                $note->forceFill(['collected_at' => now()])->save();
            });
        }

        return $notes->count();
    }

    /**
     * Hand back debits claimed by an invoice that came to nothing.
     *
     * A voided invoice presents nothing, so a debit left pointing at it would never be collected by anybody. The
     * charge returns to the lane un-billed - no ledger movement is reversed, because the claim wrote none.
     */
    public function release(BusinessInvoice $document, AdjustmentActor $actor, string $reason): int
    {
        if (!Schema::hasTable('commercial_debit_notes') || !$this->gates->open('documents')) {
            return 0;
        }

        $released = 0;
        foreach (DebitNote::query()->where('collection_invoice_id', (int) $document->id)->where('status', 'collecting')->get() as $note) {
            DB::transaction(function () use (&$released, $note, $document, $actor, $reason) {
                $this->adjustments->advance('debit_note', (int) $note->id, 'issued', $actor,
                    $reason . ' (invoice ' . ($document->number ?: $document->id) . ')');

                // Cleared so the billing engine can see the charge again; the unique
                // (collection_invoice_id, invoice_item_id) key stays free for whichever invoice collects it next.
                $note->forceFill(['collection_invoice_id' => null])->save();
                $released++;
            });
        }

        return $released;
    }

    /**
     * Withdraw a debit note that has not been billed yet.
     *
     * Once an invoice has carried the line, the customer has been asked for the money and the correction is a
     * credit note against that invoice - an opposing pair of documents, not one document quietly deleted.
     */
    public function void(DebitNote $note, AdjustmentActor $actor, string $reason): DebitNote
    {
        $this->gates->require('documents', 'voiding debit note ' . $note->id);

        if ((string) $note->status === 'void') {
            return $note;
        }

        if (in_array((string) $note->status, ['collecting', 'collected'], true)) {
            throw new RuntimeException(
                'Debit note ' . (int) $note->id . ' is on invoice ' . (int) $note->collection_invoice_id
                . ', so it has already been billed. Raise a credit note against that invoice rather than voiding it.'
            );
        }

        if ((string) $note->status !== 'issued') {
            // A note that never reached the collection lane is cancelled, not voided; the audit trail distinguishes
            // a document the billing engine was going to use from one that never took effect.
            $this->adjustments->cancel('debit_note', (int) $note->id, $actor, $reason);

            return $note->refresh();
        }

        $this->adjustments->void('debit_note', (int) $note->id, $actor, $reason);

        DB::transaction(function () use ($note) {
            $note->forceFill(['voided_at' => now()])->save();
        });

        return $note->refresh();
    }

    /** What the next consolidated invoice will carry for this business, in minor units. */
    public function outstanding(int $businessId): int
    {
        return (int) ($this->awaiting($businessId)->sum('total_minor') ?: 0);
    }

    /**
     * The notes the billing engine is supposed to read, in one place so a screen and an invoice cannot disagree
     * about what is outstanding. Same predicate as InvoiceCalculationService::debitNotes().
     */
    public function awaiting(int $businessId)
    {
        if (!Schema::hasTable('commercial_debit_notes')) {
            return collect();
        }

        return DebitNote::query()
            ->where('business_id', $businessId)
            ->where('collection_method', 'next_invoice')
            ->whereIn('status', ['issued', 'collecting'])
            ->whereNull('collection_invoice_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * VAT for the new charge. A correction of a stored line inherits that line's rate and classification - the
     * customer is charged the VAT they should have been charged then, not today's - while a free-standing charge is
     * classified by the engine exactly as an invoice line would be.
     *
     * @return array<string, mixed>
     */
    private function quoteFor(?InvoiceItem $item, string $chargeType, int $amountMinor, CarbonImmutable $at): array
    {
        if ($item === null) {
            return $this->tax->quoteForCharge($chargeType, $amountMinor, ['at' => $at]);
        }

        $classification = (string) $item->tax_classification;
        $rateBps = (int) $item->tax_rate_bps;
        $tax = in_array($classification, TaxCalculationService::ZERO_RATE_CLASSIFICATIONS, true)
            ? 0
            // The one half-up rule, shared with discounts and with the engine itself.
            : $this->rounding->percentage($amountMinor, $rateBps);

        return [
            'classification' => in_array($classification, TaxCalculationService::CLASSIFICATIONS, true) ? $classification : 'outside_scope',
            'rate_bps' => $rateBps,
            'inclusive' => false,
            'pricing_mode' => 'tax_exclusive',
            'listed_minor' => $amountMinor,
            'net_minor' => $amountMinor,
            'tax_minor' => $tax,
            'gross_minor' => $amountMinor + $tax,
            'rate_id' => $item->tax_rate_id ?? null,
            'policy_version' => null,
            'needs_approval' => false,
            'reason' => null,
            'jurisdiction' => strtoupper((string) $this->settings->get('tax_policy.jurisdiction', 'GB')),
            'tax_source' => 'source_invoice_line',
        ];
    }

    /** Re-derive the stored amounts from the stored rate, so a tampered draft is caught rather than issued. */
    private function requote(DebitNote $note): array
    {
        $snapshot = (array) $note->tax_snapshot;
        $listed = (int) ($snapshot['listed_minor'] ?? $note->net_minor);
        $classification = in_array((string) $note->tax_classification, TaxCalculationService::CLASSIFICATIONS, true)
            ? (string) $note->tax_classification
            : 'outside_scope';
        $rate = (new TaxRate())->forceFill([
            'rate_bps' => (int) $note->tax_rate_bps,
            'inclusive' => (bool) ($snapshot['inclusive'] ?? false),
        ]);

        return $this->tax->quote($listed, $classification, $rate, (string) ($snapshot['pricing_mode'] ?? $this->settings->pricingMode()));
    }

    /** Has this line already got a correction in flight? Voided and rejected notes have stopped speaking. */
    private function alreadyDebited(int $invoiceItemId): bool
    {
        if (!Schema::hasTable('commercial_debit_notes')) {
            return false;
        }

        return DebitNote::query()
            ->where('invoice_item_id', $invoiceItemId)
            ->whereNotIn('status', ['void', 'rejected', 'cancelled'])
            ->exists();
    }

    /**
     * The dedupe identity: the same person asking twice for the same correction makes one draft, while a different
     * amount, charge type, lane or source line is visibly a separate request.
     */
    private function signature(int $businessId, int $amountMinor, string $chargeType, string $collection, ?InvoiceItem $item, AdjustmentActor $actor, string $description): string
    {
        return 'p7-debit-note-' . $businessId . '-' . $amountMinor . '-' . $chargeType . '-' . $collection
            . '-' . $actor->id . '-' . substr(sha1(($item ? $item->id : 'new') . '|' . $description), 0, 16);
    }

    private function moment(DateTimeInterface|string|null $value): CarbonImmutable
    {
        if ($value === null) {
            return CarbonImmutable::now('UTC');
        }

        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : CarbonImmutable::parse($value, 'UTC');
    }

    /** @return array{note: DebitNote, number: string|null, ledger: int, collection_method: string} */
    private function outcome(DebitNote $note, int $ledger): array
    {
        return [
            'note' => $note,
            'number' => $note->number,
            'ledger' => $ledger,
            'collection_method' => (string) $note->collection_method,
        ];
    }
}
