<?php

namespace Modules\Vender\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Deposit extends Model
{
    use HasFactory;
    protected $guarded = [];
    
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id', 'id');
    }
    
    protected $appends = ['deposit_no', 'link_url', 'link_status']; // Optional: include in JSON

    public function getDepositNoAttribute($value)
    {
        $id = optional($this->booking)->trading_id ?? 0;

        return 'PAY-'."TRU".str_pad($id, 5, "0", STR_PAD_LEFT)."-". str_pad($this->id, 5, "0", STR_PAD_LEFT);
    }

    private function resolvePaymentMetaLog(): ?\App\Models\Log
    {
        if (strcasecmp((string) $this->payment_method, 'Payment Link') !== 0 || !$this->id) {
            return null;
        }

        return \App\Models\Log::where('type', 'PaymentMeta')
            ->where('event_detail', 'like', '%"deposit_id":' . (int) $this->id . '%')
            ->latest('id')
            ->first();
    }

    public function getLinkStatusAttribute()
    {
        if (!empty($this->attributes['status'])) {
            return $this->attributes['status'];
        }
        if (!empty($this->attributes['payment_link_status'])) {
            return $this->attributes['payment_link_status'];
        }
        if (strcasecmp((string) $this->payment_method, 'Tap to Pay') === 0) {
            return 'Paid';
        }
        $metaLog = $this->resolvePaymentMetaLog();
        if (!$metaLog) {
            return null;
        }
        $meta = json_decode((string) $metaLog->event_detail, true);
        return is_array($meta) ? ($meta['link_status'] ?? null) : null;
    }

    public function getLinkUrlAttribute()
    {
        if (!empty($this->attributes['payment_link_url'])) {
            return $this->attributes['payment_link_url'];
        }
        $metaLog = $this->resolvePaymentMetaLog();
        if (!$metaLog || !$metaLog->type_id) {
            return null;
        }
        return \App\Models\Log::where('type', 'PaymentLinkUrl')
            ->where('type_id', $metaLog->type_id)
            ->orderBy('id')
            ->pluck('event_detail')
            ->implode('') ?: null;
    }
}
