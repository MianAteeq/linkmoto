<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices') && !Schema::hasColumn('invoices', 'bank_transfer_detail')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->string('bank_transfer_detail')->nullable()->after('company');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'bank_transfer_detail')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('bank_transfer_detail');
            });
        }
    }
};
