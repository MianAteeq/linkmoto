<?php

namespace Modules\ClientHub\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientPushDelivery extends Model
{
    protected $table = 'client_push_deliveries';

    protected $guarded = [];

    protected $casts = [
        'attempts' => 'integer',
        'sent_at' => 'datetime',
    ];

    public function notification(): BelongsTo
    {
        return $this->belongsTo(ClientNotification::class, 'client_notification_id');
    }

    public function pushToken(): BelongsTo
    {
        return $this->belongsTo(ClientPushToken::class, 'client_push_token_id');
    }
}
