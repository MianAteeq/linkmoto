<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            $table->unsignedTinyInteger('subscription_collection_day')->nullable();
            $table->dateTime('subscription_collection_consent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            $table->dropColumn(['subscription_collection_day', 'subscription_collection_consent_at']);
        });
    }
};
