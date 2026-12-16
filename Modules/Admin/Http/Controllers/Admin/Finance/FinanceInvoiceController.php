<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\CreditNote;
use App\Models\Commercial\DebitNote;
use App\Models\Commercial\InvoiceItem;
use App\Models\Commercial\PaymentTransaction;
use App\Services\Commercial\AdjustmentActor;
use App\Services\Commercial\CreditNoteService;
use App\Services\Commercial\DebitNoteService;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\FinancialLedgerService;
use App\Services\Commercial\InvoiceFinalizationService;
use App\Services\Commercial\InvoicePdfService;
use App\Services\Commercial\PaymentReconciliationService;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\RefundService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The invoice list, the invoice detail page, and the actions that move a document forward.
 *
 * Two rules shape this file. The list and the CSV export read one query builder, so an exported spreadsheet can
 * never contain different rows from the screen the operator was looking at. And the detail page shows the document
 * in the order a VAT auditor works through it: what it is, who issued it to whom, what it charges, how the money
 * was computed, what has already been collected, and what the two systems disagree about. Amounts that have already
 * been collected are separated from amounts still payable, because an auditor needs to see the difference and a
 * customer needs to see only the second part.
 */
class FinanceInvoiceController extends FinanceController
{
    /**
     * The columns of the invoice register, in order. The page header and the CSV export both come from this list
     * so they cannot drift apart, and an operator who exports a filtered list gets the same fifteen figures.
     */
    public const COLUMNS = [
        'number' => 'Number',
        'business' => 'Business',
        'plan' => 'Plan',
        'period' => 'Period',
        'issued' => 'Issued',
        'due' => 'Due',
        'status' => 'Document status',
        'payment_state' => 'Payment lane',
        'net' => 'Net',
        'discount' => 'Discount',
        'vat' => 'VAT',
        'total' => 'Total',
        'collected' => 'Collected',
        'outstanding' => 'Outstanding',
        'sync' => 'Stripe sync',
    ];

    private const STATUSES = ['draft', 'open', 'paid', 'void', 'uncollectible'];

    private const PAYMENT_STATES = ['payment_pending', 'partially_paid', 'overdue', 'payment_failed'];

    private const SYNC_STATES = ['pending_sync', 'synced', 'sync_failed'];

    public function index(Request $request, Phase7Gates $gates)
    {
        $this->authorizeFinance('Commercial Invoices');

        $invoices = $this->paginate($this->query($request), 25);

        return view('admin::admin.finance.invoices', [
            'title' => 'Invoices',
            'invoices' => $invoices['paginator'],
            'rows' => $invoices['rows'],
            'columns' => self::COLUMNS,
            'filters' => $this->filterValues($request),
            'options' => $this->filterOptions(),
            'ledger' => $gates->open('invoice_ledger'),
            'ledgerMissing' => $gates->outstanding('invoice_ledger'),
        ]);
    }

