<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            $table->string('commercial_setup_intent_id')->nullable();
            $table->timestamp('commercial_card_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            $table->dropColumn(['commercial_setup_intent_id', 'commercial_card_verified_at']);
        });
    }
};
