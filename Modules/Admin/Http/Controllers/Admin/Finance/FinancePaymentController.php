<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\PaymentTransaction;
use App\Services\Commercial\RefundService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The money that actually moved.
 *
 * A payment row exists because a Stripe object exists, and a refund row exists because a refund was requested
 * through this platform. That distinction is the whole page: a payment is evidence of collection, a refund is a
 * claim until it is issued, and the two must never be added together into one "net" figure that hides which
 * direction each one went. Amounts are shown unsigned with their type in its own column for that reason.
 */
class FinancePaymentController extends FinanceController
{
    private const TYPES = ['payment', 'refund', 'reversal', 'write_off'];

    public function index(Request $request)
    {
        $this->authorizeFinance('Payments');

        if (! $this->ready('commercial_payment_transactions')) {
            return view('admin::admin.finance.payments', $this->base($request, [], 0));
        }

        $transactions = $this->query($request)->paginate(25, ['*'], 'payments')->withQueryString();
        $rows = $this->rows($transactions->getCollection()->all());
        $names = $this->businessNames(array_column($rows, 'business_id'));
        foreach ($rows as $index => $row) {
            $rows[$index]['business'] = $names[$row['business_id']] ?? ('Business #' . $row['business_id']);
        }

        return view('admin::admin.finance.payments', $this->base($request, $rows, $transactions->total()) + [
            'transactions' => $transactions,
        ]);
    }

    /**
     * One transaction and everything that proves it: the invoice it settled, the Stripe references, the ledger
     * movements it caused, and how much of it has not been given back yet.
     */
    public function show(int $transaction, RefundService $refunds)
    {
        $this->authorizeFinance('Payments');

        $payment = PaymentTransaction::query()->findOrFail($transaction);
        $currency = strtoupper((string) $payment->currency);
        $names = $this->businessNames([(int) $payment->business_id]);

        return view('admin::admin.finance.payment', [
            'title' => $payment->number ?: ('Transaction #' . $payment->id),
            'payment' => $payment,
            'businessName' => $names[(int) $payment->business_id] ?? null,
            'amount' => $this->money((int) $payment->amount_minor, $currency),
            'fee' => $payment->application_fee_minor === null ? null : $this->money((int) $payment->application_fee_minor, $currency),
            'refundable' => $this->money($refunds->refundable($payment), $currency),
            'invoice' => $this->invoiceSummary($payment->invoice_id === null ? null : (int) $payment->invoice_id, $currency),
            'ledger' => $this->ledgerTrail($payment),
            'history' => (array) $payment->metadata,
        ]);
    }

