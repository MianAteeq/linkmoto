<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hub_booking_fees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('booking_id')->unique();
            $table->unsignedBigInteger('business_id');
            $table->unsignedBigInteger('trade_unit_id');
            $table->unsignedBigInteger('origin_subscription_id');
            $table->string('origin_plan_code');
            $table->string('eligibility_status');
            $table->string('collection_status');
            $table->string('collection_method')->nullable();
            $table->unsignedInteger('net_minor');
            $table->unsignedInteger('vat_minor');
            $table->unsignedSmallInteger('vat_rate_bps');
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('accrued_at')->nullable();
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->string('reservation_reference')->nullable()->unique();
            $table->string('collection_reference')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'eligibility_status', 'collection_status', 'period_end'], 'hub_fee_billing_index');
        });
        Schema::create('hub_booking_fee_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_id')->constrained('hub_booking_fees')->restrictOnDelete();
            $table->string('operation_reference')->unique();
            $table->string('event_type');
            $table->json('details');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hub_booking_fee_events');
        Schema::dropIfExists('hub_booking_fees');
    }
};
