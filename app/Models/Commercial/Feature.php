<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

class Feature extends Model
{
    protected $table = 'commercial_features';

    protected $guarded = ['id'];

    public function products(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'commercial_product_features', 'feature_id', 'product_id');
    }
}
