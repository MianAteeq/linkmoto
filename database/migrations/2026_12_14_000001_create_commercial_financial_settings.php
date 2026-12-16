<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: the supplier's own financial identity and the document numbering formats every new
 * document depends on. Stored as keyed rows so a value can be versioned, approved and audited
 * without an ALTER. Nothing here is required to exist: FinancialSettings::get() falls back to the
 * current config('commercial_billing.*') values so an upgrade does not break before an admin saves.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('commercial_financial_settings')) {
            return;
        }

        Schema::create('commercial_financial_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->string('group', 40)->default('general');
            $table->json('value')->nullable();
            $table->boolean('requires_approval')->default(false);
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index('group', 'financial_settings_group_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_financial_settings');
    }
};
