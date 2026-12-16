<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * An effective-dated VAT rate. Rates are never edited in place: a change is a new row, so a rate that
 * already backs a finalized invoice line stays addressable.
 */
class TaxRate extends Model
{
    protected $table = 'commercial_tax_rates';

    protected $guarded = ['id'];

    protected $casts = [
        'inclusive' => 'boolean',
        'effective_from' => 'date',
        'effective_until' => 'date',
        'approved_at' => 'datetime',
    ];

    public function scopeEffective(Builder $query, $at): Builder
    {
        return $query->where('status', 'active')
            ->whereDate('effective_from', '<=', $at)
            ->where(fn (Builder $window) => $window->whereNull('effective_until')->orWhereDate('effective_until', '>=', $at));
    }

    public function appliesTo($at): bool
    {
        return $this->status === 'active'
            && $this->effective_from <= $at->toDateString()
            && ($this->effective_until === null || $this->effective_until >= $at->toDateString());
    }
}
