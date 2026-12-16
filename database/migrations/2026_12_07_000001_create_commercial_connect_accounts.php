<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_stripe_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('business_id')->unique();
            $table->foreign('business_id')->references('id')->on('users')->restrictOnDelete();
            $table->uuid('creation_reference')->unique();
            $table->string('stripe_account_id')->nullable()->unique();
            $table->char('country', 2);
            $table->char('currency', 3)->default('GBP');
            $table->boolean('details_submitted')->default(false);
            $table->boolean('charges_enabled')->default(false);
            $table->boolean('payouts_enabled')->default(false);
            $table->string('onboarding_status')->default('onboarding_pending');
            $table->json('capabilities')->nullable();
            $table->json('requirements_due')->nullable();
            $table->string('disabled_reason')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });
        Schema::create('commercial_connect_events', function (Blueprint $table) {
            $table->string('stripe_event_id')->primary();
            $table->string('type');
            $table->string('stripe_account_id')->nullable();
            $table->timestamp('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_connect_events');
        Schema::dropIfExists('business_stripe_accounts');
    }
};
