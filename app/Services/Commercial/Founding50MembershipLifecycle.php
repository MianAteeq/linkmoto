<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class Founding50MembershipLifecycle
{
    public function __construct(private Founding50RetentionService $retention)
    {
    }

    public function reconcile(int $businessId): void
    {
        DB::transaction(function () use ($businessId) {
            $membership = DB::table('business_discounts as d')->join('discount_programmes as p', 'p.id', '=', 'd.programme_id')
                ->where('p.code', Founding50EligibilityService::CODE)->where('d.business_id', $businessId)
                ->where('d.status', '<>', Founding50RetentionService::FORFEITED)->select('d.*')->lockForUpdate()->first();
            if (!$membership) {
                return;
            }

            $now = CarbonImmutable::now('UTC');
            $cancelled = BusinessSubscription::where('business_id', $businessId)->where('product_area', 'motonos')
                ->where('access_status', 'cancelled')->whereNotNull('activated_at')->whereNotNull('ends_at')
                ->where('ends_at', '>=', $membership->qualified_at)->where('ends_at', '<=', $now)
                ->when($membership->effective_cancelled_at, fn ($query) => $query->where('ends_at',
                    $membership->status === Founding50RetentionService::GRACE_PERIOD ? '>=' : '>',
                    $membership->effective_cancelled_at))
                ->orderBy('ends_at')->orderBy('id')->first();
            if (!$cancelled) {
                return;
            }

            $endedAt = CarbonImmutable::parse($cancelled->ends_at, 'UTC');
            $replacement = BusinessSubscription::where('business_id', $businessId)->where('product_area', 'motonos')
                ->where('id', '<>', $cancelled->id)->where('activated_at', '>=', $endedAt)->where('activated_at', '<=', $now)
                ->orderBy('activated_at')->first();
            $result = $this->retention->evaluate($endedAt, $now, $replacement
                ? CarbonImmutable::parse($replacement->activated_at, 'UTC') : null);
            if ($result === Founding50RetentionService::FORFEITED && !$replacement
                && BusinessSubscription::where('business_id', $businessId)->where('product_area', 'motonos')
                    ->where('access_status', 'pending_activation')->where('created_at', '<=', $this->retention->deadline($endedAt))
                    ->where('created_at', '>=', $endedAt)->exists()) {
                return;
            }
            $status = $result === Founding50RetentionService::RESTORED
                ? 'awarded_pending_post_beta' : $result;
            if ($membership->status === $status && $membership->effective_cancelled_at === $cancelled->ends_at) {
                return;
            }

            DB::table('business_discounts')->where('id', $membership->id)->update([
                'status' => $status, 'effective_cancelled_at' => $endedAt,
                'retention_expires_at' => $this->retention->deadline($endedAt),
                'forfeited_at' => $result === Founding50RetentionService::FORFEITED ? $now : null,
                'updated_at' => $now,
            ]);
            DB::table('discount_events')->insertOrIgnore([
                'business_discount_id' => $membership->id,
                'operation_reference' => 'founding50-retention:' . $membership->id . ':' . $cancelled->id . ':' . $result,
                'event_type' => $result, 'previous_status' => $membership->status, 'new_status' => $status, 'created_at' => $now,
            ]);
        }, 3);
    }
}
