<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: money that actually moved. One row per payment, refund, reversal or write-off, keyed by the
 * Stripe object that proves it. The two unique keys are what let a webhook be replayed without creating a
 * second receipt or a second refund; the amount is always re-retrieved from Stripe, never trusted from the
 * payload. A receipt is generated from the payment row, so "paid" and "receipted" can never diverge.
 *
 * Note on the charge key: it is widened by 2026_12_14_000014 so that one payment can be refunded in parts, which
 * is what the remaining-refundable ceiling in RefundService is built to allow.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_payment_transactions')) {
            return;
        }

        Schema::create('commercial_payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->nullable()->unique();
            $table->string('transaction_type', 24);
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('credit_note_id')->nullable();
            $table->unsignedBigInteger('business_subscription_id')->nullable();
            $table->string('stripe_payment_intent_id', 64)->nullable();
            $table->string('stripe_charge_id', 64)->nullable();
            $table->string('stripe_refund_id', 64)->nullable();
            $table->string('stripe_transfer_id', 64)->nullable();
            $table->string('stripe_application_fee_id', 64)->nullable();
            $table->bigInteger('amount_minor')->default(0);
            $table->bigInteger('application_fee_minor')->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->string('status', 32);
            $table->string('payment_method_type', 40)->nullable();
            $table->string('receipt_number', 40)->nullable();
            $table->text('document_path')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('stripe_updated_at')->nullable();
            $table->string('idempotency_key', 160)->nullable()->unique();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['transaction_type', 'stripe_charge_id'], 'payment_txn_charge_unique');
            $table->unique(['transaction_type', 'stripe_refund_id'], 'payment_txn_refund_unique');
            $table->index(['business_id', 'transaction_type', 'processed_at'], 'payment_txn_business_index');
            $table->index('stripe_payment_intent_id', 'payment_txn_intent_index');
            $table->index('invoice_id', 'payment_txn_invoice_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_payment_transactions');
    }
};
