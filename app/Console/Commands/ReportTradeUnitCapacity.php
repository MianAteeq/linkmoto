<?php

namespace App\Console\Commands;

use App\Models\Commercial\BusinessSubscription;
use App\Services\Commercial\TradeUnitCapacityService;
use Illuminate\Console\Command;

class ReportTradeUnitCapacity extends Command
{
    protected $signature = 'commercial:report-unit-capacity {--business= : Limit the report to one Business ID}';

    protected $description = 'Report Trade Unit capacity and required reconciliation without writing billing data';

    public function handle(TradeUnitCapacityService $capacity): int
    {
        $rows = [];
        BusinessSubscription::query()->with('plan')->where('product_area', 'motonos')
            ->whereIn('access_status', ['active', 'trialing', 'suspended'])
            ->when($this->option('business'), fn ($query, $business) => $query->where('business_id', $business))
            ->eachById(function (BusinessSubscription $subscription) use ($capacity, &$rows) {
                $summary = $capacity->summary($subscription);
                $decisions = [];
                if (!$summary['period']) {
                    $decisions[] = 'Reconcile opening capacity';
                }
                if (!$subscription->current_period_start || !$subscription->current_period_end) {
                    $decisions[] = 'Verify Stripe boundaries';
                }
                if ($summary['unit_price_minor'] === null) {
                    $decisions[] = 'Approve unit price';
                }
                $rows[] = [
                    $subscription->business_id, $subscription->plan?->name ?? 'Unknown',
                    $summary['active'], $summary['inactive'], $summary['peak'] ?? 'Unreconciled',
                    $subscription->current_period_start ?? 'Unknown', $subscription->current_period_end ?? 'Unknown',
                    $summary['unit_price_minor'] ?? 'Unconfigured', $subscription->stripe_subscription_item_id ? 'Base item recorded' : 'Unverified',
                    $decisions ? implode('; ', $decisions) : 'Check renewal reconciliation',
                ];
            });
        $this->table(['Business', 'Plan', 'Active', 'Inactive', 'Verified peak', 'Period start', 'Period end', 'Unit price (minor)', 'Local Stripe item evidence', 'Review'], $rows);
        $this->info('Read-only report. Reconcile Stripe invoice and item history before approving opening capacity.');

        return self::SUCCESS;
    }
}
