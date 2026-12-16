<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Commercial\EntitlementService;
use App\Services\Commercial\StripeConnect;
use Illuminate\Console\Command;
use Modules\Vender\Entities\TradingUnit;

class ReportStripeConnectEligibility extends Command
{
    protected $signature = 'commercial:report-connect {--business= : Limit to a Business ID}';
    protected $description = 'Review existing Businesses for Connect without creating Stripe accounts';

    public function handle(StripeConnect $connect, EntitlementService $entitlements): int
    {
        $rows = [];
        User::where('vender_id', 0)->when($this->option('business'), fn ($query, $id) => $query->whereKey($id))
            ->eachById(function (User $user) use ($connect, $entitlements, &$rows) {
                $subscription = $entitlements->currentSubscription($user->id);
                $account = $connect->account($user);
                $rows[] = [
                    $user->id, $subscription?->plan?->name ?? 'None',
                    $entitlements->hasProduct($user->id, 'operations') ? 'Yes' : 'No',
                    $entitlements->hasProduct($user->id, 'hub_connect') ? 'Yes' : 'No',
                    TradingUnit::where('vender_id', $user->id)->count(),
                    $account?->onboarding_status ?? 'Not connected',
                    !$connect->eligible($user) ? 'Check approval and plan' : ($account?->stripe_account_id ? 'Review Stripe status' : 'Owner onboarding required'),
                ];
            });
        $this->table(['Business', 'Plan', 'Operations', 'Hub Connect', 'Trade Units', 'Connect status', 'Action'], $rows);
        return self::SUCCESS;
    }
}
