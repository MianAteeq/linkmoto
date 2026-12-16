<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\PlanPrice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Vender\Entities\TradingUnit;

class TradeUnitCapacityService
{
    public function __construct(private TradeUnitProration $proration, private BusinessDiscounts $discounts)
    {
    }

    public function summary(BusinessSubscription $subscription): array
    {
        $units = TradingUnit::query()->where('vender_id', $subscription->business_id);
        $active = (clone $units)->whereRaw("UPPER(status) = 'ACTIVE'")->count();
        $inactive = (clone $units)->whereRaw("UPPER(status) = 'INACTIVE'")->count();
        $period = DB::table('commercial_billing_periods')->where('business_subscription_id', $subscription->id)
            ->where('starts_at', '<=', now('UTC'))->where('ends_at', '>', now('UTC'))->whereNull('closed_at')->first();
        $currentPrice = $this->unitPriceAt($subscription, CarbonImmutable::now('UTC'));
        $renewalPrice = $subscription->current_period_end
            ? $this->unitPriceAt($subscription, CarbonImmutable::parse($subscription->current_period_end, 'UTC'))
            : null;
        $included = $subscription->included_trade_units ?? 1;
        $base = $subscription->base_price_snapshot;
        $projection = null;
        if ($base !== null && $subscription->current_period_end) {
            $gross = $this->proration->monthlyAmount((int) $base, $renewalPrice ? (int) $renewalPrice->amount_minor : null, $active, $included);
            if ($gross !== null) {
                // Renewal invoices carry the entitlement discount per charge type, so the projection
                // quotes the same rates the collection path applies at finalization.
                $at = CarbonImmutable::parse($subscription->current_period_end, 'UTC');
                $extra = $gross - (int) $base;
                $projection = $this->discounts->quote($subscription, (int) $base, 'base_subscription', 0, $at)['discounted_minor']
                    + ($extra > 0 ? $this->discounts->quote($subscription, $extra, 'additional_trade_unit', 0, $at)['discounted_minor'] : 0);
            }
        }

        return [
            'active' => $active, 'inactive' => $inactive, 'included' => $included,
            'period' => $period, 'peak' => $period ? (int) $period->peak_units : null,
            'available' => $period ? max(0, (int) $period->peak_units - $active) : null,
            'unit_price_minor' => $period ? $period->unit_price_minor : $currentPrice?->amount_minor,
            'projected_renewal_minor' => $projection,
        ];
    }

    public function setCommercialStatus(User $actor, int $unitId, bool $active): void
    {
        $businessId = (int) ($actor->vender_id ?: $actor->id);
        if ((int) $actor->vender_id !== 0) {
            abort_unless($actor->trading_units()->where('trading_id', $unitId)->exists(), 403);
        }

        DB::transaction(function () use ($actor, $businessId, $unitId, $active) {
            $subscription = BusinessSubscription::query()->where('business_id', $businessId)
                ->where('product_area', 'motonos')->whereIn('access_status', ['active', 'trialing'])
                ->where('starts_at', '<=', now('UTC'))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now('UTC')))
                ->lockForUpdate()->first();
            $period = $subscription ? DB::table('commercial_billing_periods')
                ->where('business_subscription_id', $subscription->id)->whereNull('closed_at')
                ->where('starts_at', '<=', now('UTC'))->where('ends_at', '>', now('UTC'))->lockForUpdate()->first() : null;
            $unit = TradingUnit::query()->where('vender_id', $businessId)->lockForUpdate()->findOrFail($unitId);
            $status = strtoupper((string) $unit->status);
            $target = $active ? 'ACTIVE' : 'INACTIVE';
            if ($status === $target) {
                return;
            }
            if (!$period) {
                // Existing subscriptions remain on their current lifecycle until opening capacity is reconciled.
                $unit->update(['status' => $target]);
                return;
            }
            abort_unless(in_array($status, ['ACTIVE', 'INACTIVE', 'APPROVED'], true), 409,
                'A pending or removed Trade Unit cannot be changed here.');
            $prior = TradingUnit::where('vender_id', $businessId)->whereRaw("UPPER(status) = 'ACTIVE'")->count();
            $after = $prior - ($status === 'ACTIVE' ? 1 : 0) + ($active ? 1 : 0);
            abort_if($active && $after > $period->peak_units, 409, $period->unit_price_minor === null
                ? 'Additional Trade Unit pricing must be configured before activating beyond billed capacity.'
                : 'Chargeable Trade Unit activation is awaiting an approved billing policy.');

            $unit->update(['status' => $target]);
            DB::table('commercial_capacity_events')->insert([
                'billing_period_id' => $period->id, 'operation_reference' => (string) Str::uuid(),
                'trade_unit_ids' => json_encode([$unit->id]), 'event_type' => $active ? 'reactivation' : 'deactivation',
                'effective_at' => now('UTC'), 'prior_active' => $prior, 'new_active' => $after,
                'prior_peak' => $period->peak_units, 'new_peak' => $period->peak_units, 'chargeable_units' => 0,
                'unit_price_minor' => $period->unit_price_minor, 'actor_id' => $actor->id,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }, 3);
        if ($active) {
            app(Founding50AllocationService::class)->afterVerification($businessId);
        }
    }

    public function renewalCharge(BusinessSubscription $subscription, CarbonImmutable $issuedAt): array
    {
        $active = TradingUnit::query()->where('vender_id', $subscription->business_id)
            ->whereRaw("UPPER(status) = 'ACTIVE'")->count();
        $additional = max(0, $active - (int) ($subscription->included_trade_units ?? 1));

        return [
            'additional_trade_units' => $additional,
            'trade_unit_price_minor' => $additional > 0 ? $this->unitPriceAt($subscription, $issuedAt)?->amount_minor : null,
        ];
    }

    private function unitPriceAt(BusinessSubscription $subscription, CarbonImmutable $date): ?PlanPrice
    {
        $basePrice = $subscription->price_id ? PlanPrice::find($subscription->price_id) : null;
        if (!$basePrice || !$subscription->currency) {
            return null;
        }
        return PlanPrice::query()->where('plan_id', $subscription->plan_id)
            ->where('phase', $basePrice->phase)->where('price_type', 'additional_trade_unit')
            ->where('currency', $subscription->currency)->where('billing_interval', $basePrice->billing_interval)
            ->where('status', 'active')->where('effective_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $date))
            ->latest('effective_from')->first();
    }
}
