<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('business_subscriptions', 'checkout_reference')) {
            Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->foreignId('price_id')->nullable()->constrained('commercial_plan_prices')->restrictOnDelete();
            $table->uuid('checkout_reference')->nullable()->unique('business_sub_checkout_ref_unique');
            $table->string('stripe_checkout_id')->nullable()->unique('business_sub_stripe_checkout_unique');
            $table->string('stripe_customer_id')->nullable();
            $table->string('stripe_subscription_id')->nullable()->unique('business_sub_stripe_sub_unique');
            $table->string('stripe_subscription_item_id')->nullable();
            $table->string('stripe_price_id')->nullable();
            $table->string('stripe_status')->nullable();
            $table->string('payment_status')->default('not_due');
            $table->char('currency', 3)->nullable();
            $table->unsignedBigInteger('base_price_snapshot')->nullable();
            $table->unsignedInteger('included_trade_units')->nullable();
            $table->unsignedInteger('trial_months')->default(0);
            foreach (['checkout_expires_at', 'activated_at', 'trial_started_at', 'trial_ends_at', 'current_period_start', 'current_period_end', 'billing_anchor_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
            $table->boolean('cancel_at_period_end')->default(false);
            });
        }

        if (!Schema::hasTable('commercial_stripe_events')) {
            Schema::create('commercial_stripe_events', function (Blueprint $table) {
            $table->string('stripe_event_id')->primary();
            $table->string('type');
            $table->timestamp('processed_at');
            });
        }

        if (!Schema::hasTable('commercial_subscription_invoices')) {
            Schema::create('commercial_subscription_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_subscription_id');
            $table->string('stripe_invoice_id');
            $table->string('number')->nullable();
            $table->char('currency', 3);
            $table->bigInteger('subtotal_minor');
            $table->bigInteger('tax_minor');
            $table->bigInteger('total_minor');
            $table->bigInteger('paid_minor');
            $table->bigInteger('remaining_minor');
            $table->string('status');
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->text('invoice_pdf')->nullable();
            $table->text('hosted_invoice_url')->nullable();
            $table->timestamps();
            });
        }
        Schema::table('commercial_subscription_invoices', function (Blueprint $table) {
            $table->foreign('business_subscription_id', 'commercial_invoice_subscription_fk')
                ->references('id')->on('business_subscriptions')->restrictOnDelete();
            $table->unique('stripe_invoice_id', 'commercial_invoice_stripe_id_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_subscription_invoices');
        Schema::dropIfExists('commercial_stripe_events');
        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_id');
            foreach (['business_sub_checkout_ref_unique', 'business_sub_stripe_checkout_unique', 'business_sub_stripe_sub_unique'] as $index) {
                $table->dropUnique($index);
            }
            $table->dropColumn([
                'checkout_reference', 'stripe_checkout_id', 'stripe_customer_id', 'stripe_subscription_id',
                'stripe_subscription_item_id', 'stripe_price_id', 'stripe_status', 'payment_status', 'currency',
                'base_price_snapshot', 'included_trade_units', 'trial_months', 'checkout_expires_at',
                'activated_at', 'trial_started_at', 'trial_ends_at', 'current_period_start',
                'current_period_end', 'billing_anchor_at', 'cancel_at_period_end',
            ]);
        });
    }
};
