<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\CreditNote;
use App\Models\Commercial\CreditNoteLine;
use App\Models\Commercial\InvoiceItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Stripe\StripeClient;

/**
 * Taking money back off a document that has already been presented.
 *
 * A credit note is the only clean way to reduce an issued invoice: the invoice itself is frozen history, so the
 * correction is a new document that points at the old lines. Everything here is built on the amounts stored on
 * `commercial_invoice_items` rather than on today's prices, because crediting a line at a price the customer never
 * paid is the most common way an accounting system starts to lie.
 *
 * Three rules are enforced in code rather than in the admin form:
 *  - a line can never be credited more than its stored net plus its stored VAT, counted across every note that is
 *    not void - including drafts still sitting in the approval queue, or two queued notes could each claim the
 *    same money;
 *  - exactly one settlement method executes, so a note cannot hand the business account credit *and* send cash;
 *  - the reversal is written in the same transaction that lands the note, so a document can never exist in the
 *    ledger as "issued" without the entries that say what it did.
 *
 * The Stripe call happens outside the database transaction, and Motonos issues the note as out-of-band whenever the
 * settlement is one it performs itself or does not perform at all (account credit, refund, external). Otherwise
 * Stripe would also refund or credit the customer in its own ledger, and the same correction would be applied twice
 * by two systems that do not know about each other.
 */
class CreditNoteService
{
    /** The one settlement each note may execute. Nothing else is accepted, and nothing is defaulted to. */
    public const SETTLEMENTS = ['reduce_invoice', 'provide_credit', 'refund', 'external'];

    /** The reasons an auditor is allowed to select; free text goes in the note field instead. */
    public const REASONS = ['duplicate', 'incorrect_charge', 'incorrect_tax', 'adjustment', 'other'];

    /**
     * Motonos names a reason the way its own accounting does; Stripe has a narrower enum and rejects anything else,
     * so the document keeps its local meaning and the mirror sends the closest word Stripe understands.
     */
    private const STRIPE_REASONS = [
        'duplicate' => 'duplicate',
        'incorrect_charge' => 'pricing_error',
        'incorrect_tax' => 'other',
        'adjustment' => 'other',
        'other' => 'other',
    ];

