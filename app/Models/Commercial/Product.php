<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $table = 'commercial_products';

    protected $guarded = ['id'];

    public function features(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Feature::class, 'commercial_product_features', 'product_id', 'feature_id');
    }

    public function plans(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(SubscriptionPlan::class, 'commercial_plan_products', 'product_id', 'plan_id');
    }
}
