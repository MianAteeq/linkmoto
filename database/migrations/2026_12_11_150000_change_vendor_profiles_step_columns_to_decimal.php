<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The wizard stores fractional steps (9.1 = terms beta, 9.2 = subscription
// terms) in vendor_profiles.step / edit_step, but the create migration declared
// both as integer, so MySQL truncated 9.1/9.2 to 9 and the register-portal
// dispatcher re-rendered the privacy screen instead of advancing. Widen both
// columns to DECIMAL(8,2). Raw ALTER is used because Laravel 9's ->change()
// would require doctrine/dbal; the SHOW COLUMNS guard keeps this idempotent.
return new class extends Migration
{
    public function up()
    {
        foreach (['step', 'edit_step'] as $column) {
            $type = DB::selectOne("SHOW COLUMNS FROM vendor_profiles WHERE Field = ?", [$column])->Type ?? '';
            if (stripos($type, 'int') === 0) {
                DB::statement("ALTER TABLE vendor_profiles MODIFY `{$column}` DECIMAL(8,2) NULL DEFAULT NULL");
            }
        }
    }

    public function down()
    {
        foreach (['step', 'edit_step'] as $column) {
            $type = DB::selectOne("SHOW COLUMNS FROM vendor_profiles WHERE Field = ?", [$column])->Type ?? '';
            if (stripos($type, 'decimal') === 0) {
                DB::statement("ALTER TABLE vendor_profiles MODIFY `{$column}` INT NULL DEFAULT NULL");
            }
        }
    }
};