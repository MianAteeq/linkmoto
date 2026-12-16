<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class BusinessDiscounts
{
    /**
     * Recurring subscription charge types an entitlement may cover. Booking fees, payment
     * processing fees, usage-based and transaction charges are intentionally absent; each
     * programme's eligible_charge_types still decides which of these it actually applies to.
     */
    public const RECURRING_CHARGE_TYPES = ['base_subscription', 'additional_trade_unit', 'subscription_proration', 'recurring_add_on'];

    public function __construct(private DiscountCalculationService $calculator)
    {
    }

    public function quote(BusinessSubscription $subscription, int $minor, string $charge, int $vatBps, CarbonImmutable $at): array
    {
        if (!in_array($charge, self::RECURRING_CHARGE_TYPES, true)) {
            return $this->calculator->calculate($minor, $charge, $vatBps, []);
        }
        $rows = DB::table('business_discounts as d')->join('discount_programmes as p', 'p.id', '=', 'd.programme_id')
            ->join('discount_programme_versions as v', 'v.id', '=', 'd.programme_version_id')
            ->where('d.business_id', $subscription->business_id)
            ->whereIn('d.status', ['active', 'revoked', 'awarded_pending_post_beta'])
            ->where('d.effective_from', '<=', $at->utc())
            ->where(fn ($query) => $query->whereNull('d.effective_until')->orWhere('d.effective_until', '>', $at->utc()))
            ->orderBy('d.id')->get(['d.programme_id', 'd.rate_bps', 'd.plan_restriction_waived', 'p.code', 'v.policy', 'v.eligible_charge_types']);
        $candidates = [];
        foreach ($rows as $row) {
            $plans = json_decode($row->policy ?? '{}', true)['plan_ids'] ?? [];
            // Founding 50 applies during beta AND after beta: the discount base is always the
            // subscription's applicable recurring price for the current period (beta or standard),
            // which is the $minor the caller passes from the live invoice line.
            if (!in_array($charge, json_decode($row->eligible_charge_types, true) ?? [], true)
                || (!$row->plan_restriction_waived && $plans && !in_array((int) $subscription->plan_id, $plans, true))) {
                continue;
            }
            $candidates[] = ['programme_id' => (int) $row->programme_id, 'rate_bps' => (int) $row->rate_bps];
        }

        return $this->calculator->calculate($minor, $charge, $vatBps, $candidates);
    }
}
