<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * A single charge on an invoice. Every amount is stored at issue time: a later price, discount or VAT
 * rate change must never be able to move the value of a finalized line.
 */
class InvoiceItem extends Model
{
    protected $table = 'commercial_invoice_items';

    protected $guarded = ['id'];

    protected $casts = [
        'metadata' => 'array',
        'service_period_start' => 'datetime',
        'service_period_end' => 'datetime',
    ];

    public function invoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(BusinessInvoice::class, 'invoice_id');
    }

    public function price(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'price_id');
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
