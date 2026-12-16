<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: proof that a financial document was communicated, and the guard that stops a replayed webhook
 * from emailing the same invoice twice. The unique (event, document_type, document_id) key is claimed before
 * the notification is sent, so a retry cannot produce a duplicate customer-facing message.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_notification_log')) {
            return;
        }

        Schema::create('commercial_notification_log', function (Blueprint $table) {
            $table->id();
            $table->string('event', 64);
            $table->string('document_type', 32);
            $table->unsignedBigInteger('document_id');
            $table->unsignedInteger('business_id')->nullable();
            $table->string('channel', 24)->default('email');
            $table->string('recipient', 190)->nullable();
            $table->string('status', 24)->default('queued');
            $table->text('failure_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['event', 'document_type', 'document_id'], 'notification_dedupe_unique');
            $table->index(['business_id', 'created_at'], 'notification_business_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_notification_log');
    }
};
