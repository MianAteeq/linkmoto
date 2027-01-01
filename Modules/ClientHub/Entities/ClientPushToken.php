<?php

namespace Modules\ClientHub\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClientPushToken extends Model
{
    protected $table = 'client_push_tokens';

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
        'last_seen_at' => 'datetime',
        'disabled_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(ClientPushDelivery::class, 'client_push_token_id');
    }

    public function scopeActiveIos($query)
    {
        return $query->where('platform', 'ios')->where('is_active', true);
    }

    public function scopeActiveAndroid($query)
    {
        return $query->where('platform', 'android')->where('is_active', true);
    }

    public function toApiArray(): array
    {
        return [
            'id' => (string) $this->id,
            'platform' => $this->platform,
            'deviceToken' => $this->device_token,
            'environment' => $this->environment,
            'bundleId' => $this->bundle_id,
            'deviceId' => $this->device_id,
            'deviceName' => $this->device_name,
            'appVersion' => $this->app_version,
            'isActive' => (bool) $this->is_active,
            'lastSeenAt' => $this->last_seen_at?->toISOString(),
        ];
    }
}
