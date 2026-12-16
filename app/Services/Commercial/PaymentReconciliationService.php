<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessInvoice;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Throwable;

/**
 * Compares what Motonos recorded against what Stripe holds, and writes only findings.
 *
 * Fourteen dimensions are compared, because those are the fourteen ways two billing systems can quietly disagree:
 * existence, period, currency, net, discount, VAT, booking fee, settlement, refund, credit, payment status, line
 * count, line amount and numbering. Every comparison produces a *description* of the disagreement with both sides
 * recorded verbatim - never a fix. A Stripe payload is not automatically the truth: Stripe can be the side that is
 * wrong, and a scheduled job that overwrote a legal document with whatever the API returned would destroy the
 * evidence an accountant needs in order to say afterwards which of the two it was.
 *
 * So the write path is one-directional and append-only:
 *  - a sweep inserts findings, and re-running it cannot insert a second copy of an open disagreement;
 *  - a finding closes only through `review`, `dismiss` or `correct`, each of which needs a person and a note;
 *  - `correct` refuses while the same comparison still reproduces, so "resolved" always means "and it agrees now";
 *  - neither a sweep nor a closure edits an invoice, a payment, a credit note or a ledger row. Not one column.
 *
 * The ledger stays the authority for what is owed: where Stripe and the ledger disagree, both figures are reported
 * rather than reconciled by whichever system answered last.
 */
class PaymentReconciliationService
{
    /** The fourteen comparisons the specification requires, in the order an accountant reads them. */
    public const DIMENSIONS = [
        'existence', 'period', 'currency', 'net', 'discount', 'vat', 'booking_fee', 'settlement',
        'refund', 'credit', 'payment_status', 'line_count', 'line_amount', 'numbering',
    ];

    /** The lifecycle a finding may follow. dismissed and corrected are terminal: history is not rewritten. */
    public const STATUSES = ['open', 'reviewing', 'dismissed', 'corrected'];

    /** The admin permission that lets somebody take responsibility for a finding. */
    public const PERMISSION = 'Reconciliation';

    /**
     * The finding types that may be recorded. The first eleven are the vocabulary migration 000012 documents; the
     * rest name dimensions that vocabulary has no word for. The column is a plain string, so nothing is enforced by
     * the schema - but a type outside this list means a comparison was added without saying what it is.
     */
    public const TYPES = [
        'missing_local', 'missing_stripe', 'duplicate', 'amount', 'discount', 'vat', 'booking_fee', 'settlement',
        'refund', 'credit', 'status', 'period', 'currency', 'line_count', 'line_amount', 'numbering',
    ];

    /** Objects that carry a Stripe reference and can therefore be compared at all. */
    private const DOCUMENTS = [
        'invoice' => 'commercial_subscription_invoices',
        'invoice_item' => 'commercial_invoice_items',
        'payment' => 'commercial_payment_transactions',
        'refund' => 'commercial_payment_transactions',
        'credit_note' => 'commercial_credit_notes',
        'settlement' => 'commercial_payment_settlements',
    ];

    /**
     * Which comparison answers which dimension. A job scoped to credits therefore never reads an invoice: Stripe
     * calls are the slow, rate-limited part of a sweep, and a daily credit check has no business paying for them.
     */
    private const LANES = [
        'documents' => ['existence', 'period', 'currency', 'net', 'discount', 'vat', 'booking_fee', 'payment_status', 'line_count', 'line_amount', 'numbering'],
        'orphaned' => ['existence'],
        'duplicates' => ['existence'],
        'refunds' => ['refund'],
        'settlements' => ['settlement'],
        'credits' => ['credit'],
        'credit_notes' => ['credit'],
        'numbering' => ['numbering'],
    ];

    /** @var array<string, array<string, mixed>> Stripe reads already made during the current sweep */
    private array $seen = [];

    public function __construct(
        private readonly Phase7Gates $gates,
        private readonly FinancialSettings $settings,
        private readonly FinancialLedgerService $ledger,
        private readonly PaymentLedgerService $payments,
        private readonly StripeEventProjectionService $findings,
    ) {
    }

    /**
     * Run the sweep and record what it finds. The returned counts say what was looked at rather than merely that
     * something ran, which is what makes an hourly log line worth reading.
     *
     * @param array<string, mixed> $filters business_id, invoice_id, limit, dimensions
     * @return array<string, mixed>
     */
    public function run(StripeClient $stripe, array $filters = []): array
    {
        $this->gates->require('invoice_ledger', 'reconciling payments against Stripe');

        $before = $this->findingCount();
        $gaps = $this->discrepancies($stripe, $filters);
        $checked = array_fill_keys(self::DIMENSIONS, 0);

        foreach ($gaps as $gap) {
            $this->findings->reportFinding($gap['type'], $gap['document_type'], $gap['facts']);
            $checked[$gap['dimension']] = ($checked[$gap['dimension']] ?? 0) + 1;
        }

        return [
            'checked' => $checked,
            'disagreements' => count($gaps),
            'recorded' => $this->findingCount() - $before,
            'open' => DB::table('commercial_reconciliation_findings')->where('status', 'open')->count(),
            // Reads Stripe could not answer. They are reported rather than guessed at: an unreachable API is never
            // evidence that a document is missing or that an amount is wrong.
            'unreachable' => count(array_filter($this->seen, fn (array $read) => ($read['error'] ?? null) !== null)),
        ];
    }

    /**
     * Every disagreement, both sides named, and no writes at all - so the sweep, the admin page and the `correct`
     * workflow all read one comparison rather than three slightly different ones.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array{dimension: string, type: string, document_type: string, facts: array<string, mixed>}>
     */
    public function discrepancies(StripeClient $stripe, array $filters = []): array
    {
        $this->gates->require('invoice_ledger', 'reconciling payments against Stripe');
        $this->seen = [];
        $wanted = array_values(array_intersect((array) ($filters['dimensions'] ?? self::DIMENSIONS), self::DIMENSIONS));

        $gaps = [];
        foreach (self::LANES as $lane => $dimensions) {
            if (array_intersect($dimensions, $wanted) === []) {
                continue;
            }
            foreach ($this->lane($lane, $stripe, $filters) as $gap) {
                if (in_array($gap['dimension'], $wanted, true)) {
                    $gaps[] = $gap;
                }
            }
        }

        return $gaps;
    }

    /**
     * One lane of the comparison. Split out so a scoped sweep can skip the Stripe reads a dimension needs no part
     * of, rather than reading everything and throwing most of it away.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function lane(string $lane, StripeClient $stripe, array $filters): array
    {
        if ($lane === 'documents') {
            $gaps = [];
            foreach ($this->documents($filters) as $document) {
                $gaps = array_merge($gaps, $this->documentGaps($stripe, $document));
            }

            return $gaps;
        }

        return match ($lane) {
            'orphaned' => $this->orphanedStripeInvoices($stripe, $filters),
            'duplicates' => $this->duplicateDocuments($filters),
            'refunds' => $this->refundGaps($stripe, $filters),
            'settlements' => $this->settlementGaps($stripe, $filters),
            'credits' => $this->creditGaps($stripe, $filters),
            'credit_notes' => $this->creditNoteGaps($stripe, $filters),
            'numbering' => $this->numberingGaps($filters),
        };
    }

    /**
     * Open findings, worst first, for the reconciliation page and the daily report.
     *
     * @param array<string, mixed> $filters status, type, severity, business_id, limit
     * @return array<int, object>
     */
    public function open(array $filters = []): array
    {
        if (! Schema::hasTable('commercial_reconciliation_findings')) {
            return [];
        }

        return DB::table('commercial_reconciliation_findings')
            ->when(isset($filters['status']), fn ($query) => $query->where('status', (string) $filters['status']))
            ->when(! isset($filters['status']), fn ($query) => $query->whereIn('status', ['open', 'reviewing']))
            ->when(isset($filters['type']), fn ($query) => $query->where('type', (string) $filters['type']))
            ->when(isset($filters['severity']), fn ($query) => $query->where('severity', (string) $filters['severity']))
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            // Worst first, then oldest: the list a finance admin works down has to put the money at the top and
            // stay in the same order between two reloads of an unchanged table.
            ->orderByRaw("case severity when 'critical' then 0 when 'warning' then 1 else 2 end")
            ->orderBy('id')->limit((int) ($filters['limit'] ?? 100))->get()->all();
    }

