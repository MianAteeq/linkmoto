<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: effective-dated VAT rates. A rate is never edited in place; a change is a new row with a
 * later effective_from, so the classification and rate stored on an invoice line remain the ones that
 * applied when the invoice was issued. Legacy vat_rates (vendor/customer invoices) is left untouched.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_tax_rates')) {
            return;
        }

        Schema::create('commercial_tax_rates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('jurisdiction', 40)->default('GB');
            $table->string('classification', 24);
            $table->unsignedSmallInteger('rate_bps');
            $table->boolean('inclusive')->default(false);
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->string('stripe_tax_rate_id', 64)->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('policy_version', 40)->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['classification', 'status', 'effective_from'], 'tax_rate_effective_index');
            $table->index('jurisdiction', 'tax_rate_jurisdiction_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_tax_rates');
    }
};
