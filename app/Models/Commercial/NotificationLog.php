<?php

namespace App\Models\Commercial;

use Illuminate\Database\Eloquent\Model;

/**
 * Claims the right to send one notification for one document and event. The unique key is claimed before
 * the message is sent, so a replayed webhook cannot email a customer twice.
 */
class NotificationLog extends Model
{
    protected $table = 'commercial_notification_log';

    protected $guarded = ['id'];

    protected $casts = [
        'sent_at' => 'datetime',
    ];
}