    /**
     * The same list as a CSV, with the same filters applied. Bounded rather than unbounded: an export that loads
     * every invoice in the platform into memory is a way of taking the admin panel down.
     */
    public function export(Request $request)
    {
        $this->authorizeFinance('Commercial Invoices');

        $rows = $this->rows($this->query($request)->limit(10000)->get()->all());
        $names = $this->businessNames(array_column($rows, 'business_id'));

        $handle = fopen('php://temp', 'r+');
        // The header is the column list itself, so an export always says which figure it is even after the table on
        // screen has been reordered by someone else.
        fputcsv($handle, array_values(self::COLUMNS));
        foreach ($rows as $index => $row) {
            $rows[$index]['business'] = $names[$row['business_id']] ?? ('Business #' . $row['business_id']);
            fputcsv($handle, array_map(fn (string $key) => (string) ($row[$key] ?? ''), array_keys(self::COLUMNS)));
        }
        rewind($handle);
        $body = stream_get_contents($handle);
        fclose($handle);

        $filename = 'motonos-invoices-' . CarbonImmutable::now('UTC')->format('Ymd-His') . '.csv';

        return response($body, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function show(int $invoice, InvoicePdfService $pdf, Phase7Gates $gates, CreditNoteService $credits, RefundService $refunds)
    {
        $this->authorizeFinance('Commercial Invoices');

        $document = BusinessInvoice::query()->with('subscription.plan')->findOrFail($invoice);
        $currency = strtoupper((string) $document->currency);
        $actor = $this->actor();

        // The printed body of the document. Reused from the PDF service so the screen and the filed PDF cannot
        // show two versions of the same invoice.
        $printed = $pdf->data($document);

        return view('admin::admin.finance.invoice', [
            'title' => $document->number ?: ('Draft invoice #' . $document->id),
            'document' => $document,
            'printed' => $printed,
            'identity' => $this->identity($document, $currency),
            'period' => $this->periodBlock($document, $currency),
            'collected' => $this->collectedBlock($document, $currency),
            'payable' => $this->payableBlock($document, $currency),
            'stripe' => $this->stripeBlock($document, $currency),
            'links' => $this->linkedDocuments($document, $currency),
            'ledger' => $this->ledgerTrail($document),
            'findings' => $this->findings($document),
            'actions' => $this->actions($document, $actor, $gates),
            'drafting' => $this->drafting($document, $currency, $actor, $credits, $refunds),
            'syncNotes' => (array) $document->sync_notes,
        ]);
    }

    /** Present the PDF the platform filed, or render it on the fly when a draft has never been stored. */
    public function pdf(int $invoice, InvoicePdfService $pdf, Request $request)
    {
        $this->authorizeFinance('Commercial Invoices');

        $document = BusinessInvoice::query()->findOrFail($invoice);

        try {
            return $pdf->response($document, $request->query('download') === '1' ? 'attachment' : 'inline');
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'This invoice could not be rendered as a PDF. ' . $exception->getMessage());
        }
    }

    /**
     * Finalize a drafted document. No Stripe client is passed: finalization is the accounting act (consume the
     * number, post the receivable, mint the PDF) and the remote finalize belongs to the sync path, so a click here
     * can never charge a card.
     */
    public function finalize(int $invoice, InvoiceFinalizationService $finalization, Request $request)
    {
        $document = $this->loadForAction('Adjustment Approve', $invoice);

        $request->validate(['confirm' => ['accepted']]);

        try {
            $result = $finalization->finalize($document, null, false);
        } catch (Throwable $exception) {
            // A 503 from a closed gate and a refused finalize are both operator-facing answers, not crashes.
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.invoices.show', $document->id)->with('success',
            'Invoice ' . ($result['number'] ?: $document->id) . ' finalized'
            . ($result['zero_value'] ? ' as a zero-value cycle' : '') . '. ' . $result['ledger'] . ' ledger entries posted.');
    }

    /**
     * Re-run the Stripe comparison for this one document and file what it finds. Deliberately scoped: an operator
     * fixing one invoice should not sweep (and write findings for) the whole platform.
     */
    public function sync(int $invoice, PaymentReconciliationService $reconciliation)
    {
        $document = $this->loadForAction('Reconciliation', $invoice);
        $stripe = $this->stripe();

        if ($stripe === null) {
            return back()->with('error', 'Subscription billing is not configured with a Stripe key, so this document cannot be compared against Stripe.');
        }

        try {
            $summary = $reconciliation->run($stripe, ['invoice_id' => $document->id, 'limit' => 1]);
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', $summary['disagreements'] . ' disagreement(s) checked for this invoice, '
            . $summary['recorded'] . ' new finding(s), ' . $summary['unreachable'] . ' Stripe read(s) that could not be answered.');
    }

    // ---------------------------------------------------------------- the query

    /**
     * One builder for the page, the export and the counts, so a filter cannot mean two things.
     */
    private function query(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $query = BusinessInvoice::query()->with('subscription.plan')->latest('id');
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $from = (string) $request->query('issued_from', '');
        $to = (string) $request->query('issued_to', '');

        if (($search = trim((string) $request->query('q', ''))) !== '') {
            $like = '%' . $search . '%';
            $businessIds = Schema::hasTable('vendor_profiles')
                ? DB::table('vendor_profiles')->where('company_name', 'like', $like)->pluck('vender_id')->all()
                : [];

            $query->where(fn ($where) => $where
                ->where('number', 'like', $like)
                ->orWhere('stripe_invoice_id', 'like', $like)
                ->orWhere('id', (int) $search)
                ->when($businessIds !== [], fn ($inner) => $inner->orWhereIn('business_id', $businessIds)));
        }

        $query
            ->when($request->filled('business_id'), fn ($q) => $q->where('business_id', (int) $request->query('business_id')))
            ->when($request->filled('plan_id'), fn ($q) => $q->whereHas('subscription',
                fn ($inner) => $inner->where('plan_id', (int) $request->query('plan_id'))))
            ->when($request->filled('status') && in_array((string) $request->query('status'), self::STATUSES, true),
                fn ($q) => $q->where('status', (string) $request->query('status')))
            ->when($request->filled('sync_status') && in_array((string) $request->query('sync_status'), self::SYNC_STATES, true),
                fn ($q) => $q->where('sync_status', (string) $request->query('sync_status')))
            ->when($request->filled('payment_state') && in_array((string) $request->query('payment_state'), self::PAYMENT_STATES, true),
                fn ($q) => $q->where('payment_state', (string) $request->query('payment_state')))
            // A document with no issued_at is dated by its row, which is the only honest fallback: dropping drafts
            // from a date-bounded report would hide exactly the invoices that still need finalizing.
            ->when($from !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where(fn ($dated) => $dated->whereNotNull('issued_at')->whereDate('issued_at', '>=', $from))
                ->orWhere(fn ($draft) => $draft->whereNull('issued_at')->whereDate('created_at', '>=', $from))))
            ->when($to !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where(fn ($dated) => $dated->whereNotNull('issued_at')->whereDate('issued_at', '<=', $to))
                ->orWhere(fn ($draft) => $draft->whereNull('issued_at')->whereDate('created_at', '<=', $to))))
            // "Overdue" is a filter rather than a payment_state value the operator has to guess at: it is the lane
            // label or a passed due date, either of which is late enough to chase.
            ->when($request->filled('overdue') && $request->query('overdue') === '1', fn ($q) => $q
                ->where('status', 'open')
                ->where(fn ($inner) => $inner->where('payment_state', 'overdue')
                    ->orWhere(fn ($due) => $due->whereNotNull('due_date')->where('due_date', '<', $now))))
            ->when($request->filled('needs_review') && $request->query('needs_review') === '1', fn ($q) => $q->where('needs_review', true));

