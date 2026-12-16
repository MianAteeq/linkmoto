<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\DebitNote;
use App\Services\Commercial\DebitNoteService;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\FinancialLedgerService;
use App\Services\Commercial\Phase7Gates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Debit notes: a charge that was missed, raised as its own document instead of being quietly re-billed.
 *
 * The decision this page exists to make visible is where the charge will be collected. `next_invoice` is the
 * approved route and is what an issued note means; `standalone` can be drafted, because the collection policy is an
 * outstanding commercial decision, but the service refuses to issue one. Nothing here pretends that choice has been
 * made: the option list comes from the service, and so does the refusal.
 */
class FinanceDebitNoteController extends FinanceController
{
    public function index(Request $request, Phase7Gates $gates)
    {
        $this->authorizeFinance('Debit Notes');

        $notes = $this->ready('commercial_debit_notes')
            ? $this->query($request)->paginate(25, ['*'], 'notes')->withQueryString()
            : null;
        $rows = $notes === null ? [] : $this->rows($notes->getCollection()->all());
        $names = $this->businessNames(array_column($rows, 'business_id'));
        foreach ($rows as $index => $row) {
            $rows[$index]['business'] = $names[$row['business_id']] ?? ('Business #' . $row['business_id']);
        }

        return view('admin::admin.finance.debit-notes', [
            'title' => 'Debit notes',
            'notes' => $notes,
            'rows' => $rows,
            'filters' => $this->filters($request),
            'reasons' => DebitNoteService::REASONS,
            'collections' => DebitNoteService::COLLECTIONS,
            'statuses' => FinancialAdjustmentService::stages(),
            'charge_types' => array_keys(FinancialLedgerService::REVENUE_ACCOUNTS),
            // The drafting form needs to name the currency it is asking for, and a Blade file must not go looking
            // for it in the settings service itself.
            'currency' => $this->currency(),
            'documents' => $gates->open('documents'),
            'missing' => $gates->outstanding('documents'),
        ]);
    }

    public function show(int $note, FinancialAdjustmentService $adjustments, DebitNoteService $notes, Phase7Gates $gates)
    {
        $this->authorizeFinance('Debit Notes');
        abort_unless($this->ready('commercial_debit_notes'), 404);

        $model = DebitNote::query()->findOrFail($note);
        $currency = strtoupper((string) $model->currency);

        return view('admin::admin.finance.debit-note', [
            'title' => $model->number ?: ('Draft debit note #' . $model->id),
            'note' => $model,
            'actions' => $this->lifecycleActions('debit_note', (int) $model->id, (string) $model->status, 'debit-notes',
                $this->actor([FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]), $gates->open('documents'), $adjustments),
            // Why issuing is refused for a standalone note, in the service's own words rather than a paraphrase of it.
            'issue_refusal' => $notes->issueObstacle($model),
            'business_name' => $this->businessNames([$model->business_id])[(int) $model->business_id] ?? ('Business #' . $model->business_id),
            'amounts' => [
                'net' => $this->money((int) $model->net_minor, $currency),
                'tax' => $this->money((int) $model->tax_minor, $currency),
                'total' => $this->money((int) $model->total_minor, $currency),
                'currency' => $currency,
            ],
            'original' => $this->documentSummary($model->original_invoice_id),
            'collection' => $this->documentSummary($model->collection_invoice_id),
            'trail' => $this->trail($adjustments, 'debit_note', (int) $model->id),
            'tax' => $this->taxSnapshot((array) $model->tax_snapshot, $currency),
        ]);
    }

    /**
     * Draft a debit note. Either against an invoice line (a charge that belongs on an existing document) or against
     * a business (a charge with no invoice to sit on yet); the service decides whether the pairing is valid.
     */
    public function store(Request $request, DebitNoteService $notes, int $invoice = 0)
    {
        $this->authorizeFinance('Debit Notes');

        $data = $request->validate([
            'reason' => ['required', 'in:' . implode(',', DebitNoteService::REASONS)],
            'collection_method' => ['required', 'in:' . implode(',', DebitNoteService::COLLECTIONS)],
            'charge_type' => ['required', 'in:' . implode(',', array_keys(FinancialLedgerService::REVENUE_ACCOUNTS))],
            'amount' => ['required', 'string', 'max:20'],
            'description' => ['required', 'string', 'max:2000'],
            'business_id' => ['nullable', 'integer', 'min:1'],
            'invoice_item_id' => ['nullable', 'integer', 'min:1'],
            'queue' => ['nullable', 'in:0,1'],
        ]);

        $minor = $this->minor($data['amount']);
        if ($minor === null || $minor <= 0) {
            return back()->withInput()->with('error',
                'A debit note needs a positive amount in whole pence (up to two decimals), not "' . $data['amount'] . '".');
        }

        $document = $invoice > 0 ? BusinessInvoice::query()->findOrFail($invoice) : null;
        $actor = $this->actor(['Debit Notes', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]);

        try {
            $note = $notes->raise($document, $minor, $actor, [
                'reason' => $data['reason'],
                'description' => $data['description'],
                'charge_type' => $data['charge_type'],
                'collection_method' => $data['collection_method'],
                'business_id' => isset($data['business_id']) ? (int) $data['business_id'] : null,
                'invoice_item_id' => isset($data['invoice_item_id']) ? (int) $data['invoice_item_id'] : null,
            ]);

            if (($data['queue'] ?? '0') === '1') {
                $notes->submit($note, $actor, $data['description']);
            }
        } catch (Throwable $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.debit-notes.show', $note->id)
            ->with('success', 'Debit note ' . ($note->number ?: '#' . $note->id) . ' drafted for '
                . $this->money($minor, $this->currency()) . '.');
    }

    public function submit(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Debit Notes');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'debit_note', $note, 'submit',
            $this->actor([FinancialAdjustmentService::REQUEST]), $data['reason'] ?? null);
    }

