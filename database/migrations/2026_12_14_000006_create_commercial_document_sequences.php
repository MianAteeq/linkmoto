<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: transactional document number allocation. One row per prefix per period; the value is
 * advanced with lockForUpdate() inside the same database transaction that writes the document, so two
 * concurrent webhooks cannot receive the same number. Voiding a document never decrements or reuses a
 * number: gaps are expected and are the audit trail that a document existed.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_document_sequences')) {
            return;
        }

        Schema::create('commercial_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('prefix', 24);
            $table->string('period', 16);
            $table->unsignedBigInteger('last_value')->default(0);
            $table->timestamps();

            $table->unique(['prefix', 'period'], 'document_sequence_period_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_document_sequences');
    }
};
