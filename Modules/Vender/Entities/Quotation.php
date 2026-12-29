<?php

namespace Modules\Vender\Entities;

use App\Http\Middleware\Vender;
use App\Models\Log;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Admin\Entities\Services;
use Modules\ClientHub\Entities\Client;

class Quotation extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::created(function (Quotation $quotation) {
            $status = strtoupper(trim((string) $quotation->status));
            if ($status !== 'DRAFT' && !(request()?->user() instanceof Client)) {
                \Modules\ClientHub\Services\ClientNotificationService::notifyForQuotation($quotation);
            }
        });

        static::updated(function (Quotation $quotation) {
            if ($quotation->wasChanged('status') && !(request()?->user() instanceof Client)) {
                \Modules\ClientHub\Services\ClientNotificationService::notifyForQuotation($quotation);
            }
        });
    }


    /**
     * Get the user that owns the Quotation
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */

    /**************** vehicle ************************/

    public function vender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vender_id', 'id');
    }

    public function trading_unit(): BelongsTo
    {
        return $this->belongsTo(TradingUnit::class, 'trading_id', 'id');
    }

    /**************** vehicle ************************/

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id', 'id')->withTrashed();
    }

    /**************** Contact Detail ************************/

    public function contact_detail(): BelongsTo
    {
        return $this->belongsTo(ContactDetail::class, 'contact_detail_id', 'id');
    }
    public function hub_contact(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'contact_detail_id', 'id');
    }
    /**************** Service ************************/

    public function service(): BelongsTo
    {
        return $this->belongsTo(Services::class, 'service_id', 'id');
    }


    /**************** Job Request ************************/

    /**
     * Get all of the comments for the Quotation
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function job_requests(): HasMany
    {
        return $this->hasMany(JobRequest::class, 'quotation_id', 'id');
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(Deposit::class, 'booking_id', 'id');
    }

    /**************** Quotation Item ************************/

    /**
     * Get all of the comments for the Quotation
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function quotation_item(): HasMany
    {
        return $this->hasMany(QuotationItem::class, 'quotation_id', 'id');
    }
    public function booking(): HasOne
    {
        return $this->hasOne(Booking::class, 'quotation_id', 'id');
    }
    public function job_logs(): HasMany
    {
        return $this->hasMany(Log::class, 'type_id', 'id')->where('type','Quote');
    }
    
    public function getServiceTypeAttribute($value)
    {
        if($value=="On-Premises"){
            return 'On-site';
        }
        return ucfirst($value);
    }
    protected $appends = ['quotation_no']; // Optional: include in JSON

    public function getQuotationNoAttribute($value)
    {
        // You can use any attribute from the model
        $id = $this->trading_id;
        $prefix = 'TRU';

        return 'QTE-'."TRU".str_pad($id, 5, "0", STR_PAD_LEFT)."-". str_pad($this->id, 5, "0", STR_PAD_LEFT);
    }



}
