<?php

namespace App\Console\Commands;

use App\Services\Commercial\Founding50AllocationService;
use App\Services\Commercial\Founding50EligibilityService;
use App\Services\Commercial\Founding50MembershipLifecycle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProcessFounding50Memberships extends Command
{
    protected $signature = 'commercial:founding50-process';
    protected $description = 'Allocate verified test memberships and reconcile Founding 50 retention';

    public function handle(Founding50AllocationService $allocation, Founding50MembershipLifecycle $lifecycle): int
    {
        if (config('commercial_billing.mode') !== 'test' || !Schema::hasTable('founding50_qualifications')) {
            return self::SUCCESS;
        }

        $allocation->allocate();
        DB::table('business_discounts as d')->join('discount_programmes as p', 'p.id', '=', 'd.programme_id')
            ->where('p.code', Founding50EligibilityService::CODE)->where('d.status', '<>', 'permanently_forfeited')
            ->select(['d.id', 'd.business_id'])->chunkById(100, function ($memberships) use ($lifecycle) {
                foreach ($memberships as $membership) {
                    $lifecycle->reconcile($membership->business_id);
                }
            }, 'd.id', 'id');

        return self::SUCCESS;
    }
}
