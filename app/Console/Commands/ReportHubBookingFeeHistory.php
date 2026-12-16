<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReportHubBookingFeeHistory extends Command
{
    protected $signature = 'commercial:report-hub-booking-fees {--business= : Restrict to a business ID}';

    protected $description = 'List Hub booking fee evidence for review without creating charges';

    public function handle(): int
    {
        $query = DB::table('bookings as booking')
            ->leftJoin('hub_booking_fees as fee', 'fee.booking_id', '=', 'booking.id')
            ->where(fn ($query) => $query->where('booking.is_hub', 1)->orWhereNotNull('fee.id'));
        if ($this->option('business') !== null) {
            $businessId = filter_var($this->option('business'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($businessId === false) {
                $this->error('Provide a positive business ID.');

                return self::INVALID;
            }
            $query->where('booking.vender_id', $businessId);
        }

        $rows = $query->select([
            'booking.id', 'booking.vender_id', 'booking.trading_id', 'booking.status',
            'booking.queue_date', 'fee.id as fee_id', 'fee.checked_in_at', 'fee.eligibility_status',
            'fee.collection_status', 'fee.collection_reference', 'fee.reservation_reference',
        ])->orderBy('booking.id')->cursor();

        foreach ($rows as $row) {
            $this->line(json_encode((array) $row + [
                'origin_evidence' => $row->fee_id ? 'verified_hub_connect' : 'legacy_hub_flag_only',
                'review' => $row->fee_id ? null : 'Verify original source and settlement before proposing any adjustment.',
            ], JSON_THROW_ON_ERROR));
        }

        return self::SUCCESS;
    }
}
