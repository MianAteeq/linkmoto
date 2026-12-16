<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

/**
 * What Stripe settled for a Hub payment: gross, platform fee, booking fee, Stripe processing fee and net
 * are kept in separate columns so reported revenue can never be confused with customer payment volume.
 */
class PaymentSettlement extends Model
{
    protected $table = 'commercial_payment_settlements';

    protected $guarded = ['id'];

    protected $casts = [
        'settled_at' => 'datetime',
        'stripe_updated_at' => 'datetime',
        'metadata' => 'array',
    ];
}
