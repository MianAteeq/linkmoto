<?php

namespace Modules\Admin\Http\Controllers\Admin\Finance;

use App\Models\Commercial\PaymentSettlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hub booking fees (hub_booking_fees) and Stripe Connect payment settlements (commercial_payment_settlements).
 *
 * Keeps Hub per-booking fees and Connect customer payment splits visible alongside subscription billing without
 * mixing customer invoice gross volume with Motonos fee revenue.
 */
class FinanceHubFeeController extends FinanceController
{
    public function index(Request $request)
    {
        $this->authorizeFinance('Payments');

        $currency = $this->currency();
        $hasFees = $this->ready('hub_booking_fees');
        $hasSettlements = $this->ready('commercial_payment_settlements');

        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'collection_status' => (string) $request->query('collection_status', ''),
            'collection_method' => (string) $request->query('collection_method', ''),
            'business_id' => (string) $request->query('business_id', ''),
            'from' => (string) $request->query('from', ''),
            'to' => (string) $request->query('to', ''),
        ];

        $fees = null;
        $feeRows = [];
        $summary = [
            'collected_total' => $this->money(0, $currency),
            'collected_net' => $this->money(0, $currency),
            'collected_vat' => $this->money(0, $currency),
            'collected_count' => 0,
            'uncollected_total' => $this->money(0, $currency),
            'uncollected_count' => 0,
            'connect_gross' => $this->money(0, $currency),
            'connect_motonos_fee' => $this->money(0, $currency),
            'connect_stripe_fee' => $this->money(0, $currency),
            'connect_vendor_net' => $this->money(0, $currency),
            'connect_count' => 0,
        ];

        $businessIds = [];

        if ($hasFees) {
            $collectedStats = DB::table('hub_booking_fees')
                ->where('collection_status', 'collected')
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(net_minor), 0) as net, COALESCE(SUM(vat_minor), 0) as vat')
                ->first();

