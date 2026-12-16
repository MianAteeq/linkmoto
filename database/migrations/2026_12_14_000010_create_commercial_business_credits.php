<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: account credit. A credit is issued by a source document (credit note, adjustment, approved
 * opening balance) and consumed by applications that apply it to an invoice. There is deliberately no
 * "remaining balance" column: the spendable amount is always derived by summing the ledger entries for the
 * business, so an editable balance can never drift from the transactions behind it.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_business_credits')) {
            return;
        }

        Schema::create('commercial_business_credits', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id');
            $table->string('source_type', 32);
            $table->unsignedBigInteger('credit_note_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('adjustment_id')->nullable();
            $table->char('currency', 3)->default('GBP');
            $table->bigInteger('original_amount_minor');
            $table->string('status', 24)->default('available');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->text('reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'credit_note_id'], 'business_credit_source_unique');
            $table->index(['business_id', 'status'], 'business_credit_business_index');
        });

        Schema::create('commercial_credit_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_credit_id')->constrained('commercial_business_credits')->restrictOnDelete();
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3)->default('GBP');
            $table->date('application_date');
            $table->string('status', 24)->default('requested');
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->text('note')->nullable();
            $table->string('idempotency_key', 160)->nullable()->unique();
            $table->timestamps();

            $table->index(['business_id', 'status'], 'credit_application_business_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_credit_applications');
        Schema::dropIfExists('commercial_business_credits');
    }
};
