<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

class CreditNoteLine extends Model
{
    protected $table = 'commercial_credit_note_lines';

    protected $guarded = ['id'];

    protected $casts = [
        'quantity' => 'decimal:4',
        'metadata' => 'array',
    ];

    public function creditNote(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(CreditNote::class, 'credit_note_id');
    }

    public function invoiceItem(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class, 'invoice_item_id');
    }
}