    /** @return array<string, int> how many findings sit in each state, for the finance overview */
    public function counts(): array
    {
        if (! Schema::hasTable('commercial_reconciliation_findings')) {
            return array_fill_keys(self::STATUSES, 0);
        }

        $counts = array_fill_keys(self::STATUSES, 0);
        foreach (DB::table('commercial_reconciliation_findings')->selectRaw('status, count(*) as total')->groupBy('status')->get() as $row) {
            $counts[(string) $row->status] = (int) $row->total;
        }

        return $counts;
    }

    // ---------------------------------------------------------------- the fourteen comparisons

    /**
     * The per-invoice lane. A Stripe invoice that cannot be read is reported only by `existence`: a timeout is not
     * a disagreement about money, and recording it as one would bury the findings that are.
     *
     * @return array<int, array<string, mixed>>
     */
    private function documentGaps(StripeClient $stripe, BusinessInvoice $document): array
    {
        $reference = (string) $document->stripe_invoice_id;
        $keys = [
            'business_id' => $this->nullableInt($document->business_id),
            'document_id' => (int) $document->id,
            'stripe_reference' => $reference !== '' ? $reference : null,
        ];

        if ($reference === '') {
            if ($document->finalized_at === null || (int) $document->total_minor === 0) {
                return [];
            }

            return [$this->gap('existence', 'missing_stripe', 'invoice', $keys + [
                'field' => 'stripe_invoice_id', 'local' => (string) ($document->number ?: $document->id),
                'remote' => 'no reference stored', 'severity' => 'critical',
                'detail' => 'Invoice ' . $document->id . ' is finalized for ' . (int) $document->total_minor
                    . ' pence and stores no Stripe invoice at all, so nothing was ever billed for it.',
            ])];
        }

        $read = $this->read($stripe, 'invoice', $reference);
        if ($read['error'] !== null) {
            return [];
        }

        if ($read['object'] === null) {
            return [$this->gap('existence', 'missing_stripe', 'invoice', $keys + [
                'field' => 'stripe_invoice_id', 'local' => (string) ($document->number ?: $document->id),
                'remote' => 'not found', 'severity' => 'warning',
                'detail' => 'Motonos holds invoice ' . $document->id . ' pointing at Stripe invoice ' . $reference
                    . ', which Stripe says does not exist. The document was kept: only a person decides which side is wrong.',
            ])];
        }

        $invoice = $read['object'];
        $lines = $this->lines($stripe, $reference);
        $view = (array) ($document->stripe_view ?? []);

        // Stripe exposes its pre-tax money under two names across API versions, and its VAT both as one field and as
        // per-rate amounts. Whichever carries a figure is the one compared, so a change of representation - or of
        // API version - cannot read as a disagreement about money.
        $stripeSubtotal = (int) ($invoice->total_excluding_tax ?? $invoice->subtotal ?? 0);
        $stripeTax = $this->stripeTax($invoice);
        $expectedSubtotal = isset($view['subtotal_minor']) ? (int) $view['subtotal_minor'] : (int) $document->net_minor;
        $expectedTax = isset($view['tax_minor']) ? (int) $view['tax_minor'] : (int) $document->tax_minor;

        $gaps = array_values(array_filter([
            $this->periodGap('period_start', $document->period_start, $invoice->period_start ?? null, $keys),
            $this->periodGap('period_end', $document->period_end, $invoice->period_end ?? null, $keys),
            $this->difference('currency', 'currency', 'invoice', 'currency', strtoupper((string) $document->currency),
                strtoupper((string) ($invoice->currency ?? '')), 'critical', $keys,
                'the currency the customer is billed in cannot be two things at once'),
            $this->difference('net', 'amount', 'invoice', 'subtotal_minor', $expectedSubtotal, $stripeSubtotal, 'critical', $keys,
                'Stripe shows ' . $stripeSubtotal . ' pence before VAT against the ' . $expectedSubtotal . ' pence the Motonos document expects'
                    . (isset($view['subtotal_minor']) ? ' (as recorded at sync time)' : ' (the stored net amount)')),
            $this->difference('vat', 'vat', 'invoice', 'tax_minor', $expectedTax, $stripeTax, 'critical', $keys,
                'the VAT Stripe would report for this invoice is not the VAT Motonos recorded'),
            $this->difference('payment_status', 'status', 'invoice', 'status', (string) $document->status,
                (string) ($invoice->status ?? ''), 'critical', $keys,
                'who owes what is decided by both systems, and they disagree'),
            $this->difference('payment_status', 'amount', 'invoice', 'remaining_minor', (int) $document->remaining_minor,
                (int) ($invoice->amount_remaining ?? 0), 'warning', $keys,
                'the amount still owed on the Motonos row is not what Stripe says is outstanding'),
            $this->ledgerGap($document, $invoice, $keys),
            $this->numberGap($document, $invoice, $keys),
        ]));

        // Stripe kept its invoice but not its line list. Nothing that needs the lines is measured then: a hiccup on
        // that endpoint is not evidence that lines are missing, and reporting it as one would invent money findings.
        if ($this->lineReadFailed($reference)) {
            return $gaps;
        }

        return array_merge($gaps, array_values(array_filter([
            $this->discountGap($document, $lines, $keys),
            $this->bookingFeeGap($document, $lines, $keys),
        ])), $this->lineGaps($document, $lines, $expectedTax, $expectedSubtotal));
    }

    /** Whether Stripe refused the line list for an invoice during this sweep. */
    private function lineReadFailed(string $invoiceId): bool
    {
        return ($this->seen['lines:' . $invoiceId]['error'] ?? null) !== null;
    }

    /** Stripe has reported invoice VAT both as one field and as per-rate amounts; take whichever carries money. */
    private function stripeTax(object $invoice): int
    {
        $reported = array_sum(array_map(fn ($amount) => (int) ($amount->amount ?? 0), (array) ($invoice->total_tax_amounts ?? [])));

        return $reported > 0 ? $reported : (int) ($invoice->tax ?? 0);
    }

    /**
     * Billing periods are date ranges, and Stripe stamps its boundaries with the instant it computed them. They are
     * therefore compared by day: a few hours of clock skew is not a period disagreement, a different billing month
     * is - and that is the one a customer would notice on an invoice.
     */
    private function periodGap(string $field, mixed $local, mixed $remote, array $keys): ?array
    {
        if ($local === null || ! is_int($remote)) {
            return null;
        }

        $ours = $local instanceof DateTimeInterface ? CarbonImmutable::instance($local)->utc() : CarbonImmutable::parse((string) $local, 'UTC');
        $theirs = CarbonImmutable::createFromTimestampUTC($remote);
        if ($ours->toDateString() === $theirs->toDateString()) {
            return null;
        }

        $days = (int) round(abs($ours->diffInDays($theirs, false)));

        return $this->gap('period', 'period', 'invoice', $keys + [
            'field' => $field, 'local' => $ours->toDateString(), 'remote' => $theirs->toDateString(),
            'severity' => $days > 1 ? 'warning' : 'notice',
            'detail' => 'Invoice ' . $keys['document_id'] . ' is dated ' . $field . ' ' . $ours->toDateString()
                . ' while Stripe has ' . $theirs->toDateString() . ' (' . $days . ' day difference).',
        ]);
    }

    /**
     * The receivable the ledger still carries, against what Stripe says is outstanding. This is the comparison that
     * catches money which arrived without ever being posted - and it only runs for documents the ledger raised,
     * because a mirrored pre-Phase-7 invoice has no Motonos receivable to compare.
     */
    private function ledgerGap(BusinessInvoice $document, object $invoice, array $keys): ?array
    {
        if (! Schema::hasTable('commercial_financial_ledger')) {
            return null;
        }

        $raised = DB::table('commercial_financial_ledger')
            ->where('document_type', 'invoice')->where('document_id', (int) $document->id)->exists();
        if (! $raised) {
            return null;
        }

        return $this->difference('payment_status', 'status', 'invoice', 'ledger_receivable',
            $this->payments->receivable((int) $document->id), (int) ($invoice->amount_remaining ?? 0), 'critical', $keys,
            'the Motonos ledger still carries a receivable Stripe does not see (or the other way round); neither figure was adjusted');
    }

