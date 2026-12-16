<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\CreditNote;
use App\Models\Commercial\InvoiceItem;
use App\Services\Commercial\CreditNoteService;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\Phase7Gates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Credit notes: the only way to take money back off an invoice that has already been presented.
 *
 * This controller raises, routes for approval and issues. It never decides what a credit is worth - the service
 * re-derives it from the invoice lines and their stored discounts every time, and refuses a note that would credit
 * more than an item can still bear. Raising and approving are different permissions, so the person who drafts a
 * note can never be the one who lets it through, and the issuing step is a third act that moves the money.
 */
class FinanceCreditNoteController extends FinanceController
{
    public function index(Request $request, Phase7Gates $gates)
    {
        $this->authorizeFinance('Credit Notes');

        $notes = $this->ready('commercial_credit_notes')
            ? $this->query($request)->paginate(25, ['*'], 'notes')->withQueryString()
            : null;
        $rows = $notes === null ? [] : $this->rows($notes->getCollection()->all());
        $names = $this->businessNames(array_column($rows, 'business_id'));
        foreach ($rows as $index => $row) {
            $rows[$index]['business'] = $names[$row['business_id']] ?? ('Business #' . $row['business_id']);
        }

        return view('admin::admin.finance.credit-notes', [
            'title' => 'Credit notes',
            'notes' => $notes,
            'rows' => $rows,
            'filters' => $this->filters($request),
            'reasons' => CreditNoteService::REASONS,
            'settlements' => CreditNoteService::SETTLEMENTS,
            'statuses' => FinancialAdjustmentService::stages(),
            'documents' => $gates->open('documents'),
            'missing' => $gates->outstanding('documents'),
        ]);
    }

    public function show(int $note, CreditNoteService $notes, FinancialAdjustmentService $adjustments, Phase7Gates $gates)
    {
        $this->authorizeFinance('Credit Notes');
        abort_unless($this->ready('commercial_credit_notes'), 404);

        $model = CreditNote::query()->findOrFail($note);
        $currency = strtoupper((string) $model->currency);

        return view('admin::admin.finance.credit-note', [
            'title' => $model->number ?: ('Draft credit note #' . $model->id),
            'note' => $model,
            'actions' => $this->lifecycleActions('credit_note', (int) $model->id, (string) $model->status, 'credit-notes',
                $this->actor([FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]), $gates->open('documents'), $adjustments),
            'business_name' => $this->businessNames([$model->business_id])[(int) $model->business_id] ?? ('Business #' . $model->business_id),
            'invoice' => $this->invoiceSummary($model->invoice_id === null ? null : (int) $model->invoice_id, $currency),
            'amounts' => [
                'net' => $this->money((int) $model->net_minor, $currency),
                'tax' => $this->money((int) $model->tax_minor, $currency),
                'total' => $this->money((int) $model->total_minor, $currency),
                'currency' => $currency,
            ],
            // Re-read from the source rows so an operator can see what the note may still be credited against,
            // using the same ceiling the issue step will apply.
            'creditables' => $this->creditables($model, $notes),
            'lines' => $this->lines($model, $currency),
            'trail' => $this->trail($adjustments, 'credit_note', (int) $model->id),
            'settlement_targets' => $this->settlementTargets($model),
            // The same four facts RefundService::assertNoteAuthorises() checks, so the button only appears on a note
            // that can actually carry a refund, and the note explains the ones that cannot.
            'can_refund' => $gates->open('documents')
                && $this->actor(['Refunds'])->may('Refunds')
                && (string) $model->settlement_method === 'refund'
                && (string) $model->status === 'issued'
                && ! $model->payment_transaction_id,
            'refund_blocked' => $model->payment_transaction_id
                ? 'This note has already been settled by a refund, and one signature may not release the money twice.'
                : null,
            'tax' => $this->taxSnapshot((array) $model->tax_snapshot, $currency),
        ]);
    }

