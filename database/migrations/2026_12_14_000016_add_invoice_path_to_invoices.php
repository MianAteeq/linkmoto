<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices') && !Schema::hasColumn('invoices', 'invoice_path')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->text('invoice_path')->nullable()->after('bank_transfer_detail');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'invoice_path')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('invoice_path');
            });
        }
    }
};