    /** Discounts live per line on both sides: Motonos stores them on the line, Stripe shows them on the line. */
    private function discountGap(BusinessInvoice $document, array $lines, array $keys): ?array
    {
        if (! $this->isComputed($document)) {
            return null;
        }

        $local = (int) DB::table('commercial_invoice_items')->where('invoice_id', (int) $document->id)->sum('discount_amount');
        $remote = 0;
        foreach ($lines as $line) {
            $remote += (int) ($line->discount_amount ?? max(0, (int) ($line->amount_excluding_tax ?? 0) - (int) ($line->amount ?? 0)));
        }

        if ($local === $remote && $local === (int) $document->discount_minor) {
            return null;
        }

        return $this->gap('discount', 'discount', 'invoice', $keys + [
            'field' => 'discount_minor', 'local' => (string) $local, 'remote' => (string) $remote, 'severity' => 'warning',
            'detail' => 'Invoice ' . $document->id . ': its lines discount ' . $local . ' pence, the document header says '
                . (int) $document->discount_minor . ' pence and Stripe shows ' . $remote . ' pence of discounts.',
        ]);
    }

    /**
     * A Hub booking fee exists in three places that must agree: the fee ledger that accrued it, the invoice line
     * that bills it, and the Stripe line the renewal path attached. A fee marked invoiced with no line behind it is
     * a business that believes it charged money it never did.
     */
    private function bookingFeeGap(BusinessInvoice $document, array $lines, array $keys): ?array
    {
        if (! Schema::hasTable('hub_booking_fees') || ! Schema::hasTable('commercial_invoice_items') || ! $this->isComputed($document)) {
            return null;
        }

        $reference = (string) $document->stripe_invoice_id;
        $fees = DB::table('hub_booking_fees')->where('business_id', (int) $document->business_id)
            ->whereIn('collection_status', ['reserved_for_monthly_invoice', 'invoiced', 'collected'])
            ->where(fn ($query) => $query->where('reservation_reference', $reference)->orWhere('collection_reference', $reference))
            ->get(['booking_id', 'net_minor']);

        $billed = DB::table('commercial_invoice_items')->where('invoice_id', (int) $document->id)
            ->where('charge_type', 'hub_booking_fee')->get(['net_amount']);

        if ($fees->isEmpty()) {
            return $billed->isEmpty() ? null : $this->gap('booking_fee', 'booking_fee', 'invoice', $keys + [
                'field' => 'hub_booking_fee_lines', 'local' => (string) $billed->count(), 'remote' => 'no fee accrued',
                'severity' => 'critical',
                'detail' => 'Invoice ' . $document->id . ' bills ' . $billed->count() . ' booking fee line(s) worth '
                    . (int) $billed->sum('net_amount') . ' pence that the fee ledger never accrued for ' . $reference . '.',
            ]);
        }

        if ($billed->count() !== $fees->count()) {
            return $this->gap('booking_fee', 'booking_fee', 'invoice', $keys + [
                'field' => 'hub_booking_fee_lines', 'local' => (string) $billed->count(),
                'remote' => implode(',', $fees->map(fn ($fee) => (int) $fee->booking_id)->all()), 'severity' => 'critical',
                'detail' => 'The booking fee ledger reserves ' . $fees->count() . ' fee(s) [' . implode(', ', $fees->pluck('booking_id')->all())
                    . '] to invoice ' . $document->id . ' but the document bills ' . $billed->count() . ' booking fee line(s).',
            ]);
        }

        $ledgerNet = (int) $fees->sum('net_minor');
        if ($ledgerNet !== (int) $billed->sum('net_amount')) {
            return $this->gap('booking_fee', 'booking_fee', 'invoice', $keys + [
                'field' => 'hub_booking_fee_minor', 'local' => (string) (int) $billed->sum('net_amount'),
                'remote' => (string) $ledgerNet, 'severity' => 'critical',
                'detail' => 'Invoice ' . $document->id . ' bills ' . (int) $billed->sum('net_amount')
                    . ' pence of booking fees while the fee ledger accrued ' . $ledgerNet . ' pence for the same reference.',
            ]);
        }

        $onStripe = 0;
        foreach ($lines as $line) {
            $onStripe += (int) ($line->amount_excluding_tax ?? $line->amount ?? 0);
        }
        $billable = (int) $fees->where('net_minor', '>', 0)->sum('net_minor');

        // Only invoices that do carry tagged fee lines are measured against Stripe: the pre-Phase-7 renewal path
        // attaches fees under its own metadata, and a Motonos-only document that was never synced has nothing to
        // disagree with.
        if ($billable > 0 && $this->hasHubLines($lines) && $onStripe !== $billable) {
            return $this->gap('booking_fee', 'booking_fee', 'invoice', $keys + [
                'field' => 'hub_booking_fee_stripe_minor', 'local' => (string) $billable, 'remote' => (string) $onStripe,
                'severity' => 'warning',
                'detail' => 'Stripe carries ' . $onStripe . ' pence of booking fee lines on ' . $reference
                    . ' against ' . $billable . ' pence accrued by the Motonos fee ledger.',
            ]);
        }

        return null;
    }

    /**
     * Lines are matched on the Stripe line id Motonos stored when it attached them, never on description text:
     * anything looser would report a difference every time a line was reworded. Zero-value charges are excluded on
     * both sides, because a free line is deliberately shown on Motonos paper and never attached to Stripe.
     *
     * @return array<int, array<string, mixed>>
     */
    private function lineGaps(BusinessInvoice $document, array $lines, int $expectedTax, int $expectedSubtotal): array
    {
        if (! $this->isComputed($document) || ! Schema::hasTable('commercial_invoice_items')) {
            return [];
        }

        $stored = DB::table('commercial_invoice_items')->where('invoice_id', (int) $document->id)->get();
        $reference = (string) $document->stripe_invoice_id;
        $keys = ['business_id' => $this->nullableInt($document->business_id), 'document_id' => (int) $document->id,
            'stripe_reference' => $reference];

        $remote = [];
        foreach ($lines as $line) {
            if ((int) ($line->amount ?? 0) !== 0) {
                $remote[(string) $line->id] = $line;
            }
        }

        $billable = $stored->filter(fn (object $item) => (int) $item->gross_amount !== 0);

        // A document whose VAT rides inside its line amounts has to be measured per line the same way Stripe added
        // it up, or every correctly issued embedded-tax invoice would read as fourteen wrong lines.
        $embedded = $expectedTax === 0 && $expectedSubtotal > (int) $stored->sum('net_amount');

        $gaps = [];
        if ($billable->count() !== count($remote)) {
            $gaps[] = $this->gap('line_count', 'line_count', 'invoice', $keys + [
                'field' => 'line_count', 'local' => (string) $billable->count(), 'remote' => (string) count($remote),
                'severity' => 'warning',
                'detail' => 'Invoice ' . $document->id . ' presents ' . $billable->count() . ' billable line(s) on Motonos paper '
                    . 'and ' . count($remote) . ' on Stripe. The lines themselves are compared separately.',
            ]);
        }

        foreach ($stored as $item) {
            $lineId = (string) ($item->stripe_invoice_line_id ?? '');

            if ($lineId === '' || ! isset($remote[$lineId])) {
                if ((int) $item->gross_amount !== 0) {
                    $gaps[] = $this->gap('line_count', 'line_count', 'invoice_item', [
                        'business_id' => $this->nullableInt($item->business_id), 'document_id' => (int) $item->id,
                        'stripe_reference' => $lineId !== '' ? $lineId : $reference,
                    ] + [
                        'field' => 'stripe_invoice_line_id', 'local' => (string) $item->charge_type,
                        'remote' => 'no such line', 'severity' => 'warning',
                        'detail' => 'Line ' . $item->id . ' (' . $item->charge_type . ') is worth ' . (int) $item->gross_amount
                            . ' pence on invoice ' . $document->id . ' but has no matching line on the Stripe invoice.',
                    ]);
                }
                continue;
            }

            $line = $remote[$lineId];
            unset($remote[$lineId]);

            $expected = $embedded ? (int) $item->gross_amount : (int) $item->net_amount;
            $shown = (int) ($line->amount_excluding_tax ?? $line->amount ?? 0);

            if ($expected === $shown) {
                continue;
            }

            $gaps[] = $this->gap('line_amount', 'line_amount', 'invoice_item', [
                'business_id' => $this->nullableInt($item->business_id), 'document_id' => (int) $item->id,
                'stripe_reference' => $lineId,
            ] + [
                'field' => 'amount', 'local' => (string) $expected, 'remote' => (string) $shown, 'severity' => 'critical',
                'detail' => 'Line ' . $item->id . ' (' . $item->charge_type . ') on invoice ' . $document->id . ' is worth '
                    . $expected . ' pence as Motonos bills it; Stripe line ' . $lineId . ' shows ' . $shown . '.',
            ]);
        }

        foreach ($remote as $lineId => $line) {
            $gaps[] = $this->gap('line_count', 'missing_local', 'invoice', $keys + [
                'field' => 'stripe_line_without_document', 'local' => 'no such line',
                'remote' => (string) (int) ($line->amount ?? 0), 'severity' => 'critical',
                'detail' => 'Stripe line ' . $lineId . ' bills ' . (int) ($line->amount ?? 0) . ' pence on ' . $reference
                    . ' (' . Str::limit((string) ($line->description ?? ''), 80) . ') and no Motonos line accounts for it.',
            ]);
        }

        return $gaps;
    }

