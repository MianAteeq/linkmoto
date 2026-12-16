<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * A recorded disagreement between the Motonos books and Stripe. Closing a finding needs an actor and a
 * note; the documents themselves are corrected by an append-only adjustment, never in place.
 */
class ReconciliationFinding extends Model
{
    protected $table = 'commercial_reconciliation_findings';

    protected $guarded = ['id'];

    protected $casts = [
        'resolved_at' => 'datetime',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ['open', 'reviewing']);
    }
}