    public function approve(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Debit Notes');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'debit_note', $note, 'approve',
            $this->actor([FinancialAdjustmentService::APPROVE]), $data['reason']);
    }

    public function reject(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Debit Notes');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'debit_note', $note, 'reject',
            $this->actor([FinancialAdjustmentService::APPROVE]), $data['reason']);
    }

    public function cancel(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Debit Notes');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'debit_note', $note, 'cancel',
            $this->actor([FinancialAdjustmentService::REQUEST]), $data['reason']);
    }

    /** Turn an approved note into a claim: it posts nothing on its own, it waits to be picked up by an invoice. */
    public function issue(int $note, DebitNoteService $notes, Phase7Gates $gates)
    {
        $this->authorizeFinance('Debit Notes');
        abort_unless($gates->open('documents'), 503,
            'Phase 7 documents are not enabled, so a debit note may not be issued. Missing approval: '
            . implode(', ', $gates->outstanding('documents')) . '.');

        $model = DebitNote::query()->findOrFail($note);

        try {
            $result = $notes->issue($model, $this->actor([FinancialAdjustmentService::APPROVE, 'Debit Notes']));
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.debit-notes.show', $model->id)->with('success',
            'Debit note ' . ($result['note']->number ?: '#' . $model->id) . ' issued for collection via '
            . $result['collection_method'] . '.');
    }

    /** Withdraw a note that has already taken effect. The number stays spent; the trail says why. */
    public function void(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Debit Notes');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'debit_note', $note, 'void',
            $this->actor([FinancialAdjustmentService::APPROVE]), $data['reason']);
    }

    /**
     * What the next consolidated invoice will carry for one business. Shown on the list so the lane is visible
     * before an invoice is generated, from the same predicate the billing engine reads.
     */
    public function pending(int $business, DebitNoteService $notes)
    {
        $this->authorizeFinance('Debit Notes');
        $currency = $this->currency();

        return response()->json([
            'business_id' => $business,
            'outstanding_minor' => $notes->outstanding($business),
            'outstanding' => $this->money($notes->outstanding($business), $currency),
            'notes' => collect($notes->awaiting($business))->map(fn (DebitNote $note) => [
                'id' => (int) $note->id,
                'number' => (string) $note->number,
                'total_minor' => (int) $note->total_minor,
                'reason' => (string) $note->reason,
            ])->all(),
        ]);
    }

    private function query(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $reason = (string) $request->query('reason', '');

        return DebitNote::query()->latest('id')
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')))
            ->when($request->filled('business_id'), fn ($q) => $q->where('business_id', (int) $request->query('business_id')))
            ->when(in_array($reason, DebitNoteService::REASONS, true), fn ($q) => $q->where('reason', $reason))
            ->when($request->filled('collection') && in_array((string) $request->query('collection'), DebitNoteService::COLLECTIONS, true),
                fn ($q) => $q->where('collection_method', (string) $request->query('collection')));
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(array $notes): array
    {
        return array_map(fn (DebitNote $note) => [
            'id' => (int) $note->id,
            'number' => (string) ($note->number ?: 'DRAFT-' . $note->id),
            'business_id' => (int) $note->business_id,
            'business' => '',
            'reason' => (string) $note->reason,
            'charge_type' => (string) $note->charge_type,
            'collection_method' => (string) $note->collection_method,
            'status' => (string) $note->status,
            'total' => $this->money((int) $note->total_minor, strtoupper((string) $note->currency)),
            'issued' => $this->date($note->issued_at),
            'collected' => $this->date($note->collected_at),
            'needs_review' => (bool) $note->needs_review,
        ], $notes);
    }

    /** @return array<string, mixed>|null the two facts an operator needs about a linked invoice */
    private function documentSummary(?int $invoiceId): ?array
    {
        if ($invoiceId === null || ! $this->ready('commercial_subscription_invoices')) {
            return null;
        }

        $row = DB::table('commercial_subscription_invoices')->where('id', $invoiceId)
            ->first(['id', 'number', 'status', 'total_minor', 'currency']);

        return $row === null ? null : [
            'id' => (int) $row->id,
            'number' => (string) ($row->number ?: 'DRAFT-' . $row->id),
            'status' => (string) $row->status,
            'total' => $this->money((int) $row->total_minor, strtoupper((string) $row->currency)),
        ];
    }

    /** @return array<string, string> */
    private function filters(Request $request): array
    {
        return [
            'status' => (string) $request->query('status', ''),
            'reason' => (string) $request->query('reason', ''),
            'collection' => (string) $request->query('collection', ''),
            'business_id' => (string) $request->query('business_id', ''),
        ];
    }
}
