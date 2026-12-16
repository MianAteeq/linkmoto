<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * booking_job_requests originally gained trading_id outside the migration log, the
 * same way bank_accounts gained its status columns. Every writer (Hub booking
 * requests, Hub quotations and the vendor job-request screens) passes it, and the
 * model falls back to it when a booking is not loaded, so restore it idempotently.
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('booking_job_requests', 'trading_id')) {
            Schema::table('booking_job_requests', function (Blueprint $table) {
                $table->integer('trading_id')->nullable()->after('vender_id');
            });
        }

        // Existing rows belong to a booking that already carries the trade unit.
        DB::table('booking_job_requests')
            ->join('bookings', 'bookings.id', '=', 'booking_job_requests.booking_id')
            ->whereNull('booking_job_requests.trading_id')
            ->update(['booking_job_requests.trading_id' => DB::raw('bookings.trading_id')]);
    }

    public function down()
    {
        if (Schema::hasColumn('booking_job_requests', 'trading_id')) {
            Schema::table('booking_job_requests', function (Blueprint $table) {
                $table->dropColumn('trading_id');
            });
        }
    }
};
