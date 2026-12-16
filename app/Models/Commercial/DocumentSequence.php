<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

/**
 * A per-prefix, per-period counter. Allocated with a row lock inside the document transaction; a voided
 * document keeps its number and the counter is never rewound.
 */
class DocumentSequence extends Model
{
    protected $table = 'commercial_document_sequences';

    protected $guarded = ['id'];
}