            $uncollectedStats = DB::table('hub_booking_fees')
                ->where('eligibility_status', 'eligible')
                ->where('collection_status', '!=', 'collected')
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(net_minor + vat_minor), 0) as total')
                ->first();

            $summary['collected_count'] = (int) ($collectedStats->cnt ?? 0);
            $summary['collected_net'] = $this->money((int) ($collectedStats->net ?? 0), $currency);
            $summary['collected_vat'] = $this->money((int) ($collectedStats->vat ?? 0), $currency);
            $summary['collected_total'] = $this->money(
                (int) ($collectedStats->net ?? 0) + (int) ($collectedStats->vat ?? 0),
                $currency
            );
            $summary['uncollected_count'] = (int) ($uncollectedStats->cnt ?? 0);
            $summary['uncollected_total'] = $this->money((int) ($uncollectedStats->total ?? 0), $currency);

            $fees = $this->feeQuery($request)->paginate(20, ['*'], 'fees')->withQueryString();
            foreach ($fees->items() as $fee) {
                $businessIds[] = (int) $fee->business_id;
            }
        }

        $settlements = null;
        $settlementRows = [];

        if ($hasSettlements) {
            $settlementStats = PaymentSettlement::query()
                ->selectRaw(
                    'COUNT(*) as cnt,
                     COALESCE(SUM(gross_minor), 0) as gross,
                     COALESCE(SUM(platform_fee_minor), 0) as platform_fee,
                     COALESCE(SUM(booking_fee_minor), 0) as booking_fee,
                     COALESCE(SUM(stripe_processing_fee_minor), 0) as stripe_fee,
                     COALESCE(SUM(settlement_minor), 0) as vendor_net'
                )
                ->first();

            $summary['connect_count'] = (int) ($settlementStats->cnt ?? 0);
            $summary['connect_gross'] = $this->money((int) ($settlementStats->gross ?? 0), $currency);
            $summary['connect_motonos_fee'] = $this->money(
                (int) ($settlementStats->platform_fee ?? 0) + (int) ($settlementStats->booking_fee ?? 0),
                $currency
            );
            $summary['connect_stripe_fee'] = $this->money((int) ($settlementStats->stripe_fee ?? 0), $currency);
            $summary['connect_vendor_net'] = $this->money((int) ($settlementStats->vendor_net ?? 0), $currency);

            $settlements = $this->settlementQuery($request)->paginate(20, ['*'], 'settlements')->withQueryString();
            foreach ($settlements->items() as $settlement) {
                if ($settlement->business_id !== null) {
                    $businessIds[] = (int) $settlement->business_id;
                }
            }
        }

        $names = $this->businessNames($businessIds);

        if ($fees !== null) {
            foreach ($fees->items() as $fee) {
                $netMinor = (int) $fee->net_minor;
                $vatMinor = (int) $fee->vat_minor;
                $feeRows[] = [
                    'id' => (int) $fee->id,
                    'booking_id' => (int) $fee->booking_id,
                    'business_id' => (int) $fee->business_id,
                    'business' => $names[(int) $fee->business_id] ?? ('Business #' . $fee->business_id),
                    'trade_unit_id' => (int) $fee->trade_unit_id,
                    'plan_code' => (string) $fee->origin_plan_code,
                    'eligibility_status' => (string) $fee->eligibility_status,
                    'collection_status' => (string) $fee->collection_status,
                    'collection_method' => $fee->collection_method ? (string) $fee->collection_method : '—',
                    'net' => $this->money($netMinor, $currency),
                    'vat' => $this->money($vatMinor, $currency),
                    'total' => $this->money($netMinor + $vatMinor, $currency),
                    'reference' => (string) ($fee->collection_reference ?: ($fee->reservation_reference ?: '—')),
                    'checked_in_at' => $this->dateTime($fee->checked_in_at),
                    'updated_at' => $this->dateTime($fee->updated_at),
                ];
            }
        }

        if ($settlements !== null) {
            foreach ($settlements->items() as $settlement) {
                $rowCurrency = strtoupper((string) ($settlement->currency ?: $currency));
                $settlementRows[] = [
                    'id' => (int) $settlement->id,
                    'booking_id' => $settlement->booking_id ? (int) $settlement->booking_id : null,
                    'business_id' => $settlement->business_id ? (int) $settlement->business_id : null,
                    'business' => $settlement->business_id
                        ? ($names[(int) $settlement->business_id] ?? ('Business #' . $settlement->business_id))
                        : '—',
                    'payment_intent' => (string) $settlement->stripe_payment_intent_id,
                    'charge_id' => (string) ($settlement->stripe_charge_id ?: '—'),
                    'gross' => $this->money((int) $settlement->gross_minor, $rowCurrency),
                    'motonos_fee' => $this->money((int) $settlement->platform_fee_minor + (int) $settlement->booking_fee_minor, $rowCurrency),
                    'stripe_fee' => $this->money((int) $settlement->stripe_processing_fee_minor, $rowCurrency),
                    'vendor_net' => $this->money((int) $settlement->settlement_minor, $rowCurrency),
                    'collection_status' => (string) $settlement->collection_status,
                    'refund_status' => (string) $settlement->refund_status,
                    'settled_at' => $this->dateTime($settlement->settled_at ?: $settlement->created_at),
                ];
            }
        }

        return view('admin::admin.finance.hub-fees', [
            'title' => 'Hub fees & settlements',
            'filters' => $filters,
            'businesses' => $this->businessOptions(),
            'summary' => $summary,
            'fees' => $fees,
            'feeRows' => $feeRows,
            'settlements' => $settlements,
            'settlementRows' => $settlementRows,
            'hasFees' => $hasFees,
            'hasSettlements' => $hasSettlements,
        ]);
    }

    public function export(Request $request)
    {
        $this->authorizeFinance('Payments');

        $rows = $this->ready('hub_booking_fees')
            ? $this->feeQuery($request)->limit(10000)->get()->all()
            : [];
        $names = $this->businessNames(array_map(fn ($r) => (int) $r->business_id, $rows));
        $currency = $this->currency();

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, [
            'Fee ID', 'Booking ID', 'Business', 'Trade Unit ID', 'Plan',
            'Eligibility', 'Collection Status', 'Collection Method',
            'Net', 'VAT', 'Total', 'Reference', 'Updated At',
        ]);

        foreach ($rows as $fee) {
            $netMinor = (int) $fee->net_minor;
            $vatMinor = (int) $fee->vat_minor;
            fputcsv($handle, [
                $fee->id,
                $fee->booking_id,
                $names[(int) $fee->business_id] ?? ('Business #' . $fee->business_id),
                $fee->trade_unit_id,
                $fee->origin_plan_code,
                $fee->eligibility_status,
                $fee->collection_status,
                $fee->collection_method ?: '',
                $this->money($netMinor, $currency),
                $this->money($vatMinor, $currency),
                $this->money($netMinor + $vatMinor, $currency),
                $fee->collection_reference ?: ($fee->reservation_reference ?: ''),
                $fee->updated_at ?: '',
            ]);
        }

        rewind($handle);
        $body = stream_get_contents($handle);
        fclose($handle);

        return response($body, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="motonos-hub-fees-' . date('Ymd-His') . '.csv"',
        ]);
    }

    private function feeQuery(Request $request)
    {
        $search = trim((string) $request->query('q', ''));

        return DB::table('hub_booking_fees')
            ->orderByDesc('id')
            ->when($request->filled('collection_status'), fn ($q) => $q->where('collection_status', (string) $request->query('collection_status')))
            ->when($request->filled('collection_method'), fn ($q) => $q->where('collection_method', (string) $request->query('collection_method')))
            ->when($request->filled('business_id'), fn ($q) => $q->where('business_id', (int) $request->query('business_id')))
            ->when($search !== '', fn ($q) => $q->where(function ($inner) use ($search) {
                $inner->where('collection_reference', 'like', '%' . $search . '%')
                    ->orWhere('reservation_reference', 'like', '%' . $search . '%');
                if (ctype_digit($search)) {
                    $inner->orWhere('booking_id', (int) $search)
                        ->orWhere('id', (int) $search);
                }
            }))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('updated_at', '>=', (string) $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('updated_at', '<=', (string) $request->query('to')));
    }

    private function settlementQuery(Request $request)
    {
        $search = trim((string) $request->query('q', ''));

        return PaymentSettlement::query()
            ->latest('id')
            ->when($request->filled('business_id'), fn ($q) => $q->where('business_id', (int) $request->query('business_id')))
            ->when($search !== '', fn ($q) => $q->where(function ($inner) use ($search) {
                $inner->where('stripe_payment_intent_id', 'like', '%' . $search . '%')
                    ->orWhere('stripe_charge_id', 'like', '%' . $search . '%')
                    ->orWhere('stripe_application_fee_id', 'like', '%' . $search . '%');
                if (ctype_digit($search)) {
                    $inner->orWhere('booking_id', (int) $search);
                }
            }))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', (string) $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', (string) $request->query('to')));
    }

    /** @return array<int, array{id: int, name: string}> */
    private function businessOptions(): array
    {
        if (! Schema::hasTable('vendor_profiles')) {
            return [];
        }

        $ids = collect();
        if ($this->ready('hub_booking_fees')) {
            $ids = $ids->merge(DB::table('hub_booking_fees')->whereNotNull('business_id')->distinct()->pluck('business_id'));
        }
        if ($this->ready('commercial_payment_settlements')) {
            $ids = $ids->merge(DB::table('commercial_payment_settlements')->whereNotNull('business_id')->distinct()->pluck('business_id'));
        }

        $ids = $ids->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('vendor_profiles')
            ->whereIn('vender_id', $ids)
            ->orderBy('company_name')
            ->limit(400)
            ->get(['vender_id as id', 'company_name as name'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])
            ->all();
    }
}
