<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

class CreditApplication extends Model
{
    protected $table = 'commercial_credit_applications';

    protected $guarded = ['id'];

    protected $casts = [
        'application_date' => 'date',
        'approved_at' => 'datetime',
        'applied_at' => 'datetime',
    ];

    public function credit(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(BusinessCredit::class, 'business_credit_id');
    }
}
