<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_billing_periods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_subscription_id');
            $table->foreign('business_subscription_id', 'capacity_period_subscription_fk')->references('id')->on('business_subscriptions')->restrictOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('billing_timezone', 40);
            $table->char('currency', 3);
            $table->unsignedBigInteger('base_price_minor');
            $table->unsignedBigInteger('unit_price_id')->nullable();
            $table->foreign('unit_price_id', 'capacity_period_unit_price_fk')->references('id')->on('commercial_plan_prices')->restrictOnDelete();
            $table->unsignedBigInteger('unit_price_minor')->nullable();
            $table->unsignedInteger('included_units');
            $table->unsignedInteger('opening_active_units');
            $table->unsignedInteger('peak_units');
            $table->unsignedInteger('closing_active_units')->nullable();
            $table->unsignedBigInteger('opening_amount_minor')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['business_subscription_id', 'starts_at'], 'capacity_period_subscription_start');
        });

        Schema::create('commercial_capacity_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('billing_period_id');
            $table->foreign('billing_period_id', 'capacity_event_period_fk')->references('id')->on('commercial_billing_periods')->restrictOnDelete();
            $table->uuid('operation_reference')->unique();
            $table->json('trade_unit_ids');
            $table->string('event_type', 24);
            $table->timestamp('effective_at');
            $table->unsignedInteger('prior_active');
            $table->unsignedInteger('new_active');
            $table->unsignedInteger('prior_peak');
            $table->unsignedInteger('new_peak');
            $table->unsignedInteger('chargeable_units');
            $table->unsignedBigInteger('unit_price_minor')->nullable();
            $table->unsignedInteger('remaining_days')->nullable();
            $table->unsignedInteger('total_days')->nullable();
            $table->unsignedInteger('actor_id')->nullable();
            $table->timestamps();
        });

        Schema::create('commercial_capacity_charges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('capacity_event_id')->unique('capacity_charge_event_unique');
            $table->foreign('capacity_event_id', 'capacity_charge_event_fk')->references('id')->on('commercial_capacity_events')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('tax_minor')->nullable();
            $table->char('currency', 3);
            $table->string('status', 24)->default('awaiting_policy');
            $table->string('stripe_invoice_item_id')->nullable()->unique('capacity_charge_stripe_item_unique');
            $table->string('stripe_invoice_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_capacity_charges');
        Schema::dropIfExists('commercial_capacity_events');
        Schema::dropIfExists('commercial_billing_periods');
    }
};
