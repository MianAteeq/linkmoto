<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            $table->foreignId('requested_commercial_plan_id')->nullable()
                ->constrained('commercial_subscription_plans')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requested_commercial_plan_id');
        });
    }
};
