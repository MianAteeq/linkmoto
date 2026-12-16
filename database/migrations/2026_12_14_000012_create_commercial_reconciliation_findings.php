<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: the output of comparing Motonos records against Stripe. A finding records both sides of the
 * disagreement and can only be closed by an actor and a note; the underlying documents are never silently
 * overwritten by whichever payload arrived last.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_reconciliation_findings')) {
            return;
        }

        Schema::create('commercial_reconciliation_findings', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->unsignedInteger('business_id')->nullable();
            $table->string('document_type', 32);
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('stripe_reference', 64)->nullable();
            $table->string('field', 64)->nullable();
            $table->text('local_value')->nullable();
            $table->text('stripe_value')->nullable();
            $table->string('severity', 16)->default('notice');
            $table->string('status', 24)->default('open');
            $table->text('detail')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();

            $table->index(['status', 'severity'], 'reconciliation_open_index');
            $table->index(['document_type', 'document_id'], 'reconciliation_document_index');
            $table->index(['type', 'business_id'], 'reconciliation_type_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_reconciliation_findings');
    }
};
