<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * Money that actually moved, proved by a Stripe object id. Receipts are generated from the payment rows,
 * so a receipt can never claim an amount that was not collected.
 */
class PaymentTransaction extends Model
{
    protected $table = 'commercial_payment_transactions';

    protected $guarded = ['id'];

    protected $casts = [
        'processed_at' => 'datetime',
        'stripe_updated_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function invoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(BusinessInvoice::class, 'invoice_id');
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    public function scopePayments(Builder $query): Builder
    {
        return $query->where('transaction_type', 'payment');
    }

    public function scopeRefunds(Builder $query): Builder
    {
        return $query->where('transaction_type', 'refund');
    }
}