    /** The legal numbers, which a VAT inspection notices before Motonos does. */
    private function numberGap(BusinessInvoice $document, object $invoice, array $keys): ?array
    {
        $number = trim((string) ($document->number ?? ''));
        $stripeNumber = trim((string) ($invoice->number ?? ''));

        if ($number === '') {
            if ($stripeNumber === '' || $document->finalized_at === null) {
                return null;
            }

            return $this->gap('numbering', 'numbering', 'invoice', $keys + [
                'field' => 'number', 'local' => 'none', 'remote' => $stripeNumber, 'severity' => 'critical',
                'detail' => 'Stripe numbers this invoice ' . $stripeNumber . ' but the Motonos document carries no number, so it cannot be quoted in a VAT return.',
            ]);
        }

        if ($stripeNumber !== '' && $stripeNumber !== $number) {
            return $this->gap('numbering', 'numbering', 'invoice', $keys + [
                'field' => 'number', 'local' => $number, 'remote' => $stripeNumber, 'severity' => 'warning',
                'detail' => 'Invoice ' . $document->id . ' is numbered ' . $number . ' by Motonos (' . ($document->number_source ?: 'unknown source')
                    . ') while Stripe calls the same invoice ' . $stripeNumber . '.',
            ]);
        }

        return null;
    }

