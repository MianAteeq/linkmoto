<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\SubscriptionStatementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Statements, from the platform side.
 *
 * A statement is a derived view of the ledger and nothing else: opening balance, one row per movement, a running
 * balance, closing balance. So this controller never computes an amount. It picks a business and a window, hands
 * them to SubscriptionStatementService, and shows what came back including whether the rows still add up to the
 * ledger. If they do not, that is a defect and the page says so rather than printing the nicer number.
 */
class FinanceStatementController extends FinanceController
{
    public function index(Request $request, Phase7Gates $gates)
    {
        $this->authorizeFinance('Statements');

        $currency = $this->currency();
        $rows = [];

        if ($this->ready('commercial_financial_ledger')) {
            // One row per business that has any ledger history, with its balance derived from the entries rather
            // than from a status label. Ordered by who owes the most, which is the order a finance desk works in.
            $holders = DB::table('commercial_financial_ledger')
                ->selectRaw("business_id,
                    COALESCE(SUM(CASE WHEN account = 'receivable' THEN amount_minor * sign ELSE 0 END), 0) as owed,
                    COALESCE(SUM(CASE WHEN account = 'customer_credit' THEN amount_minor * sign ELSE 0 END), 0) as credit,
                    count(*) as entries")
                ->groupBy('business_id')
                ->orderByDesc('owed')
                ->limit(200)
                ->get();

            $names = $this->businessNames($holders->pluck('business_id')->all());
            $rows = $holders->map(fn (object $holder) => [
                'business_id' => (int) $holder->business_id,
                'business' => $names[(int) $holder->business_id] ?? ('Business #' . $holder->business_id),
                'owed' => $this->money((int) $holder->owed, $currency),
                'credit' => $this->money((int) $holder->credit, $currency),
                'entries' => (int) $holder->entries,
            ])->all();
        }

        return view('admin::admin.finance.statements', [
            'title' => 'Statements',
            'rows' => $rows,
            'filters' => $this->filters($request),
            'documents' => $gates->open('documents'),
            'missing' => $gates->outstanding('documents'),
            'currency' => $currency,
            'blocked' => $gates->open('documents') ? '' : 'No statement can be produced while the documents gate is closed.',
        ]);
    }

    /** The statement itself, on screen. Same data the PDF and the CSV render, from one call. */
    public function show(int $business, SubscriptionStatementService $statements, Phase7Gates $gates, Request $request)
    {
        $this->authorizeFinance('Statements');

        if (! $gates->open('documents')) {
            return view('admin::admin.finance.statements', [
                'title' => 'Statements',
                'rows' => [],
                'filters' => $this->filters($request),
                'documents' => false,
                'missing' => $gates->outstanding('documents'),
                'currency' => $this->currency(),
                'blocked' => 'The documents gate is closed, so no statement can be produced yet. Missing approval: '
                    . implode(', ', $gates->outstanding('documents')) . '.',
            ]);
        }

        try {
            $statement = $statements->data($business, $this->filters($request));
        } catch (Throwable $exception) {
            return back()->with('error', 'This statement could not be produced: ' . $exception->getMessage());
        }

        // The customer block names the party with 'name' (the same key the CSV writer and the statement view use);
        // reading a different key here would leave every statement titled "Business #714" even when the ledger knows
        // who the customer is.
        $customer = trim((string) ($statement['customer']['name'] ?? ''));

        return view('admin::admin.finance.statement', [
            'title' => 'Statement — ' . ($customer !== '' ? $customer : ('Business #' . $business)),
            'statement' => $statement,
            'filters' => $this->filters($request),
            'business' => $business,
        ]);
    }

    public function pdf(int $business, SubscriptionStatementService $statements, Phase7Gates $gates, Request $request)
    {
        $this->authorizeFinance('Statements');
        $this->assertOpen($gates);

        try {
            return $statements->pdf($business, $this->filters($request));
        } catch (Throwable $exception) {
            return back()->with('error', 'This statement could not be rendered: ' . $exception->getMessage());
        }
    }

    /**
     * The streamed CSV. Filtered exactly like the page, because an accountant reconciling a statement in a
     * spreadsheet has to be able to tie a row back to a row on screen.
     */
    public function csv(int $business, SubscriptionStatementService $statements, Phase7Gates $gates, Request $request)
    {
        $this->authorizeFinance('Statements');
        $this->assertOpen($gates);

        try {
            return $statements->csv($business, $this->filters($request));
        } catch (Throwable $exception) {
            return back()->with('error', 'This statement could not be exported: ' . $exception->getMessage());
        }
    }

    /** @return array<string, mixed> the statement filters, with empty strings removed so build() sees nulls */
    private function filters(Request $request): array
    {
        $filters = [];
        foreach (['from', 'to', 'invoice_id', 'currency'] as $key) {
            $value = trim((string) $request->query($key, ''));
            if ($value !== '') {
                $filters[$key] = $key === 'invoice_id' ? (int) $value : $value;
            }
        }

        // Kept as a string in the form contract so the checkbox can be re-filled, and read as a flag by build().
        $filters['open_items_only'] = $request->query('open_items_only') === '1';

        return $filters;
    }

    private function assertOpen(Phase7Gates $gates): void
    {
        if (! $gates->open('documents')) {
            abort(503, 'Phase 7 documents are not enabled, so no statement may be issued. Missing approval: '
                . implode(', ', $gates->outstanding('documents')) . '.');
        }
    }
}
