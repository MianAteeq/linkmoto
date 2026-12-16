<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\BusinessInvoice;
use App\Models\Commercial\CreditNote;
use App\Models\Commercial\PaymentTransaction;
use App\Services\Commercial\CreditNoteService;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\RefundService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Refunds: money going back out, against a payment that actually arrived.
 *
 * A refund is only ever raised against a specific payment row, never against an invoice total, because the ceiling
 * on what can be returned is what that payment still has un-refunded - including what other draft refunds have
 * already promised. The ceiling is the service's, and this page only reads it back, so an operator sees the same
 * number the request will be checked against. Whether platform and booking fees are refundable at all is an
 * outstanding policy decision, so nothing here offers a button that would answer it.
 */
class FinanceRefundController extends FinanceController
{
    public function index(Request $request, Phase7Gates $gates)
    {
        $this->authorizeFinance('Refunds');

        $refunds = $this->ready('commercial_payment_transactions')
            ? $this->query($request)->paginate(25, ['*'], 'refunds')->withQueryString()
            : null;
        $rows = $refunds === null ? [] : $this->rows($refunds->getCollection()->all());
        $names = $this->businessNames(array_column($rows, 'business_id'));
        foreach ($rows as $index => $row) {
            $rows[$index]['business'] = $names[$row['business_id']] ?? ('Business #' . $row['business_id']);
        }

        return view('admin::admin.finance.refunds', [
            'title' => 'Refunds',
            'refunds' => $refunds,
            'rows' => $rows,
            'filters' => $this->filters($request),
            'reasons' => CreditNoteService::REASONS,
            'statuses' => FinancialAdjustmentService::stages(),
            'documents' => $gates->open('documents'),
            'missing' => $gates->outstanding('documents'),
        ]);
    }

    public function show(int $refund, RefundService $refunds, FinancialAdjustmentService $adjustments, Phase7Gates $gates)
    {
        $this->authorizeFinance('Refunds');
        abort_unless($this->ready('commercial_payment_transactions'), 404);

        $model = PaymentTransaction::query()->where('transaction_type', 'refund')->findOrFail($refund);
        $currency = strtoupper((string) $model->currency);

        return view('admin::admin.finance.refund', [
            'title' => $model->number ?: ('Draft refund #' . $model->id),
            'refund' => $model,
            'actions' => $this->lifecycleActions('refund', (int) $model->id, (string) $model->status, 'refunds',
                $this->actor([FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]), $gates->open('documents'), $adjustments),
            'business_name' => $this->businessNames([$model->business_id])[(int) $model->business_id] ?? ('Business #' . $model->business_id),
            'amount' => $this->money((int) $model->amount_minor, $currency),
            'currency' => $currency,
            'source' => $this->sourcePayment($model),
            'invoice' => $this->invoiceSummary($model->invoice_id, $currency),
            'note' => $model->credit_note_id ? $this->noteSummary($model->credit_note_id) : null,
            'remaining' => $this->money($refunds->refundable($model, $model), $currency),
            'trail' => $this->trail($adjustments, 'refund', (int) $model->id),
            'metadata' => (array) $model->metadata,
        ]);
    }

    /** Draft a refund against one collected payment. No Stripe call happens here; this is only an intention. */
    public function store(Request $request, int $invoice, RefundService $refunds, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Refunds');

        $data = $request->validate([
            'payment_id' => ['required', 'integer', 'min:1'],
            'amount' => ['required', 'string', 'max:20'],
            'reason' => ['required', 'in:' . implode(',', CreditNoteService::REASONS)],
            'description' => ['required', 'string', 'max:2000'],
            'queue' => ['nullable', 'in:0,1'],
        ]);

        $minor = $this->minor($data['amount']);
        if ($minor === null || $minor <= 0) {
            return back()->withInput()->with('error',
                'A refund needs a positive amount in whole pence (up to two decimals), not "' . $data['amount'] . '".');
        }

        $document = BusinessInvoice::query()->findOrFail($invoice);
        $payment = PaymentTransaction::query()->where('transaction_type', 'payment')->findOrFail($data['payment_id']);
        $actor = $this->actor(['Refunds', FinancialAdjustmentService::REQUEST, FinancialAdjustmentService::APPROVE]);

        try {
            $refund = $refunds->request($document, $payment, $minor, $actor, [
                'reason' => $data['reason'],
                'description' => $data['description'],
            ]);

            if (($data['queue'] ?? '0') === '1') {
                $adjustments->submit('refund', (int) $refund->id, $actor, $data['description']);
            }
        } catch (Throwable $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.refunds.show', $refund->id)
            ->with('success', 'Refund ' . ($refund->number ?: '#' . $refund->id) . ' drafted for '
                . $this->money($minor, strtoupper((string) $refund->currency)) . '.');
    }

    public function submit(Request $request, int $refund, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Refunds');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'refund', $refund, 'submit',
            $this->actor([FinancialAdjustmentService::REQUEST]), $data['reason'] ?? null);
    }

