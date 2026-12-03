<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_push_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('platform', 16)->default('ios');
            $table->string('device_token', 255);
            $table->string('environment', 20)->default('production'); // sandbox | production
            $table->string('bundle_id', 128)->default('com.motonos.hub');
            $table->string('device_id', 128)->nullable();
            $table->string('device_name', 128)->nullable();
            $table->string('app_version', 32)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->string('disable_reason', 128)->nullable();
            $table->timestamps();

            $table->unique(['platform', 'device_token'], 'client_push_tokens_platform_token_unique');
            $table->index(['client_id', 'platform', 'is_active'], 'client_push_tokens_client_active_idx');
        });

        Schema::create('client_push_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_notification_id')->constrained('client_notifications')->cascadeOnDelete();
            $table->foreignId('client_push_token_id')->constrained('client_push_tokens')->cascadeOnDelete();
            $table->string('status', 24)->default('pending'); // pending | sent | failed | disabled
            $table->unsignedInteger('attempts')->default(0);
            $table->string('apns_id', 128)->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['client_notification_id', 'client_push_token_id'], 'client_push_deliveries_notif_token_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_push_deliveries');
        Schema::dropIfExists('client_push_tokens');
    }
};