    /**
     * Stripe invoices no Motonos row points at. A missed webhook leaves the customer billed and the platform blind,
     * which is the most expensive kind of silence a billing system can have.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function orphanedStripeInvoices(StripeClient $stripe, array $filters): array
    {
        if (isset($filters['invoice_id']) || ! Schema::hasTable('business_subscriptions')) {
            return [];
        }

        $customers = DB::table('business_subscriptions')->whereNotNull('stripe_customer_id')
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            ->orderBy('business_id')->limit($this->scope($filters)['businesses'])->distinct()
            ->pluck('business_id', 'stripe_customer_id');

        $gaps = [];
        foreach ($customers as $customer => $businessId) {
            foreach ($this->remoteInvoices($stripe, (string) $customer) as $invoice) {
                $id = (string) ($invoice->id ?? '');
                if ($id === '' || (int) ($invoice->total ?? 0) === 0 || BusinessInvoice::query()->where('stripe_invoice_id', $id)->exists()) {
                    continue;
                }

                $gaps[] = $this->gap('existence', 'missing_local', 'invoice', [
                    'business_id' => (int) $businessId ?: null, 'document_id' => null, 'stripe_reference' => $id,
                ] + [
                    'field' => 'stripe_invoice_id', 'local' => 'no document', 'remote' => (string) (int) $invoice->total,
                    'severity' => 'critical',
                    'detail' => 'Stripe holds invoice ' . $id . ' for customer ' . $customer . ' totalling '
                        . (int) $invoice->total . ' pence and Motonos has no record of it.',
                ]);
            }
        }

        return $gaps;
    }

    /**
     * Two documents covering one billing period, or one Stripe charge claimed by two payment rows. Both are
     * duplicates the unique indexes cannot always prevent: the period index is only applied when the data a
     * deployment already has allows it, and 000014 deliberately widened the charge key so several refunds of one
     * payment remain possible.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function duplicateDocuments(array $filters): array
    {
        $gaps = [];
        $scope = $this->scope($filters);

        $periods = DB::table('commercial_subscription_invoices')
            ->selectRaw('business_subscription_id, period_start, period_end, count(*) as copies, min(id) as first_id, max(id) as last_id, max(business_id) as business_id')
            ->whereNotNull('period_start')->whereNotNull('period_end')
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            ->groupBy('business_subscription_id', 'period_start', 'period_end')
            ->havingRaw('count(*) > 1')->limit($scope['documents'])->get();

        foreach ($periods as $row) {
            $gaps[] = $this->gap('existence', 'duplicate', 'invoice', [
                'business_id' => $this->nullableInt($row->business_id), 'document_id' => (int) $row->last_id,
                'stripe_reference' => null,
            ] + [
                'field' => 'billing_period', 'local' => 'invoice ' . $row->first_id . ' and invoice ' . $row->last_id,
                'remote' => (string) $row->copies, 'severity' => 'critical',
                'detail' => $row->copies . ' invoice documents cover subscription ' . $row->business_subscription_id
                    . ' from ' . $row->period_start . ' to ' . $row->period_end . '. One period may only be billed once.',
            ]);
        }

        if (! Schema::hasTable('commercial_payment_transactions')) {
            return $gaps;
        }

        // A refund is proved by its refund id and a payment by its charge id: several partial refunds of one charge
        // share the charge id legitimately, which is exactly what migration 000014 made possible.
        $clones = DB::table('commercial_payment_transactions')
            ->selectRaw("transaction_type, coalesce(stripe_refund_id, stripe_charge_id) as proof, count(*) as copies,
                min(id) as first_id, max(id) as last_id, max(business_id) as business_id")
            ->whereNotNull(DB::raw('coalesce(stripe_refund_id, stripe_charge_id)'))
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            ->groupBy('transaction_type', DB::raw('coalesce(stripe_refund_id, stripe_charge_id)'))
            ->havingRaw('count(*) > 1')->limit($scope['documents'])->get();

        foreach ($clones as $row) {
            $proof = (string) $row->proof;
            $gaps[] = $this->gap('existence', 'duplicate', 'payment', [
                'business_id' => $this->nullableInt($row->business_id), 'document_id' => (int) $row->last_id,
                'stripe_reference' => $proof,
            ] + [
                'field' => 'stripe_reference', 'local' => 'row ' . $row->first_id . ' and row ' . $row->last_id,
                'remote' => (string) $row->copies, 'severity' => (string) $row->transaction_type === 'payment' ? 'critical' : 'warning',
                'detail' => $row->copies . ' rows of type ' . $row->transaction_type . ' claim the same Stripe object ' . $proof
                    . ', which would settle the same money twice.',
            ]);
        }

        return $gaps;
    }

    /**
     * Refunds: each local row against the Stripe refund it claims, the total refunded on a charge against what
     * Stripe itself gave back, and the ceiling that needs no Stripe call at all - more refunded than collected.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function refundGaps(StripeClient $stripe, array $filters): array
    {
        if (! Schema::hasTable('commercial_payment_transactions')) {
            return [];
        }

        $scope = $this->scope($filters);
        $gaps = [];
        $refunds = DB::table('commercial_payment_transactions')->where('transaction_type', 'refund')
            ->whereNotIn('status', ['failed', 'cancelled', 'rejected'])
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            ->when(isset($filters['invoice_id']), fn ($query) => $query->where('invoice_id', (int) $filters['invoice_id']))
            ->orderBy('id')->limit($scope['documents'])->get();

        $byCharge = [];
        foreach ($refunds as $refund) {
            $id = (string) ($refund->stripe_refund_id ?? '');
            $keys = ['business_id' => $this->nullableInt($refund->business_id), 'document_id' => (int) $refund->id,
                'stripe_reference' => $id !== '' ? $id : null];

            if ($id === '') {
                if ((string) $refund->status === 'succeeded') {
                    $gaps[] = $this->gap('refund', 'missing_stripe', 'refund', $keys + [
                        'field' => 'stripe_refund_id', 'local' => (string) (int) $refund->amount_minor,
                        'remote' => 'no refund recorded', 'severity' => 'critical',
                        'detail' => 'Refund row ' . $refund->id . ' claims ' . (int) $refund->amount_minor
                            . ' pence has been given back and stores no Stripe refund to prove it.',
                    ]);
                }
                continue;
            }

            $read = $this->read($stripe, 'refund', $id);
            if ($read['error'] !== null) {
                continue;
            }

            if ($read['object'] === null) {
                $gaps[] = $this->gap('refund', 'missing_stripe', 'refund', $keys + [
                    'field' => 'stripe_refund_id', 'local' => (string) (int) $refund->amount_minor, 'remote' => 'not found',
                    'severity' => 'critical',
                    'detail' => 'Motonos records a refund of ' . (int) $refund->amount_minor . ' pence as Stripe refund ' . $id
                        . ', which Stripe does not have. The customer has not been given that money back.',
                ]);
                continue;
            }

            $remote = (int) ($read['object']->amount ?? 0);
            if ($remote !== (int) $refund->amount_minor) {
                $gaps[] = $this->gap('refund', 'refund', 'refund', $keys + [
                    'field' => 'amount', 'local' => (string) (int) $refund->amount_minor, 'remote' => (string) $remote,
                    'severity' => 'critical',
                    'detail' => 'Stripe refund ' . $id . ' is worth ' . $remote . ' pence; Motonos row ' . $refund->id
                        . ' books ' . (int) $refund->amount_minor . ' pence.',
                ]);
            }

            if ((string) ($read['object']->status ?? '') === 'failed') {
                $gaps[] = $this->gap('refund', 'status', 'refund', $keys + [
                    'field' => 'refund_status', 'local' => (string) $refund->status, 'remote' => 'failed',
                    'severity' => 'critical',
                    'detail' => 'Stripe refund ' . $id . ' failed, but the Motonos row ' . $refund->id . ' is still '
                        . $refund->status . '. The money never left.',
                ]);
            }

            $charge = (string) ($refund->stripe_charge_id ?? '');
            if ($charge !== '') {
                $byCharge[$charge][] = (int) $refund->amount_minor;
            }
        }

        foreach ($byCharge as $charge => $amounts) {
            $read = $this->read($stripe, 'charge', $charge);
            if ($read['object'] === null) {
                continue;
            }

            $given = (int) ($read['object']->amount_refunded ?? 0);
            if (array_sum($amounts) === $given) {
                continue;
            }

            $gaps[] = $this->gap('refund', 'refund', 'payment', [
                'business_id' => null, 'document_id' => null, 'stripe_reference' => $charge,
            ] + [
                'field' => 'amount_refunded', 'local' => (string) array_sum($amounts), 'remote' => (string) $given,
                'severity' => array_sum($amounts) > $given ? 'critical' : 'warning',
                'detail' => 'Motonos books ' . array_sum($amounts) . ' pence of refunds against charge ' . $charge
                    . ' while Stripe has returned ' . $given . ' pence. No refund was issued or reversed.',
            ]);
        }

        if (! Schema::hasTable('commercial_subscription_invoices')) {
            return $gaps;
        }

        $overshot = DB::table('commercial_payment_transactions')
            ->selectRaw("invoice_id, max(business_id) as business_id,
                sum(case when transaction_type = 'refund' then amount_minor else 0 end) as refunded,
                sum(case when transaction_type = 'payment' then amount_minor else 0 end) as collected")
            ->whereNotNull('invoice_id')->where('status', 'succeeded')
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            ->groupBy('invoice_id')
            ->havingRaw("sum(case when transaction_type = 'refund' then amount_minor else 0 end) > sum(case when transaction_type = 'payment' then amount_minor else 0 end)")
            ->limit($scope['documents'])->get();

        foreach ($overshot as $row) {
            $gaps[] = $this->gap('refund', 'refund', 'invoice', [
                'business_id' => $this->nullableInt($row->business_id), 'document_id' => (int) $row->invoice_id,
                'stripe_reference' => null,
            ] + [
                'field' => 'refunded_beyond_collected', 'local' => (string) (int) $row->refunded,
                'remote' => (string) (int) $row->collected, 'severity' => 'critical',
                'detail' => 'Invoice ' . $row->invoice_id . ' has ' . (int) $row->refunded . ' pence of succeeded refunds against '
                    . (int) $row->collected . ' pence of succeeded payments, which the refund ceiling is meant to make impossible.',
            ]);
        }

        return $gaps;
    }

    /**
     * What Stripe settled for a Hub payment against what the settlement row claims. This lane only runs once the
     * Connect feed is switched on (gap A): comparing an empty table would report nothing either way, and saying so
     * is more honest than implying the check passed.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function settlementGaps(StripeClient $stripe, array $filters): array
    {
        if (! $this->gates->configured('settlement_ledger') || ! Schema::hasTable('commercial_payment_settlements')) {
            return [];
        }

        $gaps = [];
        $rows = DB::table('commercial_payment_settlements')
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            ->orderBy('id')->limit($this->scope($filters)['documents'])->get();

        foreach ($rows as $row) {
            $keys = ['business_id' => $this->nullableInt($row->business_id), 'document_id' => (int) $row->id,
                'stripe_reference' => (string) ($row->stripe_charge_id ?: $row->stripe_payment_intent_id)];

            $charge = (string) ($row->stripe_charge_id ?? '');
            if ($charge === '') {
                $gaps[] = $this->gap('settlement', 'settlement', 'settlement', $keys + [
                    'field' => 'stripe_charge_id', 'local' => (string) (int) $row->gross_minor,
                    'remote' => 'no charge recorded', 'severity' => 'warning',
                    'detail' => 'Settlement ' . $row->id . ' claims ' . (int) $row->gross_minor
                        . ' pence with no Stripe charge behind it, so nothing can be proved about it.',
                ]);
                continue;
            }

            $read = $this->read($stripe, 'charge', $charge);
            if ($read['object'] === null) {
                $gaps[] = $this->gap('settlement', 'missing_stripe', 'settlement', $keys + [
                    'field' => 'stripe_charge_id', 'local' => (string) (int) $row->gross_minor, 'remote' => 'not found',
                    'severity' => 'warning',
                    'detail' => 'Settlement ' . $row->id . ' points at charge ' . $charge . ', which Stripe does not have.',
                ]);
                continue;
            }

            $chargeObject = $read['object'];
            $captured = (int) ($chargeObject->amount_captured ?? $chargeObject->amount ?? 0);
            $expectedNet = (int) $row->gross_minor - (int) $row->fee_minor - (int) $row->stripe_processing_fee_minor;

            foreach ([
                ['gross_minor', (int) $row->gross_minor, $captured, 'critical', 'Stripe captured ' . $captured . ' pence on charge ' . $charge . ' while settlement ' . $row->id . ' records a gross of ' . (int) $row->gross_minor . ' pence.'],
                ['refunded_minor', (int) $row->refunded_minor, (int) ($chargeObject->amount_refunded ?? 0), 'critical', 'Stripe has refunded ' . (int) ($chargeObject->amount_refunded ?? 0) . ' pence of charge ' . $charge . '; the settlement row says ' . (int) $row->refunded_minor . ' pence.'],
                ['settlement_minor', (int) $row->settlement_minor, $expectedNet, 'critical', 'Settlement ' . $row->id . ' totals ' . (int) $row->settlement_minor . ' pence, which is not gross ' . (int) $row->gross_minor . ' less platform fee ' . (int) $row->fee_minor . ' less processing fee ' . (int) $row->stripe_processing_fee_minor . '.'],
                ['currency', strtoupper((string) $row->currency), strtoupper((string) ($chargeObject->currency ?? '')), 'critical', 'The settlement is held in a different currency from the charge it came from.'],
            ] as [$field, $local, $remote, $severity, $detail]) {
                if ($local === $remote) {
                    continue;
                }

                $gaps[] = $this->gap('settlement', 'settlement', 'settlement', $keys + [
                    'field' => $field, 'local' => (string) $local, 'remote' => (string) $remote,
                    'severity' => $severity, 'detail' => $detail,
                ]);
            }
        }

        return $gaps;
    }

    /**
     * Account credit, both ways: what the ledger derived as owed to the business, against the balance Stripe holds
     * for the customer. Stripe's convention is a negative balance when it owes money, so the sign is normalised
     * here rather than at the finding. An automatic top-up in either direction would be the platform inventing
     * money, which is exactly what this comparison exists to catch.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function creditGaps(StripeClient $stripe, array $filters): array
    {
        if (! Schema::hasTable('commercial_financial_ledger')) {
            return [];
        }

        $gaps = [];
        foreach ($this->creditHolders($filters) as $businessId) {
            $local = max(0, $this->ledger->balance($businessId, 'customer_credit'));
            // Every credit row, whatever its state: the amount it states has to be the amount the ledger posted, or
            // the row has been edited away from the transactions that were meant to back it.
            $held = Schema::hasTable('commercial_business_credits')
                ? DB::table('commercial_business_credits')->where('business_id', $businessId)->orderBy('id')->get(['id', 'original_amount_minor'])
                : collect();
            $customer = $this->stripeCustomerFor($businessId);
            $remote = 'no Stripe customer on file';

            if ($customer !== null) {
                $read = $this->read($stripe, 'customer', $customer);

                if ($read['error'] !== null) {
                    // Stripe could not be asked, so there is nothing to say about its balance. That is reported as
                    // unreachable work, never as a disagreement, and the credit rows below are still audited.
                    $remote = null;
                } elseif ($read['object'] === null) {
                    $remote = 'customer not found';
                } else {
                    $remote = (string) max(0, -(int) ($read['object']->balance ?? 0));
                }
            }

            $keys = ['business_id' => $businessId, 'document_id' => null, 'stripe_reference' => $customer];

            // Silence on both sides is not a finding: a business with no credit in either system has nothing to
            // reconcile, and saying so once per sweep would bury the businesses that do hold credit.
            if ($remote !== null && (string) $local !== $remote && ($local > 0 || (int) $remote !== 0)) {
                $gaps[] = $this->gap('credit', 'credit', 'business_credit', $keys + [
                    'field' => 'customer_credit_balance', 'local' => (string) $local, 'remote' => $remote,
                    // Owed-more-than-Stripe-will-pay is the dangerous direction: it is a liability the platform
                    // cannot honour, so it is escalated rather than noted.
                    'severity' => $local > (is_numeric($remote) ? (int) $remote : 0) ? 'critical' : 'warning',
                    'detail' => 'The Motonos ledger has derived ' . $local . ' minor units of credit for business '
                        . $businessId . ' while Stripe reports ' . $remote . '. No balance was adjusted.',
                ]);
            }

            // A credit row that no ledger movement supports is a balance that exists only on paper, and it is the
            // one thing this table can be edited to claim.
            foreach ($held as $credit) {
                $posted = (int) DB::table('commercial_financial_ledger')
                    ->where('document_type', 'business_credit')->where('document_id', (int) $credit->id)->where('sign', 1)->sum('amount_minor');
                if ($posted === (int) $credit->original_amount_minor) {
                    continue;
                }

                $gaps[] = $this->gap('credit', 'credit', 'business_credit', [
                    'business_id' => $businessId, 'document_id' => (int) $credit->id, 'stripe_reference' => $customer,
                ] + [
                    'field' => 'granted_minor', 'local' => (string) (int) $credit->original_amount_minor,
                    'remote' => (string) $posted, 'severity' => 'critical',
                    'detail' => 'Credit row ' . $credit->id . ' states ' . (int) $credit->original_amount_minor
                        . ' minor units granted while the ledger has posted ' . $posted . ' for it. The row was left alone.',
                ]);
            }
        }

        return $gaps;
    }

    /**
     * Which businesses can hold credit. A subscription row is not a precondition: credit can be granted to a business
     * that never had a Stripe customer, and a business whose subscription went missing while its ledger still owes it
     * credit is precisely the failure this lane exists to notice. So the three places credit may be claimed from are
     * unioned instead of walking out from one of them.
     *
     * @param array<string, mixed> $filters
     * @return array<int, int>
     */
    private function creditHolders(array $filters): array
    {
        if (! Schema::hasTable('commercial_financial_ledger')) {
            return [];
        }

        $scoped = fn ($query) => $query->when(isset($filters['business_id']),
            fn ($inner) => $inner->where('business_id', (int) $filters['business_id']));

        $holders = [];
        $sources = [
            Schema::hasTable('business_subscriptions')
                ? $scoped(DB::table('business_subscriptions')->whereNotNull('stripe_customer_id'))->distinct()->pluck('business_id')
                : [],
            $scoped(DB::table('commercial_financial_ledger')->where('account', 'customer_credit'))->distinct()->pluck('business_id'),
            Schema::hasTable('commercial_business_credits')
                ? $scoped(DB::table('commercial_business_credits'))->distinct()->pluck('business_id')
                : [],
        ];

        foreach ($sources as $ids) {
            foreach ($ids as $id) {
                if ((int) $id > 0) {
                    $holders[(int) $id] = true;
                }
            }
        }

        $ids = array_keys($holders);
        sort($ids);

        return array_slice($ids, 0, $this->scope($filters)['businesses']);
    }

