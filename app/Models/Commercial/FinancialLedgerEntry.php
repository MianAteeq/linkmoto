<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * One append-only movement. The model exposes no way to change a posted entry: corrections are made by
 * posting an opposing entry, which is the only way history stays auditable.
 */
class FinancialLedgerEntry extends Model
{
    protected $table = 'commercial_financial_ledger';

    protected $guarded = ['id'];

    const UPDATED_AT = null;

    protected $casts = [
        'service_period_start' => 'datetime',
        'service_period_end' => 'datetime',
        'occurred_at' => 'datetime',
        'metadata' => 'array',
    ];

    /** Signed value: the amount column is always positive, the direction lives in sign. */
    public function signedAmount(): int
    {
        return (int) $this->amount_minor * (int) $this->sign;
    }

    public function invoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(BusinessInvoice::class, 'invoice_id');
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
