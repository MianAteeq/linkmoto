<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * An additional charge that must be collected. Stripe has no debit note object, so collection happens
 * either as a line on the next consolidated invoice or on a standalone invoice, never both.
 */
class DebitNote extends Model
{
    protected $table = 'commercial_debit_notes';

    protected $guarded = ['id'];

    protected $casts = [
        'issued_at' => 'datetime',
        'collected_at' => 'datetime',
        'voided_at' => 'datetime',
        'approved_at' => 'datetime',
        'tax_snapshot' => 'array',
        'metadata' => 'array',
        'needs_review' => 'boolean',
    ];

    public function scopeAwaitingCollection(Builder $query): Builder
    {
        return $query->where('status', 'issued')->where('collection_method', 'next_invoice')->whereNull('collection_invoice_id');
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
