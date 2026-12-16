<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\SubscriptionPlan;

class EntitlementService
{
    public function currentSubscription(int $businessId): ?BusinessSubscription
    {
        $subscriptions = BusinessSubscription::query()
            ->where('business_id', $businessId)
            ->currentMotonosAccess()
            ->limit(2)->get();

        return $subscriptions->count() === 1 ? $subscriptions->first() : null;
    }

    public function getAvailableProducts(int $businessId): array
    {
        return $this->products($businessId)?->pluck('code')->all() ?? [];
    }

    public function getAvailableFeatures(int $businessId): array
    {
        return $this->products($businessId)?->flatMap(fn ($product) => $product->features->pluck('code'))
            ->unique()->values()->all() ?? [];
    }

    public function hasProduct(int $businessId, string $code): bool
    {
        return in_array($code, $this->getAvailableProducts($businessId), true);
    }

    public function canAcceptHubRequests(int $businessId): bool
    {
        $products = $this->getAvailableProducts($businessId);

        return in_array('hub_listing', $products, true) && in_array('hub_connect', $products, true);
    }

    /**
     * Every business whose current Motonos access includes the Hub products.
     *
     * Marketplace-wide twin of canAcceptHubRequests() so discovery filters and
     * per-profile entitlements cannot drift apart: it applies the same "exactly one
     * current subscription" rule and resolves product codes per plan once, because
     * plans repeat across businesses.
     *
     * @return int[]
     */
    public function businessIdsAcceptingHubRequests(): array
    {
        $current = BusinessSubscription::query()->with('plan')
            ->currentMotonosAccess()->get(['id', 'business_id', 'plan_id']);

        $codesByPlan = [];
        $businessIds = [];
        foreach ($current->groupBy('business_id') as $businessId => $subscriptions) {
            // Ambiguous access (more than one live subscription) grants nothing.
            if ($subscriptions->count() !== 1) {
                continue;
            }

            $planId = $subscriptions->first()->plan_id;
            if (! array_key_exists($planId, $codesByPlan)) {
                $codesByPlan[$planId] = $subscriptions->first()->plan?->products()
                    ->where('commercial_products.active', true)->pluck('code')->all() ?? [];
            }

            $codes = $codesByPlan[$planId];
            if (in_array('hub_listing', $codes, true) && in_array('hub_connect', $codes, true)) {
                $businessIds[] = (int) $businessId;
            }
        }

        return $businessIds;
    }

    public function hasFeature(int $businessId, string $code): bool
    {
        return in_array($code, $this->getAvailableFeatures($businessId), true);
    }

    private function products(int $businessId): ?\Illuminate\Database\Eloquent\Collection
    {
        $subscription = $this->currentSubscription($businessId);
        if (!$subscription) {
            return null;
        }

        $plan = SubscriptionPlan::find($subscription->plan_id);

        return $plan?->products()->where('commercial_products.active', true)
            ->with(['features' => fn ($query) => $query->where('commercial_features.active', true)])
            ->get();
    }
}
