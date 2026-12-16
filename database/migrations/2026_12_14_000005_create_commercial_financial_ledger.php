<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: the append-only financial ledger. Every document that changes what the business owes or
 * is owed posts a balanced group of entries here. The table has no updated_at column and no code path
 * updates or deletes a row: a mistake is corrected by an opposing entry, never by editing history.
 * The unique idempotency key is what makes a replayed webhook or a retried job post exactly once.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_financial_ledger')) {
            return;
        }

        Schema::create('commercial_financial_ledger', function (Blueprint $table) {
            $table->id();
            $table->string('idempotency_key', 190)->unique();
            $table->string('entry_group', 64);
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('business_subscription_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('document_type', 32);
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('account', 40);
            $table->string('charge_type', 40)->nullable();
            $table->smallInteger('sign')->default(1);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3)->default('GBP');
            $table->unsignedSmallInteger('tax_rate_bps')->nullable();
            $table->string('tax_classification', 24)->nullable();
            $table->timestamp('service_period_start')->nullable();
            $table->timestamp('service_period_end')->nullable();
            $table->timestamp('occurred_at');
            $table->text('description')->nullable();
            $table->json('metadata')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at');

            $table->index(['business_id', 'occurred_at'], 'financial_ledger_business_index');
            $table->index(['document_type', 'document_id'], 'financial_ledger_document_index');
            $table->index('entry_group', 'financial_ledger_group_index');
            $table->index('account', 'financial_ledger_account_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_financial_ledger');
    }
};