    /** The payments that moved in a period, per business, as a CSV an accountant can hand to a bookkeeper. */
    public function export(Request $request)
    {
        $this->authorizeFinance('Payments');

        $rows = $this->ready('commercial_payment_transactions')
            ? $this->rows($this->query($request)->limit(10000)->get()->all()) : [];
        $names = $this->businessNames(array_column($rows, 'business_id'));

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Number', 'Type', 'Status', 'Business', 'Invoice', 'Amount', 'Currency', 'Processed', 'Stripe reference']);
        foreach ($rows as $row) {
            fputcsv($handle, [
                $row['number'], $row['transaction_type'], $row['status'],
                $names[$row['business_id']] ?? ('Business #' . $row['business_id']),
                $row['invoice'], $row['amount'], $row['currency'], $row['processed'], $row['reference'],
            ]);
        }
        rewind($handle);
        $body = stream_get_contents($handle);
        fclose($handle);

        return response($body, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="motonos-payments-' . date('Ymd-His') . '.csv"',
        ]);
    }

    private function query(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $query = PaymentTransaction::query()->with('invoice')->latest('id');
        $type = (string) $request->query('type', '');
        $search = trim((string) $request->query('q', ''));

        return $query
            ->when(in_array($type, self::TYPES, true), fn ($q) => $q->where('transaction_type', $type))
            ->when($request->filled('status'), fn ($q) => $q->where('status', (string) $request->query('status')))
            ->when($request->filled('business_id'), fn ($q) => $q->where('business_id', (int) $request->query('business_id')))
            ->when($request->filled('invoice_id'), fn ($q) => $q->where('invoice_id', (int) $request->query('invoice_id')))
            ->when($search !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('number', 'like', '%' . $search . '%')
                ->orWhere('stripe_payment_intent_id', 'like', '%' . $search . '%')
                ->orWhere('stripe_charge_id', 'like', '%' . $search . '%')
                ->orWhere('stripe_refund_id', 'like', '%' . $search . '%')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('processed_at', '>=', (string) $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('processed_at', '<=', (string) $request->query('to')));
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(array $payments): array
    {
        return array_map(fn (PaymentTransaction $txn) => [
            'id' => (int) $txn->id,
            'number' => (string) ($txn->number ?: 'TXN-' . $txn->id),
            'transaction_type' => (string) $txn->transaction_type,
            'status' => (string) $txn->status,
            'business_id' => (int) $txn->business_id,
            'business' => '',
            'invoice_id' => $txn->invoice_id === null ? null : (int) $txn->invoice_id,
            'invoice' => (string) ($txn->invoice?->number ?: ($txn->invoice_id ? 'Invoice #' . $txn->invoice_id : '—')),
            'amount' => $this->money((int) $txn->amount_minor, strtoupper((string) $txn->currency)),
            'currency' => strtoupper((string) $txn->currency),
            'processed' => $this->dateTime($txn->processed_at),
            'reference' => (string) ($txn->stripe_refund_id ?: $txn->stripe_charge_id ?: $txn->stripe_payment_intent_id ?: '—'),
            'failure' => (string) ($txn->failure_reason ?: ''),
        ], $payments);
    }

    /** @return array<int, array<string, mixed>> the ledger movements posted for this transaction's document */
    private function ledgerTrail(PaymentTransaction $payment): array
    {
        if (! $this->ready('commercial_financial_ledger')) {
            return [];
        }

        $currency = strtoupper((string) $payment->currency);

        return DB::table('commercial_financial_ledger')
            ->where('document_type', $payment->transaction_type === 'refund' ? 'refund' : 'payment')
            ->where('document_id', $payment->id)
            ->orderBy('occurred_at')->orderBy('id')->limit(100)->get()
            ->map(fn (object $entry) => [
                'account' => (string) $entry->account,
                'signed' => $this->money(((int) $entry->amount_minor) * ((int) $entry->sign === -1 ? -1 : 1), $currency),
                'group' => (string) $entry->entry_group,
                'description' => (string) $entry->description,
                'posted' => $this->dateTime($entry->created_at),
            ])->all();
    }

    /** @return array<string, mixed> the shared view contract for the payments list */
    private function base(Request $request, array $rows, int $total): array
    {
        $businesses = Schema::hasTable('vendor_profiles') && $this->ready('commercial_payment_transactions')
            ? DB::table('vendor_profiles')
                ->whereIn('vender_id', DB::table('commercial_payment_transactions')->whereNotNull('business_id')->distinct()->pluck('business_id'))
                ->orderBy('company_name')->limit(400)->get(['vender_id as id', 'company_name as name'])
                ->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])->all()
            : [];

        return [
            'title' => 'Payments and refunds',
            'rows' => $rows,
            'total' => $total,
            'businesses' => $businesses,
            'filters' => [
                'q' => trim((string) $request->query('q', '')),
                'type' => (string) $request->query('type', ''),
                'status' => (string) $request->query('status', ''),
                'business_id' => (string) $request->query('business_id', ''),
                'from' => (string) $request->query('from', ''),
                'to' => (string) $request->query('to', ''),
            ],
            'transactionTypes' => self::TYPES,
        ];
    }
}