    private const LIVE_STATUSES = ['draft', 'pending_approval', 'approved', 'processing', 'issued'];

    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialSettings $settings,
        private readonly FinancialLedgerService $ledger,
        private readonly DocumentNumberService $numbers,
        private readonly FinancialAdjustmentService $adjustments,
        private readonly BusinessCreditService $credits,
        private readonly RefundService $refunds,
    ) {
    }

    /**
     * Draft a credit note against an issued invoice.
     *
     * @param array<int, array{invoice_item_id: int, amount_minor: int, reason?: string}> $lines
     * @param array{reason?: string, note?: string, idempotency_key?: string} $options
     */
    public function raise(BusinessInvoice $document, array $lines, string $settlement, AdjustmentActor $actor, array $options = []): CreditNote
    {
        $this->gates->require('documents', 'raising a credit note on invoice ' . $document->id);

        if (!in_array($settlement, self::SETTLEMENTS, true)) {
            throw new RuntimeException(
                "'" . $settlement . "' is not a settlement method this platform recognises; a credit note settles as " . implode(', ', self::SETTLEMENTS) . '.'
            );
        }

        $reason = (string) ($options['reason'] ?? '');
        if (!in_array($reason, self::REASONS, true)) {
            throw new RuntimeException("A credit note needs an approved reason; '{$reason}' is not one of " . implode(', ', self::REASONS) . '.');
        }

        if (!$document->isFinalized() || $document->status === 'void') {
            throw new RuntimeException('Invoice ' . $document->id . ' has not been presented, so there is nothing to credit.');
        }

        $key = (string) ($options['idempotency_key'] ?? $this->signature($document, $lines, $settlement, $actor));
        $existing = CreditNote::query()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return $existing;
        }

        $plan = $this->plan($document, $lines);

        if ($settlement === 'reduce_invoice' && (int) $document->remaining_minor - $plan['total_minor'] < 0) {
            throw new RuntimeException(
                'Invoice ' . $document->id . ' is owed ' . (int) $document->remaining_minor
                . ' minor units, so a credit of ' . $plan['total_minor'] . ' cannot reduce it: use provide_credit or refund.'
            );
        }

        if ($settlement === 'refund') {
            // Checked before the draft exists so the operator is told now, not after two approvals.
            $this->refunds->payableFor($document, $plan['total_minor']);
        }

        return DB::transaction(function () use ($document, $plan, $settlement, $reason, $key, $options, $actor) {
            $note = CreditNote::create([
                'business_id' => (int) $document->business_id,
                'business_subscription_id' => $document->business_subscription_id ? (int) $document->business_subscription_id : null,
                'invoice_id' => (int) $document->id,
                'reason' => $reason,
                'note' => $options['note'] ?? null,
                'currency' => strtoupper((string) $document->currency),
                'net_minor' => $plan['net_minor'],
                'tax_minor' => $plan['tax_minor'],
                'total_minor' => $plan['total_minor'],
                'settlement_method' => $settlement,
                'status' => 'draft',
                'sync_status' => 'pending_sync',
                'supplier_snapshot' => $this->settings->supplierSnapshot(),
                'customer_snapshot' => (array) $document->customer_snapshot,
                'tax_snapshot' => $plan['tax_snapshot'],
                'idempotency_key' => $key,
                'metadata' => ['raised_by' => $actor->isPerson() ? $actor->id : null, 'invoice_number' => $document->number],
            ]);

            foreach ($plan['lines'] as $line) {
                CreditNoteLine::create($line + ['credit_note_id' => (int) $note->id]);
            }

            return $note;
        });
    }

    /** Send a drafted note for approval. Kept here so callers never have to know the lifecycle vocabulary. */
    public function submit(CreditNote $note, AdjustmentActor $actor, ?string $reason = null): string
    {
        return $this->adjustments->submit('credit_note', (int) $note->id, $actor, $reason);
    }

    /**
     * Issue the note: mirror it to Stripe, consume its number, post the reversal, and settle it exactly one way.
     *
     * @return array{note: CreditNote, number: string|null, stripe_credit_note_id: string|null, ledger: int, settlement: string}
     */
    public function issue(CreditNote $note, ?StripeClient $stripe = null, ?AdjustmentActor $actor = null): array
    {
        $this->gates->require('documents', 'issuing credit note ' . $note->id);
        $actor ??= AdjustmentActor::system('credit note issue');

        if ((string) $note->status === 'issued') {
            return $this->outcome($note, 0);
        }

        $document = $note->invoice;
        if ($document === null) {
            throw new RuntimeException('Credit note ' . $note->id . ' has no invoice to credit.');
        }

        if ((string) $note->status !== 'processing') {
            $this->adjustments->assertStageIs('credit_note', (int) $note->id, ['approved']);
        }

        // Approved does not mean still correct. The source rows are re-read and the ceilings re-applied, because
        // another note may have been issued while this one sat in the queue. The note's own rows are excluded from
        // those ceilings: it is the note being validated, and counting its own credit as already consumed would
        // make every second look at the same document fail.
        $plan = $this->plan($document, $this->storedLines($note), (int) $note->id);
        $stored = [
            'net_minor' => (int) $note->net_minor,
            'tax_minor' => (int) $note->tax_minor,
            'total_minor' => (int) $note->total_minor,
        ];
        $recomputed = array_intersect_key($plan, $stored);
        if ($stored !== $recomputed) {
            throw new RuntimeException(
                'Credit note ' . $note->id . ' no longer matches its source invoice ('
                . json_encode($stored) . ' stored vs ' . json_encode($recomputed)
                . ' now). Cancel it and raise a new note from the current figures.'
            );
        }

        $this->adjustments->begin('credit_note', (int) $note->id, $actor);

        $remote = $stripe !== null && $document->stripe_invoice_id
            ? $this->mirror($stripe, $note, $document, $plan)
            : null;

        try {
            $ledger = DB::transaction(function () use ($note, $document, $plan, $remote, $stripe, $actor) {
                $this->adjustments->assertStageIs('credit_note', (int) $note->id, ['processing']);

                $note->forceFill([
                    'stripe_credit_note_id' => $remote->id ?? $note->stripe_credit_note_id,
                    'sync_status' => $remote !== null ? 'synced' : ($note->sync_status === 'pending_sync' ? 'skipped' : $note->sync_status),
                    'stripe_updated_at' => $remote && isset($remote->created)
                        ? CarbonImmutable::createFromTimestampUTC((int) $remote->created)
                        : now(),
                    'issued_at' => $note->issued_at ?? now(),
                    'tax_snapshot' => $plan['tax_snapshot'],
                ])->save();

                // The number is consumed at issue, not at draft: an abandoned or rejected note must not burn one,
                // and a gap in the sequence is then genuine evidence that a document existed and was withdrawn.
                if (!$note->number) {
                    $note->forceFill(['number' => $this->numbers->next('credit_note', CarbonImmutable::instance($note->issued_at))])->save();
                }

                $posted = $this->postReversal($note, $document, $plan);

                // Landed before it settles: business credit and refunds both act on an issued note, and a credit
                // granted by a document that is still `processing` would be credit no audit trail can attribute.
                $this->adjustments->complete('credit_note', (int) $note->id, 'issued', $actor);
                $this->settle($note->refresh(), $document, $remote, $stripe);

                return $posted;
            });
        } catch (\Throwable $error) {
            $this->adjustments->fail('credit_note', (int) $note->id, 'Credit note could not be issued: ' . $error->getMessage(), $actor);

            throw $error;
        }

        // A reduce_invoice note changes what the customer owes, and the amount due has to agree with the ledger
        // the moment the note lands. For the other two settlements the invoice itself is untouched.
        if ($note->settlement_method === 'reduce_invoice') {
            $this->refreshInvoiceBalance($document);
        }

        return $this->outcome($note->refresh(), $ledger);
    }

    /**
     * Withdraw an issued note.
     *
     * Voiding cannot un-spend money: a note that handed out account credit takes the credit back only while it has
     * not been used, and a note that was refunded in cash cannot be voided at all - the correction for that is a
     * debit note, which leaves both movements visible instead of pretending one never happened.
     *
     * @return array{note: CreditNote, ledger: int}
     */
    public function void(CreditNote $note, AdjustmentActor $actor, string $reason, ?StripeClient $stripe = null): array
    {
        $this->gates->require('documents', 'voiding credit note ' . $note->id);

        if ((string) $note->status === 'void') {
            return ['note' => $note, 'ledger' => 0];
        }

        if ((string) $note->status !== 'issued') {
            // A note that never took effect is cancelled, not voided; the difference matters to anyone reading the
            // audit trail, because a void was a document the customer saw.
            $this->adjustments->cancel('credit_note', (int) $note->id, $actor, $reason);

            return ['note' => $note->refresh(), 'ledger' => 0];
        }

        $document = $note->invoice;
        if ($note->settlement_method === 'refund') {
            throw new RuntimeException(
                'Credit note ' . $note->id . ' was paid back in cash and cannot be voided. Raise a debit note to charge it again.'
            );
        }

        if ($note->settlement_method === 'provide_credit') {
            $available = $this->credits->available((int) $note->business_id);
            if ($available < (int) $note->total_minor) {
                throw new RuntimeException(
                    'The credit from note ' . $note->id . ' has been spent: only ' . $available
                    . ' of ' . (int) $note->total_minor . ' minor units remain. Raise a debit note instead of voiding.'
                );
            }
        }

        if ($stripe !== null && $note->stripe_credit_note_id) {
            // Done first: if Stripe will not void its own note, the local document has to stay issued, or the
            // customer is left holding a credit note that both systems claim is live.
            $stripe->creditNotes->voidCreditNote((string) $note->stripe_credit_note_id);
        }

        $this->adjustments->void('credit_note', (int) $note->id, $actor, $reason);

        $ledger = DB::transaction(function () use ($note) {
            $posted = $this->postVoid($note);

            if ($note->settlement_method === 'provide_credit') {
                $this->reverseCredit($note);
            }

            // When it stopped being real is part of the document, not just of the audit trail: a VAT return filed
            // before this moment and one filed after it are expected to disagree.
            $note->forceFill(['voided_at' => now()])->save();

            return $posted;
        });

        if ($note->settlement_method === 'reduce_invoice') {
            $this->refreshInvoiceBalance($document);
        }

        return ['note' => $note->refresh(), 'ledger' => $ledger];
    }

    /**
     * What a single invoice line can still be credited for, in minor units. The number a form should show, and
     * the number this service re-checks, from the same query.
     */
    public function creditableFor(InvoiceItem $item, ?int $ignoreNoteId = null): int
    {
        $issued = (int) $item->net_amount + (int) $item->tax_amount;

        return max(0, $issued - $this->creditedForItem((int) $item->id, $ignoreNoteId));
    }

    /**
     * Total credited on a line by every note that still counts, drafts included.
     *
     * @param int|null $ignoreNoteId a note that is being validated rather than compared against
     */
    public function creditedForItem(int $invoiceItemId, ?int $ignoreNoteId = null): int
    {
        if (!Schema::hasTable('commercial_credit_note_lines')) {
            return 0;
        }

        return (int) DB::table('commercial_credit_note_lines as lines')
            ->join('commercial_credit_notes as notes', 'notes.id', '=', 'lines.credit_note_id')
            ->where('lines.invoice_item_id', $invoiceItemId)
            ->whereIn('notes.status', self::LIVE_STATUSES)
            ->when($ignoreNoteId !== null, fn ($query) => $query->where('lines.credit_note_id', '!=', $ignoreNoteId))
            ->sum('lines.total_minor');
    }

    /**
     * Turn the requested amounts into lines and totals, using only the values stored on the invoice.
     *
     * @param array<int, array{invoice_item_id: int, amount_minor: int, reason?: string}> $lines
     * @param int|null $ignoreNoteId notes that are being re-validated instead of competing for the same ceiling
     * @return array{net_minor: int, tax_minor: int, total_minor: int, lines: array<int, array<string, mixed>>, tax_snapshot: array<string, mixed>}
     */
    private function plan(BusinessInvoice $document, array $lines, ?int $ignoreNoteId = null): array
    {
        if (!Schema::hasTable('commercial_invoice_items') || $lines === []) {
            throw new RuntimeException('A credit note has to point at the lines of the invoice it credits.');
        }

        $items = InvoiceItem::query()
            ->where('invoice_id', (int) $document->id)
            ->get()
            ->keyBy('id');

        if ($items->isEmpty()) {
            throw new RuntimeException(
                'Invoice ' . $document->id . ' has no stored lines, so nothing can be credited against it from Motonos; '
                . 'a document with no itemised history cannot be corrected by a document that needs one.'
            );
        }

        $net = $tax = $total = 0;
        $planned = [];
        $buckets = [];

        foreach (array_values($lines) as $index => $request) {
            $itemId = (int) ($request['invoice_item_id'] ?? 0);
            $gross = (int) ($request['amount_minor'] ?? 0);
            $item = $items->get($itemId);

            if ($item === null) {
                throw new RuntimeException("Invoice line {$itemId} is not on invoice {$document->id}, so it cannot be credited.");
            }

            if ($gross <= 0) {
                throw new RuntimeException("Credit line " . ($index + 1) . ' needs a positive amount.');
            }

            $issued = (int) $item->net_amount + (int) $item->tax_amount;
            $remaining = $issued - $this->creditedForItem($itemId, $ignoreNoteId);

            if ($gross > $remaining) {
                throw new RuntimeException(
                    "Line {$itemId} was billed at {$issued} minor units and {$remaining} is still creditable; {$gross} was requested. "
                    . 'A line can never be credited more than it was charged for.'
                );
            }

            // The line's own stored rate decides the split, so a credit follows the VAT treatment of the charge it
            // reverses rather than whatever the rate happens to be this month.
            $lineTax = $issued > 0 ? DiscountCalculationService::share($gross, (int) $item->tax_amount, $issued) : 0;
            $lineTax = min($lineTax, $gross, (int) $item->tax_amount - $this->creditedTaxForItem($itemId, $ignoreNoteId));
            $lineNet = $gross - $lineTax;

            $planned[] = [
                'invoice_item_id' => $itemId,
                'quantity' => $issued > 0 ? round($gross / $issued * (float) $item->quantity, 4) : 1,
                'net_minor' => $lineNet,
                'tax_minor' => $lineTax,
                'total_minor' => $gross,
                'tax_rate_bps' => (int) $item->tax_rate_bps,
                'tax_classification' => (string) $item->tax_classification,
                'reason' => $request['reason'] ?? null,
                'metadata' => [
                    'charge_type' => (string) $item->charge_type,
                    'item_currency' => strtoupper((string) $item->currency),
                ],
            ];

            $net += $lineNet;
            $tax += $lineTax;
            $total += $gross;

            if ($lineTax > 0) {
                $bucket = $item->tax_classification . ':' . $item->tax_rate_bps;
                $buckets[$bucket] ??= ['classification' => (string) $item->tax_classification, 'rate_bps' => (int) $item->tax_rate_bps, 'net_minor' => 0, 'tax_minor' => 0];
                $buckets[$bucket]['net_minor'] += $lineNet;
                $buckets[$bucket]['tax_minor'] += $lineTax;
            }
        }

        $ceiling = (int) $document->net_minor + (int) $document->tax_minor;
        $already = (int) (DB::table('commercial_credit_notes')
            ->where('invoice_id', (int) $document->id)
            ->whereIn('status', self::LIVE_STATUSES)
            ->when($ignoreNoteId !== null, fn ($query) => $query->where('id', '!=', $ignoreNoteId))
            ->sum('total_minor') ?: 0);

        if ($total > $ceiling - $already) {
            throw new RuntimeException(
                "Invoice {$document->id} was issued at {$ceiling} minor units and {$already} is already credited; {$total} cannot be credited."
            );
        }

        return [
            'net_minor' => $net,
            'tax_minor' => $tax,
            'total_minor' => $total,
            'lines' => $planned,
            'tax_snapshot' => [
                'mode' => $this->settings->pricingMode(),
                'tax_mode' => $this->settings->taxMode(),
                'vat_registered' => $this->settings->vatRegistered(),
                'total_net_minor' => $net,
                'total_tax_minor' => $tax,
                'total_gross_minor' => $total,
                'reversal' => true,
                'by_classification' => array_values($buckets),
            ],
        ];
    }

    /** The VAT part already credited, so repeated partial credits cannot round their way past the line's tax. */
    private function creditedTaxForItem(int $invoiceItemId, ?int $ignoreNoteId = null): int
    {
        if (!Schema::hasTable('commercial_credit_note_lines')) {
            return 0;
        }

        return (int) DB::table('commercial_credit_note_lines as lines')
            ->join('commercial_credit_notes as notes', 'notes.id', '=', 'lines.credit_note_id')
            ->where('lines.invoice_item_id', $invoiceItemId)
            ->whereIn('notes.status', self::LIVE_STATUSES)
            ->when($ignoreNoteId !== null, fn ($query) => $query->where('lines.credit_note_id', '!=', $ignoreNoteId))
            ->sum('lines.tax_minor');
    }

    /** @return array<int, array{invoice_item_id: int, amount_minor: int}> the note's own lines, for re-validation */
    private function storedLines(CreditNote $note): array
    {
        return CreditNoteLine::query()
            ->where('credit_note_id', (int) $note->id)
            ->get()
            ->map(fn (CreditNoteLine $line) => ['invoice_item_id' => (int) $line->invoice_item_id, 'amount_minor' => (int) $line->total_minor])
            ->all();
    }

    /**
     * Raise the note on Stripe.
     *
     * Anything but a straight reduction of the invoice is created out-of-band: Stripe would otherwise also refund
     * or credit the customer in its own ledger, and the platform would then hold two records of one movement,
     * only one of which anyone approved.
     *
     * @param array<string, mixed> $plan
     */
    private function mirror(StripeClient $stripe, CreditNote $note, BusinessInvoice $document, array $plan): ?object
    {
        $lines = [];
        foreach ($plan['lines'] as $line) {
            $stripeLine = InvoiceItem::query()->where('id', $line['invoice_item_id'])->value('stripe_invoice_line_id');
            if ($stripeLine) {
                $lines[] = ['invoice_line' => (string) $stripeLine, 'amount' => (int) $line['total_minor']];
            }
        }

        $params = [
            'invoice' => (string) $document->stripe_invoice_id,
            'reason' => self::STRIPE_REASONS[(string) $note->reason] ?? 'other',
            'memo' => 'Credit note ' . ($note->number ?: $note->id) . ' - ' . str_replace('_', ' ', (string) $note->reason),
            'metadata' => [
                'business_id' => (string) $note->business_id,
                'credit_note_id' => (string) $note->id,
                'settlement' => (string) $note->settlement_method,
            ],
        ];

        if ($lines !== []) {
            $params['lines'] = $lines;
        } else {
            // No line mapping means the note covers the document as a whole; the total is still validated locally.
            $params['amount'] = (int) $plan['total_minor'];
        }

        if ($note->settlement_method === 'reduce_invoice') {
            $params['clear_invoice'] = (int) $document->remaining_minor - (int) $plan['total_minor'] <= 0;
        } else {
            $params['out_of_band'] = true;
        }

        return $stripe->creditNotes->create($params, ['idempotency_key' => 'motonos-p7-credit-note-' . $note->id]);
    }

    /**
     * The revenue and VAT reversal. Every amount comes from the stored lines, and the receivable only moves when
     * the note is what settles the invoice.
     *
     * @param array<string, mixed> $plan
     */
    private function postReversal(CreditNote $note, BusinessInvoice $document, array $plan): int
    {
        $group = 'credit-note:' . (int) $note->id . ':issued';

        $revenue = [];
        foreach ($plan['lines'] as $line) {
            $account = FinancialLedgerService::revenueAccountFor((string) $line['metadata']['charge_type']);
            $revenue[$account] = ($revenue[$account] ?? 0) + (int) $line['net_minor'];
        }

        $base = [
            'business_id' => (int) $note->business_id,
            'business_subscription_id' => $note->business_subscription_id ? (int) $note->business_subscription_id : null,
            'invoice_id' => (int) $document->id,
            'document_type' => 'credit_note',
            'document_id' => (int) $note->id,
            'entry_group' => $group,
            'currency' => strtoupper((string) $note->currency),
            'service_period_start' => $document->period_start,
            'service_period_end' => $document->period_end,
        ];

        $entries = [];
        foreach ($revenue as $account => $amount) {
            if ($amount > 0) {
                $entries[] = $base + [
                    'idempotency_key' => $group . ':' . $account,
                    'account' => $account,
                    'sign' => -1,
                    'amount_minor' => $amount,
                    'description' => 'Revenue reversed by credit note ' . ($note->number ?: $note->id),
                ];
            }
        }

        foreach ($plan['tax_snapshot']['by_classification'] as $bucket) {
            if ($bucket['tax_minor'] > 0) {
                $entries[] = $base + [
                    'idempotency_key' => $group . ':vat:' . $bucket['classification'] . ':' . $bucket['rate_bps'],
                    'account' => 'vat_control',
                    'sign' => -1,
                    'amount_minor' => (int) $bucket['tax_minor'],
                    'tax_classification' => (string) $bucket['classification'],
                    'tax_rate_bps' => (int) $bucket['rate_bps'],
                    'description' => 'Output VAT reversed by credit note ' . ($note->number ?: $note->id),
                ];
            }
        }

        // Only a reduction of the invoice takes the receivable down. Credit and refund leave it standing: the
        // customer still owes the money (and pays it with credit), or has already paid it and is being given it back.
        if ($note->settlement_method === 'reduce_invoice') {
            $entries[] = $base + [
                'idempotency_key' => $group . ':receivable',
                'account' => 'receivable',
                'sign' => -1,
                'amount_minor' => (int) $plan['total_minor'],
                'description' => 'Amount due reduced by credit note ' . ($note->number ?: $note->id),
            ];
        }

        if ($entries === []) {
            return 0;
        }

        $this->ledger->postGroup($group, $entries);

        return count($entries);
    }

    /**
     * Execute the one settlement this note chose. Each branch delegates to the service that owns that money, so no
     * second path can hand out credit or cash for the same document.
     *
     * @param object|null $remote the Stripe credit note, when one was raised
     */
    private function settle(CreditNote $note, BusinessInvoice $document, ?object $remote, ?StripeClient $stripe): void
    {
        if ($note->settlement_method === 'provide_credit') {
            $credit = $this->credits->grant($note);

            $note->forceFill(['business_credit_id' => (int) $credit->id])->save();

            // Stripe's own customer balance is what the credit reconciliation compares against, so a credit granted
            // here has to appear there too; without a client, or without a customer, the ledger remains the only
            // record and reconcile() reports the difference rather than this code guessing at it.
            if ($stripe !== null && $remote !== null && $document->subscription?->stripe_customer_id) {
                $stripe->customerBalanceTransactions->create([
                    'customer' => (string) $document->subscription->stripe_customer_id,
                    'amount' => -(int) $note->total_minor,
                    'currency' => strtolower((string) $note->currency),
                    'description' => 'Motonos credit note ' . ($note->number ?: $note->id),
                    'metadata' => ['credit_note_id' => (string) $note->id, 'business_id' => (string) $note->business_id],
                ], ['idempotency_key' => 'motonos-p7-credit-balance-' . $note->id]);
            }

            return;
        }

        if ($note->settlement_method === 'refund') {
            $refund = $this->refunds->forCreditNote($note, $stripe);

            $note->forceFill(['payment_transaction_id' => (int) $refund->id])->save();

            return;
        }

        if ($note->settlement_method === 'external') {
            // The correction was settled outside this platform - a provider refunded the customer directly, for
            // instance. Motonos records the reversal of revenue and VAT and deliberately moves no money of its own;
            // if the external party's figure disagrees, that is a reconciliation finding, not a correction here.
            return;
        }

        // reduce_invoice: nothing else to do. Stripe has lowered the amount due, the receivable has moved, and the
        // collection lane is left to the existing scheduler rather than being re-decided here.
    }

    /** Post the exact negation of the issuance group so the note's effect is undone and both are visible. */
    private function postVoid(CreditNote $note): int
    {
        $issued = 'credit-note:' . (int) $note->id . ':issued';
        $group = 'credit-note:' . (int) $note->id . ':voided';

        $rows = DB::table('commercial_financial_ledger')->where('entry_group', $issued)->get();
        if ($rows->isEmpty()) {
            return 0;
        }

        $entries = [];
        foreach ($rows as $row) {
            $entries[] = [
                'idempotency_key' => $group . ':' . $row->account . ':' . ($row->tax_classification ?: 'any') . ':' . (int) $row->tax_rate_bps,
                'business_id' => (int) $row->business_id,
                'business_subscription_id' => $row->business_subscription_id ? (int) $row->business_subscription_id : null,
                'invoice_id' => $row->invoice_id ? (int) $row->invoice_id : null,
                'document_type' => 'credit_note',
                'document_id' => (int) $note->id,
                'account' => (string) $row->account,
                'charge_type' => $row->charge_type ? (string) $row->charge_type : null,
                // The opposite direction of the original leg, never a negative amount: the ledger stores unsigned
                // amounts with an explicit sign, and that convention is what makes a void readable later.
                'sign' => -((int) $row->sign),
                'amount_minor' => (int) $row->amount_minor,
                'currency' => (string) $row->currency,
                'tax_classification' => $row->tax_classification ? (string) $row->tax_classification : null,
                'tax_rate_bps' => $row->tax_rate_bps !== null ? (int) $row->tax_rate_bps : null,
                'description' => 'Credit note ' . ($note->number ?: $note->id) . ' voided',
            ];
        }

        $this->ledger->postGroup($group, $entries);

        return count($entries);
    }

    /** Take the granted credit back out of the customer's available balance. */
    private function reverseCredit(CreditNote $note): void
    {
        $group = 'credit-note:' . (int) $note->id . ':voided';

        $this->ledger->postGroup($group . ':credit', [[
            'idempotency_key' => $group . ':credit',
            'business_id' => (int) $note->business_id,
            'document_type' => 'business_credit',
            'document_id' => (int) $note->business_credit_id,
            'account' => 'customer_credit',
            'sign' => -1,
            'amount_minor' => (int) $note->total_minor,
            'currency' => strtoupper((string) $note->currency),
            'description' => 'Credit withdrawn when note ' . ($note->number ?: $note->id) . ' was voided',
        ]]);

        DB::table('commercial_business_credits')->where('id', (int) $note->business_credit_id)->update([
            'status' => 'void',
            'updated_at' => now(),
        ]);
    }

    /**
     * Keep the invoice's remaining amount in step with the notes that reduce it. Stripe's own copy moves for the
     * same reason, so a later webhook projection agrees with the figure written here rather than fighting it.
     */
    private function refreshInvoiceBalance(?BusinessInvoice $document): void
    {
        if ($document === null) {
            return;
        }

        $reduced = (int) (DB::table('commercial_credit_notes')
            ->where('invoice_id', (int) $document->id)
            ->where('settlement_method', 'reduce_invoice')
            ->where('status', 'issued')
            ->sum('total_minor') ?: 0);

        $remaining = max(0, (int) $document->total_minor - (int) $document->paid_minor - (int) $document->credit_applied_minor - $reduced);

        $document->forceFill(['remaining_minor' => $remaining])->save();
    }

    /**
     * The dedupe identity for a draft: the same person asking twice for the same credit on the same invoice makes
     * one draft, not two, while a different amount, line or settlement is visibly a separate request.
     *
     * @param array<int, array<string, mixed>> $lines
     */
    private function signature(BusinessInvoice $document, array $lines, string $settlement, AdjustmentActor $actor): string
    {
        $pairs = [];
        foreach (array_values($lines) as $line) {
            $pairs[] = (int) ($line['invoice_item_id'] ?? 0) . ':' . (int) ($line['amount_minor'] ?? 0);
        }
        sort($pairs);

        return 'p7-credit-note-' . (int) $document->id . '-' . $settlement . '-' . $actor->id . '-' . substr(sha1(implode('|', $pairs)), 0, 16);
    }

    /** @return array{note: CreditNote, number: string|null, stripe_credit_note_id: string|null, ledger: int, settlement: string} */
    private function outcome(CreditNote $note, int $ledger): array
    {
        return [
            'note' => $note,
            'number' => $note->number,
            'stripe_credit_note_id' => $note->stripe_credit_note_id,
            'ledger' => $ledger,
            'settlement' => (string) $note->settlement_method,
        ];
    }
}
