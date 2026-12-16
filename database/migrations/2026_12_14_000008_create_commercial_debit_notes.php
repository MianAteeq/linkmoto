<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: debit notes. Stripe has no native debit note, so one is modelled here and collected either as
 * an extra line on the next consolidated invoice (planned default) or as a standalone invoice. The unique
 * (collection_invoice_id, invoice_item_id) key is what prevents the same debit being attached twice when
 * an invoice generation job retries.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_debit_notes')) {
            return;
        }

        Schema::create('commercial_debit_notes', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->nullable()->unique();
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('business_subscription_id')->nullable();
            $table->unsignedBigInteger('original_invoice_id')->nullable();
            $table->unsignedBigInteger('invoice_item_id')->nullable();
            $table->string('reason', 32);
            $table->string('charge_type', 40)->default('adjustment');
            $table->text('description')->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->bigInteger('net_minor')->default(0);
            $table->bigInteger('tax_minor')->default(0);
            $table->bigInteger('total_minor')->default(0);
            $table->unsignedSmallInteger('tax_rate_bps')->default(0);
            $table->string('tax_classification', 24)->default('outside_scope');
            $table->string('collection_method', 24)->default('next_invoice');
            $table->unsignedBigInteger('collection_invoice_id')->nullable();
            $table->string('stripe_invoice_item_id', 64)->nullable();
            $table->string('status', 24)->default('draft');
            $table->boolean('needs_review')->default(false);
            $table->json('tax_snapshot')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('idempotency_key', 160)->nullable()->unique();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['collection_invoice_id', 'invoice_item_id'], 'debit_note_charge_unique');
            $table->index(['business_id', 'status', 'collection_method'], 'debit_note_collection_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_debit_notes');
    }
};
