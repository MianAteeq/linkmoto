<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\BusinessInvoice;
use App\Services\Commercial\FinancialAdjustmentService;
use App\Services\Commercial\PaymentReconciliationService;
use App\Services\Commercial\Phase7Gates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The finance landing page: what is owed, what is waiting to be approved, and which gates are open.
 *
 * Every figure is read from stored rows and is derived the same way the detail pages derive it, so the overview
 * can never disagree with the page underneath it. The exception is deliberate and shown as such: the VAT total is
 * only meaningful when the tax gate is open, and the page says so rather than presenting a zero as a fact.
 */
class FinanceOverviewController extends FinanceController
{
    public function index(Phase7Gates $gates, PaymentReconciliationService $reconciliation)
    {
        $this->authorizeFinance('Finance Overview');

        $now = CarbonImmutable::now('UTC');
        $monthStart = $now->startOfMonth();
        $currency = $this->currency();

        $invoiceTotals = $this->invoiceTotals($now);

        $money = [
            'currency' => $currency,
            'outstanding' => $this->money($invoiceTotals['outstanding'], $currency),
            'overdue' => $this->money($invoiceTotals['overdue'], $currency),
            'overdue_count' => $invoiceTotals['overdue_count'],
            'draft' => $this->money($invoiceTotals['draft'], $currency),
            'collected' => $this->money($this->transactions('payment', $monthStart, $now), $currency),
            'refunded' => $this->money($this->transactions('refund', $monthStart, $now), $currency),
            'vat' => $this->money($this->ledgerSum('vat_control', $monthStart, $now), $currency),
            'tax_open' => $gates->open('tax_enabled'),
            'period' => $now->format('F Y'),
        ];

        // One row per Phase 7 gate. `missing` names the exact approval an operator still has to provide, which is
        // the whole point of showing gates on the landing page instead of letting someone discover them on a 503.
        $gateRows = [];
        foreach (Phase7Gates::all() as $gate) {
            $gateRows[] = [
                'gate' => $gate,
                'configured' => $gates->configured($gate),
                'open' => $gates->open($gate),
                'missing' => $gates->missing($gate),
            ];
        }

        $queue = $this->approvalQueue();
        $counts = $reconciliation->counts();
        $findings = $reconciliation->open(['limit' => 6]);

        $recent = BusinessInvoice::query()->with('subscription.plan')->latest('id')->limit(8)->get()
            ->map(fn (BusinessInvoice $document) => [
                'id' => (int) $document->id,
                'number' => $document->number ?: 'DRAFT-' . $document->id,
                'business' => $document->business_id,
                'status' => (string) $document->status,
                'payment_state' => (string) $document->payment_state,
                'total' => $this->money((int) $document->total_minor, (string) $document->currency),
                'due' => $this->money((int) $document->remaining_minor, (string) $document->currency),
                'issued' => $this->date($document->issued_at ?: $document->created_at),
            ])->all();

        $names = $this->businessNames(array_column($recent, 'business'));
        foreach ($recent as $index => $row) {
            $recent[$index]['business_name'] = $names[$row['business']] ?? ('Business #' . $row['business']);
        }

        return view('admin::admin.finance.overview', [
            'title' => 'Billing overview',
            'money' => $money,
            'gates' => $gateRows,
            'queue' => $queue,
            'findings' => $findings,
            'findingCounts' => $counts,
            'recent' => $recent,
            'currency' => $currency,
        ]);
    }

    /**
     * Receivable, overdue and draft totals straight off the invoice columns. The three lanes are summed separately
     * because a draft is not owed, an overdue document is owed twice-told, and collapsing them would hide the thing
     * an operator is actually looking for.
     *
     * @return array{outstanding: int, overdue: int, overdue_count: int, draft: int}
     */
    private function invoiceTotals(CarbonImmutable $now): array
    {
        if (! $this->ready('commercial_subscription_invoices')) {
            return ['outstanding' => 0, 'overdue' => 0, 'overdue_count' => 0, 'draft' => 0];
        }

        $sum = fn (array $where) => (int) BusinessInvoice::query()
            ->when(isset($where['status']), fn ($q) => $q->where('status', $where['status']))
            ->when(isset($where['overdue']), fn ($q) => $q->where(fn ($o) => $o->where('payment_state', 'overdue')
                ->orWhere(fn ($d) => $d->whereNotNull('due_date')->where('due_date', '<', $now->toDateTimeString()))))
            ->sum('remaining_minor');

        return [
            'outstanding' => $sum(['status' => 'open']),
            'overdue' => $sum(['status' => 'open', 'overdue' => true]),
            'overdue_count' => BusinessInvoice::query()->where('status', 'open')
                ->where(fn ($o) => $o->where('payment_state', 'overdue')
                    ->orWhere(fn ($d) => $d->whereNotNull('due_date')->where('due_date', '<', $now->toDateTimeString())))
                ->count(),
            'draft' => $sum(['status' => 'draft']),
        ];
    }

    /** Confirmed money that actually moved in a window, read from the transaction rows rather than Stripe. */
    private function transactions(string $type, CarbonImmutable $from, CarbonImmutable $to): int
    {
        if (! $this->ready('commercial_payment_transactions')) {
            return 0;
        }

        return (int) DB::table('commercial_payment_transactions')
            ->where('transaction_type', $type)
            ->where('status', 'succeeded')
            ->whereBetween('processed_at', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->sum('amount_minor');
    }

    /**
     * How many documents of each kind are sitting in each stage of the approval lifecycle. Driven by
     * FinancialAdjustmentService::documents() so a new document kind appears here without this page changing.
     *
     * @return array<int, array{type: string, table: string, stages: array<string, int>, pending: int}>
     */
    private function approvalQueue(): array
    {
        $rows = [];
        foreach (FinancialAdjustmentService::documents() as $type => $meta) {
            if (! $this->ready($meta['table'])) {
                $rows[] = ['type' => $type, 'table' => $meta['table'], 'stages' => [], 'pending' => 0];

                continue;
            }

            $stages = [];
            foreach (DB::table($meta['table'])->selectRaw('status, count(*) as total')->groupBy('status')->get() as $stage) {
                $stages[(string) $stage->status] = (int) $stage->total;
            }

            $rows[] = [
                'type' => $type,
                'table' => $meta['table'],
                'stages' => $stages,
                'pending' => (int) ($stages['pending_approval'] ?? 0),
            ];
        }

        return $rows;
    }
}
