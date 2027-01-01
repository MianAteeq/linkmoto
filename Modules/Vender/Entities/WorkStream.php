<?php

namespace Modules\Vender\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class WorkStream extends Model
{
    use HasFactory;
    protected $guarded = [];

    protected $casts = [
        'is_default' => 'boolean',
    ];

    
}
