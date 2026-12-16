<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * Account credit created by a source document. There is intentionally no remaining-amount attribute: the
 * spendable balance is derived from the ledger so it can never drift from the entries behind it.
 */
class BusinessCredit extends Model
{
    protected $table = 'commercial_business_credits';

    protected $guarded = ['id'];

    protected $casts = [
        'issued_at' => 'datetime',
        'expires_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function applications(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CreditApplication::class, 'business_credit_id');
    }

    public function scopeUsable(Builder $query, $at = null): Builder
    {
        $at = $at ?? now();

        return $query->where('status', 'available')->where('issued_at', '<=', $at)
            ->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>', $at));
    }
}