    /** The Stripe customer on file for a business, if it ever had one. Newest subscription wins, as in the sync services. */
    private function stripeCustomerFor(int $businessId): ?string
    {
        if (! Schema::hasTable('business_subscriptions')) {
            return null;
        }

        $customer = DB::table('business_subscriptions')->where('business_id', $businessId)
            ->whereNotNull('stripe_customer_id')->orderByDesc('id')->value('stripe_customer_id');

        return ($customer === null || trim((string) $customer) === '') ? null : (string) $customer;
    }

    /** Each issued credit note against the Stripe note it was mirrored to. */
    private function creditNoteGaps(StripeClient $stripe, array $filters): array
    {
        if (! Schema::hasTable('commercial_credit_notes')) {
            return [];
        }

        $gaps = [];
        $notes = DB::table('commercial_credit_notes')->where('status', 'issued')
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            ->orderBy('id')->limit($this->scope($filters)['documents'])->get();

        foreach ($notes as $note) {
            $id = (string) ($note->stripe_credit_note_id ?? '');
            $keys = ['business_id' => $this->nullableInt($note->business_id), 'document_id' => (int) $note->id,
                'stripe_reference' => $id !== '' ? $id : null];

            if ($id === '') {
                $gaps[] = $this->gap('credit', 'missing_stripe', 'credit_note', $keys + [
                    'field' => 'stripe_credit_note_id', 'local' => (string) (int) $note->total_minor,
                    'remote' => 'no credit note', 'severity' => 'warning',
                    'detail' => 'Credit note ' . $note->id . ' is issued for ' . (int) $note->total_minor
                        . ' pence but was never mirrored to Stripe, so the customer balance there does not reflect it.',
                ]);
                continue;
            }

            $read = $this->read($stripe, 'credit_note', $id);
            if ($read['error'] !== null) {
                continue;
            }

            if ($read['object'] === null) {
                $gaps[] = $this->gap('credit', 'missing_stripe', 'credit_note', $keys + [
                    'field' => 'stripe_credit_note_id', 'local' => (string) (int) $note->total_minor, 'remote' => 'not found',
                    'severity' => 'warning',
                    'detail' => 'Stripe does not have credit note ' . $id . ', which credit note ' . $note->id . ' is mirrored to.',
                ]);
                continue;
            }

            $remote = (int) ($read['object']->amount_total ?? $read['object']->amount ?? 0);
            if ($remote === (int) $note->total_minor) {
                continue;
            }

            $gaps[] = $this->gap('credit', 'credit', 'credit_note', $keys + [
                'field' => 'amount_total', 'local' => (string) (int) $note->total_minor, 'remote' => (string) $remote,
                'severity' => 'critical',
                'detail' => 'Stripe credit note ' . $id . ' is worth ' . $remote . ' pence; the Motonos note books '
                    . (int) $note->total_minor . ' pence.',
            ]);
        }

        return $gaps;
    }

