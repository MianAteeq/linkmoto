<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;


/**
 * Phase 7: one row per charge on an invoice. Every amount is stored, never derived, because a
 * later price change, discount edit or VAT rate change must not be able to move history. The
 * unique (invoice, source, charge_type) key is what makes a retried webhook or a re-run of the
 * generator attach a charge exactly once.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_invoice_items') || !Schema::hasTable('commercial_subscription_invoices')) {
            return;
        }

        Schema::create('commercial_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('commercial_subscription_invoices')->restrictOnDelete();
            $table->unsignedInteger('business_id')->nullable();
            $table->string('charge_type', 40);
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('trade_unit_id')->nullable();
            // Deliberately not a foreign key: it pins the commercial_plan_prices row that priced
            // this line, and a price version must stay readable even if it is later retired.
            $table->unsignedBigInteger('price_id')->nullable();
            $table->decimal('quantity', 12, 4)->default(1);
            $table->bigInteger('unit_amount')->default(0);
            $table->bigInteger('original_amount')->default(0);
            $table->unsignedSmallInteger('discount_rate_bps')->default(0);
            $table->bigInteger('discount_amount')->default(0);
            $table->bigInteger('net_amount')->default(0);
            $table->unsignedSmallInteger('tax_rate_bps')->default(0);
            $table->string('tax_classification', 24)->default('outside_scope');
            $table->bigInteger('tax_amount')->default(0);
            $table->bigInteger('gross_amount')->default(0);
            $table->char('currency', 3)->default('GBP');
            $table->text('description')->nullable();
            $table->timestamp('service_period_start')->nullable();
            $table->timestamp('service_period_end')->nullable();
            $table->string('stripe_invoice_line_id', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['invoice_id', 'source_type', 'source_id', 'charge_type'], 'invoice_line_source_unique');
            $table->index(['business_id', 'charge_type'], 'invoice_line_business_index');
            $table->index('stripe_invoice_line_id', 'invoice_line_stripe_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_invoice_items');
    }
};
