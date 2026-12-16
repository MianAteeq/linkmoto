<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class CreditNote extends Model
{
    protected $table = 'commercial_credit_notes';

    protected $guarded = ['id'];

    protected $casts = [
        'issued_at' => 'datetime',
        'voided_at' => 'datetime',
        'approved_at' => 'datetime',
        'stripe_updated_at' => 'datetime',
        'supplier_snapshot' => 'array',
        'customer_snapshot' => 'array',
        'tax_snapshot' => 'array',
        'metadata' => 'array',
        'needs_review' => 'boolean',
    ];

    public function lines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CreditNoteLine::class, 'credit_note_id');
    }

    public function invoice(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(BusinessInvoice::class, 'invoice_id');
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    public function isIssued(): bool
    {
        return in_array($this->status, ['issued', 'void'], true);
    }
}