    /**
     * Draft a credit note against an issued invoice, straight from the invoice page. Optionally queued for approval
     * in the same request, because a draft nobody has asked anyone to look at is not a workflow.
     */
    public function store(Request $request, int $invoice, CreditNoteService $notes, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Credit Notes');

        $data = $request->validate([
            'reason' => ['required', 'in:' . implode(',', CreditNoteService::REASONS)],
            'settlement' => ['required', 'in:' . implode(',', CreditNoteService::SETTLEMENTS)],
            'memo' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.invoice_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.amount' => ['required', 'string', 'max:20'],
            'queue' => ['nullable', 'in:0,1'],
        ]);

        $document = BusinessInvoice::query()->findOrFail($invoice);
        $lines = [];
        foreach ($data['lines'] as $line) {
            $minor = $this->minor((string) $line['amount']);
            if ($minor === null || $minor <= 0) {
                return back()->withInput()->with('error',
                    'Every credit line needs an amount in whole pence (up to two decimals), not "' . $line['amount'] . '".');
            }
            $lines[] = ['invoice_item_id' => (int) $line['invoice_item_id'], 'amount_minor' => $minor];
        }

        $actor = $this->actor(['Credit Notes', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]);

        try {
            $note = $notes->raise($document, $lines, $data['settlement'], $actor, [
                'reason' => $data['reason'],
                'note' => $data['memo'] ?? null,
            ]);

            if (($data['queue'] ?? '0') === '1') {
                $notes->submit($note, $actor, $data['memo'] ?? 'Raised from the invoice page.');
            }
        } catch (Throwable $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.credit-notes.show', $note->id)
            ->with('success', 'Credit note ' . ($note->number ?: '#' . $note->id) . ' drafted against invoice '
                . ($document->number ?: '#' . $document->id) . '.');
    }

    /** Send a drafted note for approval. */
    public function submit(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Credit Notes');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'credit_note', $note, 'submit',
            $this->actor([FinancialAdjustmentService::REQUEST]), $data['reason'] ?? null);
    }

