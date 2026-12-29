<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deposits')) {
            Schema::table('deposits', function (Blueprint $table) {
                if (!Schema::hasColumn('deposits', 'deposit_type')) {
                    $table->string('deposit_type', 20)->nullable()->after('booking_id');
                }
                if (!Schema::hasColumn('deposits', 'status')) {
                    $table->string('status', 50)->nullable()->after('payment_method');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('deposits')) {
            Schema::table('deposits', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    Schema::hasColumn('deposits', 'deposit_type') ? 'deposit_type' : null,
                    Schema::hasColumn('deposits', 'status') ? 'status' : null,
                ]));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