        return $query;
    }

    /** @return array{paginator: \Illuminate\Contracts\Pagination\LengthAwarePaginator, rows: array<int, array<string, mixed>>} */
    private function paginate(\Illuminate\Database\Eloquent\Builder $query, int $perPage): array
    {
        $invoices = $query->paginate($perPage, ['*'], 'invoices')->withQueryString();
        $rows = $this->rows($invoices->getCollection()->all());
        $names = $this->businessNames(array_column($rows, 'business_id'));

        foreach ($rows as $index => $row) {
            $rows[$index]['business'] = $names[$row['business_id']] ?? ('Business #' . $row['business_id']);
        }

        return ['paginator' => $invoices, 'rows' => $rows];
    }

    /**
     * Each row as the table and the export want it: one keyed entry per column, all amounts pre-formatted.
     *
     * @param array<int, BusinessInvoice> $documents
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $documents): array
    {
        $now = CarbonImmutable::now('UTC');

        return array_map(function (BusinessInvoice $document) use ($now): array {
            $currency = strtoupper((string) $document->currency);
            $issued = $document->issued_at ?? $document->created_at;
            $overdue = (string) $document->status === 'open' && ((string) $document->payment_state === 'overdue'
                || ($document->due_date !== null && $document->due_date->lt($now)));

            return [
                'id' => (int) $document->id,
                'business_id' => (int) $document->business_id,
                'number' => (string) ($document->number ?: 'DRAFT-' . $document->id),
                'number_source' => (string) $document->number_source,
                'business' => '',
                'plan' => (string) ($document->subscription?->plan?->name ?? '—'),
                'period' => $document->period_start && $document->period_end
                    ? $this->date($document->period_start) . ' → ' . $this->date($document->period_end) : '—',
                'issued' => $this->date($issued),
                'due' => $this->date($document->due_date),
                'status' => (string) $document->status,
                'payment_state' => $overdue ? 'overdue' : (string) $document->payment_state,
                'net' => $this->money((int) $document->net_minor, $currency),
                'discount' => $this->money(-(int) $document->discount_minor, $currency),
                'vat' => $this->money((int) $document->tax_minor, $currency),
                'total' => $this->money((int) $document->total_minor, $currency),
                'collected' => $this->money((int) $document->paid_minor, $currency),
                'outstanding' => $this->money((int) $document->remaining_minor, $currency),
                'sync' => (string) $document->sync_status,
                'needs_review' => (bool) $document->needs_review,
                'overdue' => $overdue,
                'finalized' => (bool) $document->isFinalized(),
            ];
        }, $documents);
    }

    /** @return array<string, string> the submitted filters, normalised so the form can be re-filled exactly */
    private function filterValues(Request $request): array
    {
        return [
            'q' => trim((string) $request->query('q', '')),
            'business_id' => (string) $request->query('business_id', ''),
            'plan_id' => (string) $request->query('plan_id', ''),
            'status' => (string) $request->query('status', ''),
            'payment_state' => (string) $request->query('payment_state', ''),
            'sync_status' => (string) $request->query('sync_status', ''),
            'issued_from' => (string) $request->query('issued_from', ''),
            'issued_to' => (string) $request->query('issued_to', ''),
            'overdue' => (string) $request->query('overdue', ''),
            'needs_review' => (string) $request->query('needs_review', ''),
        ];
    }

    /** @return array<string, array<int, array{id: int|string, name: string}>> */
    private function filterOptions(): array
    {
        $plans = $this->ready('commercial_subscription_plans')
            ? DB::table('commercial_subscription_plans')->orderBy('name')->get(['id', 'name'])
            : collect();

        $businesses = Schema::hasTable('vendor_profiles') && $this->ready('commercial_subscription_invoices')
            ? DB::table('vendor_profiles')
                ->whereIn('vender_id', DB::table('commercial_subscription_invoices')->whereNotNull('business_id')->distinct()->pluck('business_id'))
                ->orderBy('company_name')->limit(400)->get(['vender_id as id', 'company_name as name'])
            : collect();

        return [
            'statuses' => self::STATUSES,
            'payment_states' => self::PAYMENT_STATES,
            'sync_states' => self::SYNC_STATES,
            'plans' => $plans->map(fn ($plan) => ['id' => (int) $plan->id, 'name' => (string) $plan->name])->all(),
            'businesses' => $businesses->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])->all(),
        ];
    }

    // ---------------------------------------------------------------- detail blocks

    /** @return array<string, mixed> section 1: what this document is, on both lanes, plus who named it */
    private function identity(BusinessInvoice $document, string $currency): array
    {
        return [
            'number' => (string) ($document->number ?: '— not numbered yet'),
            'numbered_by' => $document->number_source === 'stripe' ? 'Stripe' : 'Motonos',
            'kind' => $this->label((string) $document->invoice_kind),
            'status' => (string) $document->status,
            'payment_state' => (string) $document->payment_state,
            'sync_status' => (string) $document->sync_status,
            'needs_review' => (bool) $document->needs_review,
            'currency' => $currency,
            'created' => $this->dateTime($document->created_at),
            'issued' => $this->date($document->issued_at),
            'finalized' => $this->dateTime($document->finalized_at),
            'due' => $this->date($document->due_date),
            'paid_at' => $this->dateTime($document->paid_at),
            'stripe_updated' => $this->dateTime($document->stripe_updated_at),
        ];
    }

    /** @return array<string, mixed> section 4: the period being billed and what it covers */
    private function periodBlock(BusinessInvoice $document, string $currency): array
    {
        $subscription = $document->subscription;

        return [
            'business_id' => (int) $document->business_id,
            'subscription_id' => $subscription?->id,
            'plan' => (string) ($subscription?->plan?->name ?? '—'),
            'period' => $document->period_start && $document->period_end
                ? $this->date($document->period_start) . ' → ' . $this->date($document->period_end) : '—',
            'days' => $document->period_start && $document->period_end
                ? $document->period_start->diffInDays($document->period_end) : null,
            'anchor' => $this->date($subscription?->billing_anchor_at ?? null),
            'total' => $this->money((int) $document->total_minor, $currency),
            'net' => $this->money((int) $document->net_minor, $currency),
        ];
    }

    /**
     * Section 7: money already received. Shown apart from what is payable so nobody reads a settled invoice as an
     * open one, and so a refund request can be checked against what was actually collected.
     *
     * @return array<string, mixed>
     */
    private function collectedBlock(BusinessInvoice $document, string $currency): array
    {
        $transactions = PaymentTransaction::query()
            ->where('invoice_id', $document->id)
            ->orderBy('id')->get();

        return [
            'paid' => $this->money((int) $document->paid_minor, $currency),
            'credit_applied' => $this->money((int) $document->credit_applied_minor, $currency),
            'transactions' => $transactions->map(fn (PaymentTransaction $txn) => [
                'id' => (int) $txn->id,
                'number' => (string) ($txn->number ?: 'TXN-' . $txn->id),
                'type' => (string) $txn->transaction_type,
                'status' => (string) $txn->status,
                'amount' => $this->money((int) $txn->amount_minor, strtoupper((string) $txn->currency)),
                'processed' => $this->dateTime($txn->processed_at),
                'reference' => (string) ($txn->stripe_refund_id ?: $txn->stripe_charge_id ?: $txn->stripe_payment_intent_id ?: '—'),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> section 8: what is payable now, and why */
    private function payableBlock(BusinessInvoice $document, string $currency): array
    {
        $outstanding = (int) $document->total_minor - (int) $document->credit_applied_minor - (int) $document->paid_minor;
        // The ledger's own receivable balance, when a ledger exists. Read rather than derived, so a disagreement
        // between the document and the postings is visible instead of being papered over by the nicer figure.
        $receivable = $this->ready('commercial_financial_ledger')
            ? $this->ledgerSum('receivable', null, null, ['invoice_id' => $document->id])
            : null;

        return [
            'remaining' => $this->money((int) $document->remaining_minor, $currency),
            // Both figures are shown when they differ. `remaining_minor` is what the collection lane carries and is
            // what the platform chases; this arithmetic is what the document says is still owed. A mismatch is
            // itself a finding, never something the page hides by picking one.
            'derived' => $this->money(max(0, $outstanding), $currency),
            'settled' => $outstanding <= 0,
            'aligned' => $receivable === null || $receivable === max(0, $outstanding),
            'receivable' => $receivable === null ? null : $this->money($receivable, $currency),
        ];
    }

    /**
     * Section 10: the figures Stripe is expected to show, next to the Motonos accounting columns. Stored rather
     * than re-read, so the page describes the last known agreement instead of changing under the operator.
     *
     * @return array<string, mixed>
     */
    private function stripeBlock(BusinessInvoice $document, string $currency): array
    {
        $view = (array) $document->stripe_view;
        $minor = fn ($key) => isset($view[$key]) ? $this->money((int) $view[$key], $currency) : '—';

        return [
            'stripe_invoice_id' => (string) ($document->stripe_invoice_id ?: '—'),
            'hosted_url' => (string) ($document->hosted_invoice_url ?: ''),
            'invoice_pdf' => (string) ($document->invoice_pdf ?: ''),
            'stripe_subtotal' => $minor('subtotal'),
            'stripe_tax' => $minor('tax'),
            'stripe_total' => $minor('total'),
            'stripe_amount_paid' => $minor('amount_paid'),
            'stripe_status' => (string) ($view['status'] ?? '—'),
            'local_total' => $this->money((int) $document->total_minor, $currency),
            'local_tax' => $this->money((int) $document->tax_minor, $currency),
        ];
    }

    /** @return array<string, mixed> section 11: the documents that changed this one after it was issued */
    private function linkedDocuments(BusinessInvoice $document, string $currency): array
    {
        $notes = CreditNote::query()->where('invoice_id', $document->id)->orderBy('id')->get()->map(
            fn (CreditNote $note) => [
                'id' => (int) $note->id,
                'number' => (string) ($note->number ?: 'DRAFT-' . $note->id),
                'status' => (string) $note->status,
                'settlement' => (string) ($note->settlement_method ?? '—'),
                'total' => $this->money((int) $note->total_minor, strtoupper((string) $note->currency)),
                'issued' => $this->date($note->issued_at),
            ])->all();

        $debits = DebitNote::query()
            ->where(fn ($q) => $q->where('original_invoice_id', $document->id)->orWhere('collection_invoice_id', $document->id))
            ->orderBy('id')->get()->map(fn (DebitNote $note) => [
                'id' => (int) $note->id,
                'number' => (string) ($note->number ?: 'DRAFT-' . $note->id),
                'status' => (string) $note->status,
                'reason' => (string) $note->reason,
                'total' => $this->money((int) $note->total_minor, strtoupper((string) $note->currency)),
                'issued' => $this->date($note->issued_at),
            ])->all();

        return ['credit_notes' => $notes, 'debit_notes' => $debits];
    }

    /**
     * Section 13: the ledger movements this document caused, in posting order. Append-only, so the trail shown
     * here is the trail that was written; nothing on the page can change it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function ledgerTrail(BusinessInvoice $document): array
    {
        if (! $this->ready('commercial_financial_ledger')) {
            return [];
        }

        $currency = strtoupper((string) $document->currency);

        return DB::table('commercial_financial_ledger')
            ->where('invoice_id', $document->id)
            ->orderBy('occurred_at')->orderBy('id')->limit(200)->get()
            ->map(fn (object $entry) => [
                'account' => (string) $entry->account,
                'charge_type' => $this->label((string) $entry->charge_type),
                'signed' => $this->money(((int) $entry->amount_minor) * ((int) $entry->sign === -1 ? -1 : 1), $currency),
                'group' => (string) $entry->entry_group,
                'document' => $this->label((string) $entry->document_type) . ' #' . (int) $entry->document_id,
                'description' => (string) $entry->description,
                'posted' => $this->dateTime($entry->created_at),
            ])->all();
    }

    /**
     * Section 12: the open comparison findings that name this document. Read straight from the findings table
     * rather than through the reconciliation service, because `open()` filters by business and severity and has no
     * per-document lane; a document page has to show exactly its own rows.
     *
     * @return array<int, object>
     */
    private function findings(BusinessInvoice $document): array
    {
        if (! $this->ready('commercial_reconciliation_findings')) {
            return [];
        }

        return DB::table('commercial_reconciliation_findings')
            ->where('document_type', 'invoice')
            ->where('document_id', $document->id)
            ->orderByRaw("case severity when 'critical' then 0 when 'warning' then 1 else 2 end")
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->all();
    }

    /**
     * Which actions the document state and the operator's permissions allow. The buttons on the page come from this
     * map, and the routes carry the same permissions, so a refused action is refused twice rather than once.
     *
     * @return array<string, bool>
     */
    private function actions(BusinessInvoice $document, AdjustmentActor $actor, Phase7Gates $gates): array
    {
        $finalized = $document->isFinalized();
        $syncBlocked = (string) $document->sync_status === 'sync_failed';

        return [
            'finalize' => $actor->may(FinancialAdjustmentService::APPROVE) && $gates->open('invoice_ledger')
                && !$finalized && !$syncBlocked && !$document->needs_review,
            'sync' => $actor->may('Reconciliation') && !empty($document->stripe_invoice_id),
            'pdf' => $finalized || $document->number !== null,
            'credit_note' => $actor->may('Credit Notes') && $gates->open('documents') && $finalized
                && (int) $document->total_minor > 0,
            'debit_note' => $actor->may('Debit Notes') && $gates->open('documents'),
            'refund' => $actor->may('Refunds') && $gates->open('documents') && (int) $document->paid_minor > 0,
        ];
    }

    /**
     * What a new adjustment raised from this invoice may say.
     *
     * The credit ceiling per line and the refundable balance per payment come from the same services that enforce
     * them at issue time, so the form can print the true limit instead of an optimistic guess - and an operator is
     * refused by the button being absent rather than by a validation message after typing.
     *
     * @return array<string, mixed>
     */
    private function drafting(BusinessInvoice $document, string $currency, AdjustmentActor $actor, CreditNoteService $credits, RefundService $refunds): array
    {
        $items = [];

        if ($actor->may('Credit Notes') && $this->ready('commercial_invoice_items')) {
            foreach (InvoiceItem::query()->where('invoice_id', $document->id)->orderBy('id')->get() as $item) {
                $creditable = $credits->creditableFor($item);

                $items[] = [
                    'id' => (int) $item->id,
                    'description' => (string) ($item->description ?: $this->label((string) $item->charge_type)),
                    'gross' => $this->money((int) $item->gross_amount, $currency),
                    'creditable' => $this->money($creditable, $currency),
                    'available' => $creditable > 0,
                ];
            }
        }

        $payments = [];

        if ($actor->may('Refunds') && $this->ready('commercial_payment_transactions')) {
            foreach (PaymentTransaction::query()->where('invoice_id', $document->id)
                ->where('transaction_type', 'payment')->orderBy('id')->get() as $payment) {
                $refundable = $refunds->refundable($payment);

                $payments[] = [
                    'id' => (int) $payment->id,
                    'number' => (string) ($payment->number ?: 'TXN-' . $payment->id),
                    'status' => (string) $payment->status,
                    'amount' => $this->money((int) $payment->amount_minor, strtoupper((string) $payment->currency)),
                    'refundable' => $this->money($refundable, $currency),
                    'available' => $refundable > 0,
                ];
            }
        }

        return [
            'items' => $items,
            'payments' => $payments,
            'reasons' => CreditNoteService::REASONS,
            'settlements' => CreditNoteService::SETTLEMENTS,
            'debit_reasons' => DebitNoteService::REASONS,
            'collections' => DebitNoteService::COLLECTIONS,
            'charge_types' => array_keys(FinancialLedgerService::REVENUE_ACCOUNTS),
        ];
    }

    /** Load a document for a write action and enforce the permission that action needs. */
    private function loadForAction(string $permission, int $invoice): BusinessInvoice
    {
        $this->authorizeFinance('Commercial Invoices');
        $actor = $this->actor([$permission, 'Commercial Invoices']);
        abort_unless($actor->may($permission), 403);

        return BusinessInvoice::query()->findOrFail($invoice);
    }
}
