<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('commercial_scheduled_collections', function (Blueprint $table) {
            $table->unsignedInteger('additional_trade_units')->default(0);
            $table->unsignedBigInteger('trade_unit_price_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('commercial_scheduled_collections', function (Blueprint $table) {
            $table->dropColumn(['additional_trade_units', 'trade_unit_price_minor']);
        });
    }
};
