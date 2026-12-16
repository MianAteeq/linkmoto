<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: what Stripe actually settled for a Hub payment. Fed only by Connect webhooks (payment_intent.succeeded,
 * charge.refunded, transfer.reversed, application_fee.created/refunded) while settlement_ledger is on, which is
 * why it stays empty until the Connect feed exists (gap A). Amounts are re-retrieved from Stripe; the ledger is
 * the place gross, platform fee, booking fee, processing fee and net are kept apart so reported revenue can never
 * be confused with customer payment volume.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_payment_settlements')) {
            return;
        }

        Schema::create('commercial_payment_settlements', function (Blueprint $table) {
            $table->id();
            $table->string('stripe_payment_intent_id', 64)->unique();
            $table->string('stripe_charge_id', 64)->nullable();
            $table->string('stripe_transfer_id', 64)->nullable();
            $table->string('stripe_application_fee_id', 64)->nullable();
            $table->unsignedInteger('business_id')->nullable();
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('trade_unit_id')->nullable();
            $table->string('connected_account', 64)->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->bigInteger('gross_minor')->default(0);
            $table->unsignedInteger('rate_bps')->default(10000);
            $table->bigInteger('fee_minor')->default(0);
            $table->bigInteger('stripe_processing_fee_minor')->default(0);
            $table->bigInteger('platform_fee_minor')->default(0);
            $table->bigInteger('booking_fee_minor')->default(0);
            $table->bigInteger('vat_minor')->default(0);
            $table->bigInteger('settlement_minor')->default(0);
            $table->string('collection_status', 24)->default('pending');
            $table->string('refund_status', 24)->default('none');
            $table->bigInteger('refunded_minor')->default(0);
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('stripe_updated_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'collection_status'], 'settlement_business_index');
            $table->index('booking_id', 'settlement_booking_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_payment_settlements');
    }
};
