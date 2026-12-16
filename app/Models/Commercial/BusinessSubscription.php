<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class BusinessSubscription extends Model
{
    protected $table = 'business_subscriptions';

    protected $guarded = ['id'];

    public function scopeCurrentMotonosAccess(Builder $query): Builder
    {
        $now = now();

        return $query->where('product_area', 'motonos')
            ->whereIn('access_status', ['active', 'trialing'])
            ->where('starts_at', '<=', $now)
            ->where(fn (Builder $period) => $period->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public function plan(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function price(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'price_id');
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'business_id');
    }
}