    public function approve(Request $request, int $refund, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Refunds');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'refund', $refund, 'approve',
            $this->actor([FinancialAdjustmentService::APPROVE]), $data['reason']);
    }

    public function reject(Request $request, int $refund, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Refunds');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'refund', $refund, 'reject',
            $this->actor([FinancialAdjustmentService::APPROVE]), $data['reason']);
    }

    public function cancel(Request $request, int $refund, FinancialAdjustmentService $adjustments)
    {
        $this->authorizeFinance('Refunds');
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return $this->lifecycle($adjustments, 'refund', $refund, 'cancel',
            $this->actor([FinancialAdjustmentService::REQUEST]), $data['reason']);
    }

    /**
     * Take the money back. The row is claimed as `processing` before the remote call and the ledger is written
     * after it, so a crash between the two leaves a visible retryable refund rather than a silent one - which is
     * why this action may be clicked twice and must not be.
     */
    public function issue(int $refund, RefundService $refunds, Phase7Gates $gates)
    {
        $this->authorizeFinance('Refunds');
        abort_unless($gates->open('documents'), 503,
            'Phase 7 documents are not enabled, so no refund may be issued. Missing approval: '
            . implode(', ', $gates->outstanding('documents')) . '.');

        $model = PaymentTransaction::query()->where('transaction_type', 'refund')->findOrFail($refund);
        $stripe = $this->stripe();

        if ($stripe === null && empty($model->metadata['credit_note_id'])) {
            return back()->with('error', 'No Stripe key is configured, so this refund cannot be taken back. The request stays on file.');
        }

        try {
            $result = $refunds->issue($model, $stripe);
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.refunds.show', $model->id)->with('success',
            'Refund ' . ($result['refund']->number ?: '#' . $model->id) . ' issued for '
            . $this->money((int) $result['amount_minor'], strtoupper((string) $result['refund']->currency))
            . ' (' . $result['ledger'] . ' ledger entries' . ($result['stripe_refund_id'] ? ', mirrored to Stripe' : '') . ').');
    }

    /**
     * Turn an issued credit note that settles as `refund` into the payment it owes. Kept separate from `issue`
     * because the credit note is the authorising document: the refund exists because that note said so, and the
     * page has to be able to show which note.
     */
    public function fromCreditNote(int $note, CreditNoteService $notes, RefundService $refunds, Phase7Gates $gates)
    {
        $this->authorizeFinance('Refunds');
        abort_unless($gates->open('documents'), 503,
            'Phase 7 documents are not enabled, so no refund may be raised. Missing approval: '
            . implode(', ', $gates->outstanding('documents')) . '.');

        $credit = CreditNote::query()->findOrFail($note);

        try {
            $refund = $refunds->forCreditNote($credit, $this->stripe());
        } catch (Throwable $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('admin.finance.refunds.show', $refund->id)
            ->with('success', 'Refund ' . ($refund->number ?: '#' . $refund->id) . ' raised against credit note '
                . ($credit->number ?: '#' . $credit->id) . '.');
    }

    private function query(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $search = trim((string) $request->query('q', ''));

        return PaymentTransaction::query()->refunds()->with('invoice')->latest('id')
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')))
            ->when($request->filled('business_id'), fn ($q) => $q->where('business_id', (int) $request->query('business_id')))
            ->when($request->filled('invoice_id'), fn ($q) => $q->where('invoice_id', (int) $request->query('invoice_id')))
            ->when($search !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('number', 'like', '%' . $search . '%')
                ->orWhere('stripe_refund_id', 'like', '%' . $search . '%')));
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(array $refunds): array
    {
        return array_map(fn (PaymentTransaction $refund) => [
            'id' => (int) $refund->id,
            'number' => (string) ($refund->number ?: 'REF-' . $refund->id),
            'business_id' => (int) $refund->business_id,
            'business' => '',
            'invoice' => (string) ($refund->invoice?->number ?: ($refund->invoice_id ? 'Invoice #' . $refund->invoice_id : '—')),
            'status' => (string) $refund->status,
            'amount' => $this->money((int) $refund->amount_minor, strtoupper((string) $refund->currency)),
            'reason' => (string) (($refund->metadata['reason'] ?? '')),
            'processed' => $this->date($refund->processed_at),
            'stripe_refund_id' => (string) ($refund->stripe_refund_id ?: '—'),
            'failure' => (string) ($refund->failure_reason ?: ''),
        ], $refunds);
    }

    /** The payment this refund draws on, with how much of it is left. */
    private function sourcePayment(PaymentTransaction $refund): ?array
    {
        if (! $this->ready('commercial_payment_transactions')) {
            return null;
        }

        // The refund carries the payment it was raised from in its own metadata (RefundService writes
        // `source_transaction_id`), and a refund raised from a credit note may not name one at all. Matching on the
        // invoice is the fallback, never a guess about which payment was meant.
        $paymentId = (int) ($refund->metadata['source_transaction_id'] ?? 0);
        if ($paymentId === 0) {
            return null;
        }

        $payment = PaymentTransaction::query()->find($paymentId);
        if ($payment === null) {
            return null;
        }
        $currency = strtoupper((string) $payment->currency);

        return [
            'id' => (int) $payment->id,
            'number' => (string) ($payment->number ?: 'TXN-' . $payment->id),
            'status' => (string) $payment->status,
            'amount' => $this->money((int) $payment->amount_minor, $currency),
            'processed' => $this->dateTime($payment->processed_at),
        ];
    }

    /** @return array<string, mixed>|null */
    private function noteSummary(int $noteId): ?array
    {
        if (! $this->ready('commercial_credit_notes')) {
            return null;
        }

        $row = DB::table('commercial_credit_notes')->where('id', $noteId)
            ->first(['id', 'number', 'status', 'total_minor', 'currency', 'settlement_method']);

        return $row === null ? null : [
            'id' => (int) $row->id,
            'number' => (string) ($row->number ?: 'DRAFT-' . $row->id),
            'status' => (string) $row->status,
            'total' => $this->money((int) $row->total_minor, strtoupper((string) $row->currency)),
            'settlement' => (string) ($row->settlement_method ?? '—'),
        ];
    }

    /** @return array<string, string> */
    private function filters(Request $request): array
    {
        return [
            'q' => trim((string) $request->query('q', '')),
            'status' => (string) $request->query('status', ''),
            'business_id' => (string) $request->query('business_id', ''),
            'invoice_id' => (string) $request->query('invoice_id', ''),
        ];
    }
}
