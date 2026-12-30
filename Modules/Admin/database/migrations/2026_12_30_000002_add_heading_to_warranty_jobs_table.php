<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warranty_jobs') && !Schema::hasColumn('warranty_jobs', 'heading')) {
            Schema::table('warranty_jobs', function (Blueprint $table) {
                $table->string('heading')->nullable()->after('name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('warranty_jobs') && Schema::hasColumn('warranty_jobs', 'heading')) {
            Schema::table('warranty_jobs', function (Blueprint $table) {
                $table->dropColumn('heading');
            });
        }
    }
};
