<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\TaxRate;
use App\Services\Commercial\FinancialLedgerService;
use App\Services\Commercial\Phase7Gates;
use App\Services\Commercial\TaxCalculationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The VAT working paper: what the control account says is owed, per rate, for one period.
 *
 * It is deliberately called a working paper and not a return. Two things are missing before it could be one, and
 * both are outstanding decisions rather than code: which classification each charge type carries (no rate is
 * invented here), and the taxable-value boxes, which cannot be quoted from the ledger because the ledger's revenue
 * entries are posted without a rate - only the VAT entries are classified. Showing a fabricated net-of-tax column
 * would be worse than admitting the box is empty.
 *
 * Every figure comes from `FinancialLedgerService`, which is the authority on what moved. Nothing on this page is
 * calculated in the controller, and nothing on it writes.
 */
class FinanceVatReportController extends FinanceController
{
    public function index(Request $request, FinancialLedgerService $ledger, Phase7Gates $gates)
    {
        $this->authorizeFinance('VAT Configuration');

        $period = $this->period($request->query('period')) ?? [];
        $currency = $this->currency();

        $positions = $ledger->controlAccountPositions('vat_control', $period['from'] ?? null, $period['to'] ?? null);
        $total = $ledger->controlAccountTotal('vat_control', $period['from'] ?? null, $period['to'] ?? null);

        return view('admin::admin.finance.vat-reports', [
            'title' => 'VAT working paper',
            'periods' => $this->ledgerPeriods(),
            'period' => $period,
            // The raw query value, so the picker can re-select what was asked for without the page parsing a date.
            'periodValue' => (string) $request->query('period', ''),
            'periodLabel' => $period['label'] ?? 'All recorded history',
            'rows' => array_map(fn (array $position) => $position + [
                'rate' => $this->rate($position['rate_bps']),
                'classification' => $this->label($position['classification']),
                'charged' => $this->money($position['charged'], $currency),
                'reversed' => $this->money($position['reversed'], $currency),
                'net' => $this->money($position['net'], $currency),
            ], $positions),
            // array_merge, not `+`: the formatted strings have to replace the minor-unit figures they came from.
            'total' => array_merge($total, [
                'charged' => $this->money($total['charged'], $currency),
                'reversed' => $this->money($total['reversed'], $currency),
                'net' => $this->money($total['net'], $currency),
            ]),
            'allTime' => $this->money($ledger->controlAccountTotal('vat_control')['net'], $currency),
            'rates' => $this->rates(),
            'classifications' => TaxCalculationService::CLASSIFICATIONS,
            'registered' => $this->settings()->vatRegistered(),
            'supplier' => $this->settings()->supplierSnapshot(),
            'taxEnabled' => $gates->open('tax_enabled'),
            'missing' => $gates->outstanding('tax_enabled'),
        ]);
    }

    /**
     * The same figures as CSV, for whoever files the return. Values are raw minor-unit totals plus a formatted
     * column: a spreadsheet must be able to re-add the numbers without parsing currency symbols.
     */
    public function csv(Request $request, FinancialLedgerService $ledger)
    {
        $this->authorizeFinance('VAT Configuration');

        $period = $this->period($request->query('period')) ?? [];
        $rows = $ledger->controlAccountPositions('vat_control', $period['from'] ?? null, $period['to'] ?? null);
        $label = $period['label'] ?? 'all-history';

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['period', 'classification', 'rate_bps', 'output_minor', 'reversals_minor', 'net_minor', 'ledger_entries']);

        foreach ($rows as $row) {
            fputcsv($handle, [
                $label,
                $row['classification'],
                $row['rate_bps'],
                $row['charged'],
                -$row['reversed'],
                $row['net'],
                $row['entries'],
            ]);
        }

        rewind($handle);
        $body = (string) stream_get_contents($handle);
        fclose($handle);

        return response($body, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="vat-' . $label . '.csv"',
        ]);
    }

    /**
     * The rate cards an operator can compare the period against: active, scheduled and retired, each with how many
     * documents actually carried it. The usage count reads the stored line tax, never a recomputation.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rates(): array
    {
        if (! $this->ready('commercial_tax_rates')) {
            return [];
        }

        $usage = [];

        if ($this->ready('commercial_invoice_items')) {
            foreach (DB::table('commercial_invoice_items')
                ->selectRaw('tax_classification, tax_rate_bps, count(*) as line_count, COALESCE(SUM(tax_amount), 0) as vat')
                ->groupByRaw('tax_classification')
                ->groupByRaw('tax_rate_bps')
                ->get() as $row) {
                $usage[$row->tax_classification . ':' . (int) $row->tax_rate_bps] = [
                    'lines' => (int) $row->line_count,
                    'vat' => (int) $row->vat,
                ];
            }
        }

        $currency = $this->currency();

        return TaxRate::query()->orderByDesc('effective_from')->orderBy('id')->limit(200)->get()
            ->map(function (TaxRate $rate) use ($usage, $currency) {
                $key = $rate->classification . ':' . (int) $rate->rate_bps;

                return [
                    'id' => (int) $rate->id,
                    'name' => (string) $rate->name,
                    'jurisdiction' => (string) $rate->jurisdiction,
                    'classification' => $this->label((string) $rate->classification),
                    'rate' => $this->rate((int) $rate->rate_bps),
                    'rate_bps' => (int) $rate->rate_bps,
                    'inclusive' => (bool) $rate->inclusive,
                    'status' => (string) $rate->status,
                    'from' => $this->date($rate->effective_from),
                    'until' => $this->date($rate->effective_until),
                    'lines' => $usage[$key]['lines'] ?? 0,
                    'vat' => $this->money($usage[$key]['vat'] ?? 0, $currency),
                ];
            })
            ->all();
    }
}
