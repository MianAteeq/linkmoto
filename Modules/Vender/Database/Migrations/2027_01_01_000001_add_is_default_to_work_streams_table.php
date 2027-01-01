<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasColumn('work_streams', 'is_default')) {
            Schema::table('work_streams', function (Blueprint $table) {
                $table->boolean('is_default')->default(false)->after('status');
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('work_streams', 'is_default')) {
            Schema::table('work_streams', function (Blueprint $table) {
                $table->dropColumn('is_default');
            });
        }
    }
};
