<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

class BusinessStripeAccount extends Model
{
    protected $guarded = ['id'];
    protected $casts = [
        'details_submitted' => 'boolean', 'charges_enabled' => 'boolean', 'payouts_enabled' => 'boolean',
        'capabilities' => 'array', 'requirements_due' => 'array', 'last_synced_at' => 'datetime',
    ];
}
