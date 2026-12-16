<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * The invoice entity: the table that started as a Stripe mirror and now also carries the Motonos
 * document state (sync lane, payment lane, snapshots and the PDF path). Stripe remains authoritative
 * for anything it charges; the three lanes are deliberately kept separate and never collapsed.
 */
class BusinessInvoice extends Model
{
    protected $table = 'commercial_subscription_invoices';

    protected $guarded = ['id'];

    protected $casts = [
        'period_start' => 'datetime',
        'period_end' => 'datetime',
        'due_date' => 'datetime',
        'issued_at' => 'datetime',
        'paid_at' => 'datetime',
        'finalized_at' => 'datetime',
        'stripe_updated_at' => 'datetime',
        'supplier_snapshot' => 'array',
        'customer_snapshot' => 'array',
        'tax_snapshot' => 'array',
        'sync_notes' => 'array',
        'stripe_view' => 'array',
        'needs_review' => 'boolean',
    ];

    public function subscription(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(BusinessSubscription::class, 'business_subscription_id');
    }

    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(InvoiceItem::class, 'invoice_id');
    }

    public function ledgerEntries(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(FinancialLedgerEntry::class, 'invoice_id');
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    /** A document may only be changed while it is a draft that has not been synced to Stripe. */
    public function isEditable(): bool
    {
        return $this->status === 'draft' && $this->sync_status !== 'sync_failed';
    }

    public function isFinalized(): bool
    {
        return in_array($this->status, ['open', 'paid', 'uncollectible'], true);
    }
}