    /**
     * The numbering lane that needs no Stripe call: a finalized document with no legal number, two documents
     * sharing one number, and a Motonos number that does not fit the pattern an admin approved.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    private function numberingGaps(array $filters): array
    {
        $gaps = [];
        $pattern = $this->settings->numberPattern('invoice');
        $seen = [];

        foreach ($this->documents($filters) as $document) {
            $number = trim((string) ($document->number ?? ''));
            $keys = ['business_id' => $this->nullableInt($document->business_id), 'document_id' => (int) $document->id,
                'stripe_reference' => (string) $document->stripe_invoice_id ?: null];

            if ($number === '') {
                if ($document->finalized_at !== null && (int) $document->total_minor > 0 && (string) $document->sync_status === 'synced') {
                    $gaps[] = $this->gap('numbering', 'numbering', 'invoice', $keys + [
                        'field' => 'number_missing', 'local' => 'none', 'remote' => (string) $document->number_source,
                        'severity' => 'critical',
                        'detail' => 'Invoice ' . $document->id . ' is issued for ' . (int) $document->total_minor
                            . ' pence and carries no legal number, so it cannot be quoted in a VAT return.',
                    ]);
                }
                continue;
            }

            if (isset($seen[$number])) {
                $gaps[] = $this->gap('numbering', 'duplicate', 'invoice', $keys + [
                    'field' => 'number', 'local' => $number, 'remote' => 'invoice ' . $seen[$number], 'severity' => 'critical',
                    'detail' => 'Invoices ' . $seen[$number] . ' and ' . $document->id . ' both carry the number ' . $number . '. A legal number must identify exactly one document.',
                ]);
            }
            $seen[$number] = (int) $document->id;

            // A number adopted from Stripe is Stripe's to fit; only the numbers Motonos allocated itself are
            // measured against the pattern an admin approved. Locally allocated rows are stamped 'motono'.
            if ((string) $document->number_source !== 'stripe' && ! $this->fitsPattern($pattern, $number)) {
                $gaps[] = $this->gap('numbering', 'numbering', 'invoice', $keys + [
                    'field' => 'number_pattern', 'local' => $number, 'remote' => $pattern, 'severity' => 'warning',
                    'detail' => 'Invoice ' . $document->id . ' is numbered ' . $number . ', which does not fit the approved pattern ' . $pattern . '.',
                ]);
            }
        }

        return $gaps;
    }

    // ---------------------------------------------------------------- the closing workflow

    /** Put a finding under investigation. It stays open in effect - nothing is erased by looking at it. */
    public function review(int $findingId, AdjustmentActor $actor, string $note): array
    {
        $row = $this->finding($findingId);
        $this->requirePerson($actor, 'reviewing reconciliation finding ' . $findingId);
        $this->requireNote($note, 'reviewing');

        if ((string) $row->status !== 'open') {
            throw new \RuntimeException('Finding ' . $findingId . ' is ' . $row->status . '; only an open finding can be taken into review.');
        }

        return $this->transition($findingId, 'reviewing', $actor, $note);
    }

    /**
     * Accept the difference as understood and close it without changing anything: the case where Stripe is the side
     * that is right for once, or where the local figure is deliberately different and the pattern has been agreed.
     */
    public function dismiss(int $findingId, AdjustmentActor $actor, string $note): array
    {
        $row = $this->finding($findingId);
        $this->requirePerson($actor, 'dismissing reconciliation finding ' . $findingId);
        $this->requireNote($note, 'dismissing');

        if (! in_array((string) $row->status, ['open', 'reviewing'], true)) {
            throw new \RuntimeException('Finding ' . $findingId . ' is already ' . $row->status . '. A closed finding is left as history.');
        }

        return $this->transition($findingId, 'dismissed', $actor, $note);
    }

    /**
     * Declare that the two sides agree now. Refused while the comparison still reproduces, because "corrected" that
     * only means "I stopped caring" would make the findings list lie.
     */
    public function correct(StripeClient $stripe, int $findingId, AdjustmentActor $actor, string $note): array
    {
        $row = $this->finding($findingId);
        $this->requirePerson($actor, 'correcting reconciliation finding ' . $findingId);
        $this->requireNote($note, 'correcting');

        if (! in_array((string) $row->status, ['open', 'reviewing'], true)) {
            throw new \RuntimeException('Finding ' . $findingId . ' is already ' . $row->status . '. A closed finding is left as history.');
        }

        if (! $this->recheck($stripe, $findingId)) {
            throw new \RuntimeException('Reconciliation finding ' . $findingId . ' still disagrees: the comparison reproduces, so it cannot be marked corrected. Fix the underlying document through an adjustment, or dismiss the finding with the reason.');
        }

        return $this->transition($findingId, 'corrected', $actor, $note);
    }

    /**
     * Re-run just this comparison and say whether it still disagrees. The finding is located by the same columns
     * that make it unique, so a re-run of the sweep can never answer a different question.
     */
    public function recheck(StripeClient $stripe, int $findingId): bool
    {
        $row = $this->finding($findingId);
        $identity = $this->identityOf((array) $row);
        $filters = [];

        if ($row->business_id !== null) {
            $filters['business_id'] = (int) $row->business_id;
        }
        if ((string) $row->document_type === 'invoice' && $row->document_id !== null) {
            $filters['invoice_id'] = (int) $row->document_id;
        }

        foreach ($this->discrepancies($stripe, $filters) as $gap) {
            if ($this->identity($gap) === $identity) {
                return false;
            }
        }

        return true;
    }

    // ---------------------------------------------------------------- internals

    /**
     * The only columns a workflow may write. Status, who resolved it, when, and an appended note: the two recorded
     * values stay exactly as the sweep read them, because they are the evidence.
     *
     * @param array<int, string> $from
     */
    private function transition(int $findingId, string $target, AdjustmentActor $actor, string $note): array
    {
        $row = $this->finding($findingId);
        $previous = trim((string) ($row->resolution_note ?? ''));

        DB::table('commercial_reconciliation_findings')->where('id', $findingId)->update([
            'status' => $target,
            'resolved_by' => $actor->id,
            'resolved_at' => now('UTC'),
            // Append-only: each decision is kept under the name of whoever made it, so the last word is a trail
            // rather than an overwrite.
            'resolution_note' => ($previous !== '' ? $previous . "\n" : '') . $target . ' by ' . $actor->label . ' (#' . $actor->id . '): ' . trim($note),
            'updated_at' => now('UTC'),
        ]);

        return (array) $this->finding($findingId);
    }

    private function finding(int $findingId): object
    {
        if (! Schema::hasTable('commercial_reconciliation_findings')) {
            throw new \RuntimeException('The reconciliation findings table has not been migrated yet.');
        }

        $row = DB::table('commercial_reconciliation_findings')->where('id', $findingId)->first();
        if ($row === null) {
            throw new \RuntimeException('There is no reconciliation finding ' . $findingId . '.');
        }

        return $row;
    }

    /** A scheduler may sweep, but it may never decide that a disagreement is resolved. */
    private function requirePerson(AdjustmentActor $actor, string $context): void
    {
        if (! $actor->isPerson()) {
            throw new \RuntimeException('An automated actor is not allowed to act on ' . $context . '; a person with the ' . self::PERMISSION . ' permission has to.');
        }

        if (! $actor->may(self::PERMISSION)) {
            throw new \RuntimeException('This account may not act on ' . $context . ': it needs the ' . self::PERMISSION . ' permission.');
        }
    }

    /** An empty note would make the resolution column useless to whoever reads it next quarter. */
    private function requireNote(string $note, string $verb): void
    {
        if (trim($note) === '') {
            throw new \RuntimeException('The note is required when ' . $verb . ' a reconciliation finding: it is the only record of why.');
        }
    }

    /** @param array<string, mixed> $gap */
    private function identity(array $gap): string
    {
        return $this->identityOf(['type' => $gap['type'], 'document_type' => $gap['document_type']] + $gap['facts']);
    }