    /** Approve a pending note. A different permission, and a different person, than the one that raised it. */
    public function approve(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Credit Notes');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'credit_note', $note, 'approve',
            $this->actor([FinancialAdjustmentService::APPROVE]), $data['reason']);
    }

    public function reject(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Credit Notes');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'credit_note', $note, 'reject',
            $this->actor([FinancialAdjustmentService::APPROVE]), $data['reason']);
    }

    public function cancel(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Credit Notes');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'credit_note', $note, 'cancel',
            $this->actor([FinancialAdjustmentService::REQUEST]), $data['reason']);
    }

    /**
     * Take effect: mirror to Stripe when a key is configured, consume the number, post the reversal and settle it
     * exactly one way. `issue()` re-validates the note against the invoice first, so a note that went stale in the
     * queue is refused here rather than issued at the old figures.
     */
    public function issue(int $note, CreditNoteService $notes, FinancialAdjustmentService $adjustments, Phase7Gates $gates)
    {
        $this->authorizeFinance('Credit Notes');
        abort_unless($gates->open('documents'), 503,
            'Phase 7 documents are not enabled, so a credit note may not be issued. Missing approval: '
            . implode(', ', $gates->outstanding('documents')) . '.');

        $model = CreditNote::query()->findOrFail($note);
        $actor = $this->actor([FinancialAdjustmentService::APPROVE, 'Credit Notes']);

        try {
            $result = $notes->issue($model, $this->stripe(), $actor);
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.credit-notes.show', $model->id)->with('success',
            'Credit note ' . ($result['note']->number ?: '#' . $model->id) . ' issued as ' . $result['settlement']
            . ' (' . $result['ledger'] . ' ledger entries' . ($result['stripe_credit_note_id'] ? ', mirrored to Stripe' : ', Motonos only') . ').');
    }

    public function void(Request $request, int $note, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Credit Notes');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'credit_note', $note, 'void',
            $this->actor([FinancialAdjustmentService::APPROVE]), $data['reason']);
    }

    private function query(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $reason = (string) $request->query('reason', '');

        return CreditNote::query()->with('invoice')->latest('id')
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')))
            ->when($request->filled('business_id'), fn ($q) => $q->where('business_id', (int) $request->query('business_id')))
            ->when($request->filled('invoice_id'), fn ($q) => $q->where('invoice_id', (int) $request->query('invoice_id')))
            ->when(in_array($reason, CreditNoteService::REASONS, true), fn ($q) => $q->where('reason', $reason))
            ->when($request->filled('settlement') && in_array((string) $request->query('settlement'), CreditNoteService::SETTLEMENTS, true),
                fn ($q) => $q->where('settlement_method', (string) $request->query('settlement')));
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(array $notes): array
    {
        return array_map(fn (CreditNote $note) => [
            'id' => (int) $note->id,
            'number' => (string) ($note->number ?: 'DRAFT-' . $note->id),
            'business_id' => (int) $note->business_id,
            'business' => '',
            'invoice' => (string) ($note->invoice?->number ?: ($note->invoice_id ? 'Invoice #' . $note->invoice_id : '—')),
            'reason' => (string) $note->reason,
            'settlement' => (string) ($note->settlement_method ?? '—'),
            'status' => (string) $note->status,
            'sync_status' => (string) ($note->sync_status ?? '—'),
            'total' => $this->money((int) $note->total_minor, strtoupper((string) $note->currency)),
            'issued' => $this->date($note->issued_at),
            'needs_review' => (bool) $note->needs_review,
        ], $notes);
    }

    /** @return array<int, array<string, mixed>> the note's own lines, as stored */
    private function lines(CreditNote $note, string $currency): array
    {
        if (! $this->ready('commercial_credit_note_lines')) {
            return [];
        }

        // The line carries amounts, not words: the description comes from the invoice item it credits, so a note
        // can never be shown describing something other than the line it was raised against.
        return DB::table('commercial_credit_note_lines as line')
            ->leftJoin('commercial_invoice_items as item', 'item.id', '=', 'line.invoice_item_id')
            ->where('line.credit_note_id', $note->id)
            ->orderBy('line.id')
            ->get([
                'line.invoice_item_id', 'line.net_minor', 'line.tax_minor', 'line.total_minor',
                'line.tax_rate_bps', 'line.tax_classification', 'line.reason', 'line.quantity',
                'item.description', 'item.charge_type',
            ])
            ->map(fn (object $line) => [
                'invoice_item_id' => (int) $line->invoice_item_id,
                'description' => (string) ($line->description ?: str_replace('_', ' ', (string) $line->charge_type)
                    ?: 'Invoice item #' . $line->invoice_item_id),
                'quantity' => rtrim(rtrim(number_format((float) $line->quantity, 4), '0'), '.'),
                'net' => $this->money((int) $line->net_minor, $currency),
                'tax' => $this->money((int) $line->tax_minor, $currency),
                'total' => $this->money((int) $line->total_minor, $currency),
                'rate' => $this->rate((int) $line->tax_rate_bps),
                'classification' => $this->label((string) $line->tax_classification),
                'reason' => (string) ($line->reason ?? ''),
            ])->all();
    }

    /**
     * How much each source line can still be credited, from the service that also enforces it at issue time.
     * Shown so an operator can see the ceiling before the request is refused.
     *
     * @return array<int, array<string, mixed>>
     */
    private function creditables(CreditNote $note, CreditNoteService $notes): array
    {
        if ($note->invoice_id === null || ! $this->ready('commercial_invoice_items')) {
            return [];
        }

        $currency = strtoupper((string) $note->currency);

        return InvoiceItem::query()->where('invoice_id', $note->invoice_id)->orderBy('id')->get()
            ->map(fn (InvoiceItem $item) => [
                'id' => (int) $item->id,
                'description' => (string) ($item->description ?: str_replace('_', ' ', (string) $item->charge_type)),
                'gross' => $this->money((int) $item->gross_amount, $currency),
                'creditable' => $this->money($notes->creditableFor($item, (int) $note->id), $currency),
            ])->all();
    }

    /**
     * Where the credit went, named on the note: the invoice it reduced, the credit it created, or the refund it
     * triggered. Read back from the rows rather than from the settlement label alone, so the page shows the
     * document rather than the intention.
     *
     * @return array<string, string>
     */
    private function settlementTargets(CreditNote $note): array
    {
        $targets = [];

        if ($note->collection_invoice_id) {
            $number = DB::table('commercial_subscription_invoices')->where('id', $note->collection_invoice_id)->value('number');
            $targets['reduce_invoice'] = 'Applied against invoice ' . ($number ?: '#' . $note->collection_invoice_id);
        }
        if ($note->business_credit_id && $this->ready('commercial_business_credits')) {
            $credit = DB::table('commercial_business_credits')->where('id', $note->business_credit_id)->first(['id', 'original_amount_minor', 'currency']);
            $targets['provide_credit'] = 'Account credit ' . ($credit
                ? $this->money((int) $credit->original_amount_minor, strtoupper((string) $credit->currency)) : '#' . $note->business_credit_id);
        }
        if ($note->payment_transaction_id && $this->ready('commercial_payment_transactions')) {
            $refund = DB::table('commercial_payment_transactions')->where('id', $note->payment_transaction_id)->first(['id', 'number', 'status', 'amount_minor', 'currency']);
            $targets['refund'] = 'Refund ' . ($refund
                ? ($refund->number ?: '#' . $refund->id) . ' (' . $refund->status . ', '
                    . $this->money((int) $refund->amount_minor, strtoupper((string) $refund->currency)) . ')'
                : '#' . $note->payment_transaction_id);
        }

        return $targets;
    }

    /** @return array<string, string> */
    private function filters(Request $request): array
    {
        return [
            'status' => (string) $request->query('status', ''),
            'reason' => (string) $request->query('reason', ''),
            'settlement' => (string) $request->query('settlement', ''),
            'business_id' => (string) $request->query('business_id', ''),
            'invoice_id' => (string) $request->query('invoice_id', ''),
        ];
    }
}
