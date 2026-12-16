<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The wiped database was rebuilt from migrations, but bank_accounts originally gained
 * status / is_payout / proof_name outside the migration log. The vendor dashboard
 * (accountVerfied()), the payout screens and the admin bank verification all read or
 * write them, so restore them idempotently.
 */
return new class extends Migration
{
    public function up()
    {
        $columns = [
            'proof_name' => fn (Blueprint $table) => $table->string('proof_name')->nullable()->after('proof'),
            'status' => fn (Blueprint $table) => $table->string('status')->nullable()->default('Pending')->after('proof_name'),
            'is_payout' => fn (Blueprint $table) => $table->integer('is_payout')->default(0)->after('status'),
        ];
        $missing = array_filter($columns, fn ($column) => !Schema::hasColumn('bank_accounts', $column), ARRAY_FILTER_USE_KEY);
        if ($missing) {
            Schema::table('bank_accounts', function (Blueprint $table) use ($missing) {
                foreach ($missing as $add) {
                    $add($table);
                }
            });
        }
    }

    public function down()
    {
        $present = array_values(array_filter(
            ['proof_name', 'status', 'is_payout'],
            fn ($column) => Schema::hasColumn('bank_accounts', $column)
        ));
        if ($present) {
            Schema::table('bank_accounts', function (Blueprint $table) use ($present) {
                $table->dropColumn($present);
            });
        }
    }
};