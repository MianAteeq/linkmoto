<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: credit notes. Each line points at the original invoice item and stores the credited net and
 * tax, so "how much of this line has already been credited" is answerable from the ledger rather than by
 * re-deriving it from the current price. Exactly one settlement_method may be executed, which is what
 * stops a credit note from producing both account credit and a cash refund.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_credit_notes') || !Schema::hasTable('commercial_invoice_items')) {
            return;
        }

        Schema::create('commercial_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->nullable()->unique();
            $table->string('stripe_credit_note_id', 64)->nullable()->unique();
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('business_subscription_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('reason', 32);
            $table->text('note')->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->bigInteger('net_minor')->default(0);
            $table->bigInteger('tax_minor')->default(0);
            $table->bigInteger('total_minor')->default(0);
            $table->string('settlement_method', 24)->nullable();
            $table->unsignedBigInteger('collection_invoice_id')->nullable();
            $table->unsignedBigInteger('payment_transaction_id')->nullable();
            $table->unsignedBigInteger('business_credit_id')->nullable();
            $table->json('supplier_snapshot')->nullable();
            $table->json('customer_snapshot')->nullable();
            $table->json('tax_snapshot')->nullable();
            $table->string('status', 24)->default('draft');
            $table->string('sync_status', 20)->default('pending_sync');
            $table->boolean('needs_review')->default(false);
            $table->timestamp('stripe_updated_at')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('idempotency_key', 160)->nullable()->unique();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status'], 'credit_note_business_index');
            $table->index('invoice_id', 'credit_note_invoice_index');
        });

        Schema::create('commercial_credit_note_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credit_note_id')->constrained('commercial_credit_notes')->cascadeOnDelete();
            $table->foreignId('invoice_item_id')->constrained('commercial_invoice_items')->restrictOnDelete();
            $table->decimal('quantity', 12, 4)->default(1);
            $table->bigInteger('net_minor')->default(0);
            $table->bigInteger('tax_minor')->default(0);
            $table->bigInteger('total_minor')->default(0);
            $table->unsignedSmallInteger('tax_rate_bps')->default(0);
            $table->string('tax_classification', 24)->default('outside_scope');
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index('invoice_item_id', 'credit_note_line_item_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_credit_note_lines');
        Schema::dropIfExists('commercial_credit_notes');
    }
};
