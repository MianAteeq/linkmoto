<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->foreignId('requested_price_id')->nullable();
            $table->foreign('requested_price_id', 'business_sub_requested_price_fk')
                ->references('id')->on('commercial_plan_prices')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('business_subscriptions', function (Blueprint $table) {
            $table->dropForeign('business_sub_requested_price_fk');
            $table->dropColumn('requested_price_id');
        });
    }
};