    /** @param array<string, mixed> $row */
    private function identityOf(array $row): string
    {
        return implode('|', [
            (string) ($row['type'] ?? ''), (string) ($row['document_type'] ?? ''),
            $row['document_id'] === null ? '-' : (string) (int) $row['document_id'],
            $row['stripe_reference'] === null ? '-' : (string) $row['stripe_reference'],
            (string) ($row['field'] ?? ''),
        ]);
    }

    /**
     * Describe one disagreement. Both sides are kept exactly as they were read so the person resolving it can see
     * what each system claimed at the time, and `field` is stable so a re-run duplicates nothing.
     *
     * @param array<string, mixed> $facts
     * @return array{dimension: string, type: string, document_type: string, facts: array<string, mixed>}
     */
    private function gap(string $dimension, string $type, string $documentType, array $facts): array
    {
        return [
            'dimension' => $dimension,
            'type' => $type,
            'document_type' => $documentType,
            'facts' => [
                'business_id' => $facts['business_id'] ?? null,
                'document_id' => $facts['document_id'] ?? null,
                'stripe_reference' => $facts['stripe_reference'] ?? null,
                'field' => $facts['field'] ?? $dimension,
                'local' => isset($facts['local']) ? (string) $facts['local'] : null,
                'remote' => isset($facts['remote']) ? (string) $facts['remote'] : null,
                'severity' => $facts['severity'] ?? 'notice',
                'detail' => $facts['detail'] ?? null,
            ],
        ];
    }

    /**
     * Report a difference between two figures, or nothing at all when they agree. Called fourteen ways, so the
     * "no difference" case - which is what a healthy system produces - is written once.
     *
     * @param array<string, mixed> $keys
     */
    private function difference(string $dimension, string $type, string $documentType, string $field, mixed $local, mixed $remote, string $severity, array $keys, string $reason): ?array
    {
        if ($local === null && $remote === null) {
            return null;
        }

        if ((string) $local === (string) $remote) {
            return null;
        }

        return $this->gap($dimension, $type, $documentType, $keys + [
            'field' => $field, 'local' => $local, 'remote' => $remote, 'severity' => $severity,
            'detail' => 'Invoice ' . ($keys['document_id'] ?? '-') . ': ' . $field . ' is ' . $local . ' on Motonos paper and '
                . $remote . ' on Stripe - ' . $reason . '.',
        ]);
    }

    /**
     * One Stripe read per object per sweep, with a definitive "no such object" kept apart from "could not reach
     * Stripe". Only the first is a finding; the second is reported as unreachable work in the run summary.
     *
     * @return array{object: object|null, missing: bool, error: string|null}
     */
    private function read(StripeClient $stripe, string $kind, string $id): array
    {
        $key = $kind . ':' . $id;
        if (isset($this->seen[$key])) {
            return $this->seen[$key];
        }

        try {
            $object = match ($kind) {
                'invoice' => $stripe->invoices->retrieve($id),
                'charge' => $stripe->charges->retrieve($id),
                'refund' => $stripe->refunds->retrieve($id),
                'credit_note' => $stripe->creditNotes->retrieve($id),
                'customer' => $stripe->customers->retrieve($id),
                default => throw new \InvalidArgumentException('Reconciliation never reads a Stripe [' . $kind . '].'),
            };
            $read = ['object' => $object, 'missing' => false, 'error' => null];
        } catch (Throwable $exception) {
            $absent = $this->isAbsent($exception);
            $read = ['object' => null, 'missing' => $absent, 'error' => $absent ? null : $exception->getMessage()];
        }

        return $this->seen[$key] = $read;
    }

    /** Stripe answered "that object does not exist", as opposed to "I could not be reached right now". */
    private function isAbsent(Throwable $exception): bool
    {
        return $exception instanceof ApiErrorException && $exception->getHttpStatus() === 404;
    }

    /** @return array<int, object> every line of a Stripe invoice, across pages */
    private function lines(StripeClient $stripe, string $invoiceId): array
    {
        $key = 'lines:' . $invoiceId;
        if (isset($this->seen[$key])) {
            return $this->seen[$key]['lines'];
        }

        $lines = [];
        try {
            foreach ($stripe->invoices->allLines($invoiceId, ['limit' => 100])->autoPagingIterator() as $line) {
                $lines[] = $line;
            }
        } catch (Throwable $exception) {
            // An unreadable line list is not evidence of an absent line; the invoice-level comparisons still stand.
            $this->seen[$key] = ['lines' => [], 'error' => $exception->getMessage()];

            return [];
        }

        $this->seen[$key] = ['lines' => $lines, 'error' => null];

        return $lines;
    }

    /** @return array<int, object> the Stripe invoices recorded against one customer */
    private function remoteInvoices(StripeClient $stripe, string $customer): array
    {
        $key = 'list:' . $customer;
        if (isset($this->seen[$key])) {
            return $this->seen[$key]['list'];
        }

        $list = [];
        $error = null;
        try {
            foreach ((array) ($stripe->invoices->all(['customer' => $customer, 'limit' => 100])->data ?? []) as $invoice) {
                $list[] = $invoice;
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        $this->seen[$key] = ['list' => $list, 'error' => $error];

        return $list;
    }

    /**
     * The documents in scope. Drafts that were never synced are included, because "Stripe has nothing and we have a
     * document" is a question worth asking about a draft too - it just gets a different answer per comparison.
     *
     * @param array<string, mixed> $filters
     * @return array<int, BusinessInvoice>
     */
    private function documents(array $filters): array
    {
        return BusinessInvoice::query()
            ->when(isset($filters['business_id']), fn ($query) => $query->where('business_id', (int) $filters['business_id']))
            ->when(isset($filters['invoice_id']), fn ($query) => $query->where('id', (int) $filters['invoice_id']))
            ->when(isset($filters['sync_status']), fn ($query) => $query->where('sync_status', (string) $filters['sync_status']))
            ->orderBy('id')->limit($this->scope($filters)['documents'])->get()->all();
    }

    /** @param array<string, mixed> $filters @return array{documents: int, businesses: int} */
    private function scope(array $filters): array
    {
        return [
            'documents' => max(1, (int) ($filters['limit'] ?? 200)),
            'businesses' => max(1, (int) ($filters['business_limit'] ?? 100)),
        ];
    }

    /** Only Phase 7 computed documents have stored lines to compare, and only they claim a discount header. */
    private function isComputed(BusinessInvoice $document): bool
    {
        return $document->calculation_reference !== null && Schema::hasTable('commercial_invoice_items');
    }

    /** @return array<int, array<string, mixed>> a Stripe invoice whose lines carry a Hub booking fee marker */
    private function hasHubLines(array $lines): bool
    {
        foreach ($lines as $line) {
            if ((int) ($line->metadata->motonos_hub_booking_id ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /** Does an issued number fit the approved pattern? Tokens stand for digits; everything else is literal. */
    private function fitsPattern(string $pattern, string $number): bool
    {
        $body = '';
        $cursor = 0;
        $tokens = [];
        preg_match_all('/\{([A-Z]+)(?::(\d+))?\}/', $pattern, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        // Walked the same way DocumentNumberService renders a pattern, so a number Motonos allocated can never fail
        // the check that is supposed to catch a number it did not. Each token becomes a digit class and every other
        // character is matched literally. The sequence is zero-padded, so any run of digits is accepted rather than
        // demanding exactly the padded width - a counter that outgrew its padding is not a numbering disagreement.
        foreach ($tokens as $token) {
            $body .= preg_quote(substr($pattern, $cursor, $token[0][1] - $cursor), '#');
            $body .= match (strtoupper($token[1][0])) {
                'Y' => '\d{4}',
                'YY', 'M', 'D' => '\d{2}',
                'SEQ' => '\d+',
                default => preg_quote($token[0][0], '#'),
            };
            $cursor = $token[0][1] + strlen($token[0][0]);
        }

        return (bool) preg_match('#^' . $body . preg_quote(substr($pattern, $cursor), '#') . '$#', $number);
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private function findingCount(): int
    {
        return Schema::hasTable('commercial_reconciliation_findings')
            ? DB::table('commercial_reconciliation_findings')->count()
            : 0;
    }
}
