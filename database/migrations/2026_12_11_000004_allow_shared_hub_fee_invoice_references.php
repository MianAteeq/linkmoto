<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // One monthly subscription invoice reserves many hub booking fees under the same Stripe
        // invoice id, so the reservation reference can no longer be unique per fee.
        Schema::table('hub_booking_fees', function (Blueprint $table) {
            $table->dropUnique('hub_booking_fees_reservation_reference_unique');
            $table->index('reservation_reference', 'hub_fee_reservation_index');
        });
    }

    public function down(): void
    {
        Schema::table('hub_booking_fees', function (Blueprint $table) {
            $table->dropIndex('hub_fee_reservation_index');
            $table->unique('reservation_reference');
        });
    }
};