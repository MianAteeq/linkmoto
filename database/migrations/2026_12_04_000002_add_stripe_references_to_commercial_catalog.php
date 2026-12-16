<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_subscription_plans', function (Blueprint $table) {
            $table->string('stripe_product_id')->nullable()->unique();
        });
        Schema::table('commercial_plan_prices', function (Blueprint $table) {
            $table->string('stripe_price_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('commercial_plan_prices', function (Blueprint $table) {
            $table->dropUnique(['stripe_price_id']);
            $table->dropColumn('stripe_price_id');
        });
        Schema::table('commercial_subscription_plans', function (Blueprint $table) {
            $table->dropUnique(['stripe_product_id']);
            $table->dropColumn('stripe_product_id');
        });
    }
};
