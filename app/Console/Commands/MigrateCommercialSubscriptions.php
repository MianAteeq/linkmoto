<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MigrateCommercialSubscriptions extends Command
{
    protected $signature = 'commercial:review-legacy';

    protected $description = 'Report legacy package assignments for commercial migration review';

    public function handle(): int
    {
        if (!Schema::hasColumns('package_subscriptions', ['vender_id', 'plan_id', 'is_active'])) {
            $this->error('The legacy subscription schema is missing expected columns.');
            return self::FAILURE;
        }

        $groups = DB::table('package_subscriptions as subscription')
            ->leftJoin('packages as package', 'package.id', '=', 'subscription.plan_id')
            ->leftJoin('users as business', 'business.id', '=', 'subscription.vender_id')
            ->where('subscription.is_active', 1)
            ->select('subscription.plan_id', 'package.name')
            ->selectRaw('COUNT(*) AS subscription_count')
            ->selectRaw('COUNT(DISTINCT CASE WHEN business.vender_id = 0 THEN business.id END) AS business_count')
            ->groupBy('subscription.plan_id', 'package.name')
            ->orderBy('subscription.plan_id')
            ->get();

        $this->table(['Legacy package ID', 'Name', 'Active rows', 'Root businesses'], $groups->map(fn ($row) => [
            $row->plan_id ?? '(missing)', $row->name ?? '(missing)', $row->subscription_count, $row->business_count,
        ])->all());

        return self::SUCCESS;
    }
}
