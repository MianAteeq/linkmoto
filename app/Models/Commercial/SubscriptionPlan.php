<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPlan extends Model
{
    protected $table = 'commercial_subscription_plans';

    protected $guarded = ['id'];

    public function prices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PlanPrice::class, 'plan_id');
    }

    public function products(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'commercial_plan_products', 'plan_id', 'product_id');
    }
}
