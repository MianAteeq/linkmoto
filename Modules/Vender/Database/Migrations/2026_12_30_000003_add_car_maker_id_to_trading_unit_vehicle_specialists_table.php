<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('trading_unit_vehicle_specialists')) {
            if (!Schema::hasColumn('trading_unit_vehicle_specialists', 'car_maker_id')) {
                Schema::table('trading_unit_vehicle_specialists', function (Blueprint $table) {
                    $table->unsignedBigInteger('car_maker_id')->nullable()->after('vehicle_specialist_id');
                });
            }

            // Ensure vehicle_specialist_id is nullable so rows can reference car_maker_id alone
            if (Schema::hasColumn('trading_unit_vehicle_specialists', 'vehicle_specialist_id')) {
                DB::statement('ALTER TABLE `trading_unit_vehicle_specialists` MODIFY `vehicle_specialist_id` BIGINT UNSIGNED NULL');
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('trading_unit_vehicle_specialists') && Schema::hasColumn('trading_unit_vehicle_specialists', 'car_maker_id')) {
            Schema::table('trading_unit_vehicle_specialists', function (Blueprint $table) {
                $table->dropColumn('car_maker_id');
            });
        }
    }
};
