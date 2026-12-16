<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessStripeAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stripe\Account;
use Stripe\StripeClient;

class StripeConnect
{
    public function __construct(private EntitlementService $entitlements)
    {
    }

    public function client(): StripeClient
    {
        $secret = (string) config('commercial_billing.secret');
        abort_unless(config('commercial_connect.enabled') && config('commercial_connect.mode') === 'test'
            && preg_match('/^(sk|rk)_test_/', $secret), 503, 'Stripe Connect is unavailable in this environment.');
        return new StripeClient(['api_key' => $secret, 'stripe_version' => config('commercial_billing.api_version')]);
    }

    public function eligible(User $owner): bool
    {
        return $this->eligibilityIssue($owner) === null;
    }

    public function eligibilityIssue(User $owner): ?string
    {
        if ((int) $owner->vender_id !== 0 || $owner->application_status !== 'ACCEPTED') {
            return 'Motonos must approve your Business before you can connect Stripe.';
        }

        $subscription = $this->entitlements->currentSubscription($owner->id);
        if (!$subscription) {
            return 'Your Business has no active or trialing subscription. Check your subscription status in Billing.';
        }
        $products = $this->entitlements->getAvailableProducts($owner->id);
        if (!in_array('operations', $products, true) || !in_array('hub_connect', $products, true)
            || !$this->entitlements->hasFeature($owner->id, 'operations.payments')) {
            return sprintf('The electronic payments add-on requires Operations payments and Hub Connect. Your current plan is %s.',
                $subscription->plan?->name ?? 'plan name unavailable');
        }

        return null;
    }

    public function account(User $owner): ?BusinessStripeAccount
    {
        return BusinessStripeAccount::where('business_id', $owner->id)->first();
    }

    public static function accountController(): array
    {
        return [
            'fees' => ['payer' => 'account'],
            'losses' => ['payments' => 'stripe'],
            'requirement_collection' => 'stripe',
            'stripe_dashboard' => ['type' => 'full'],
        ];
    }

    public function onboardingUrl(User $owner): string
    {
        abort_unless($this->eligible($owner), 403);
        $stripe = $this->client();
        $local = DB::transaction(function () use ($owner) {
            User::lockForUpdate()->findOrFail($owner->id);
            return BusinessStripeAccount::firstOrCreate(['business_id' => $owner->id], [
                'creation_reference' => (string) Str::uuid(),
                'country' => strtoupper(config('commercial_connect.country')),
                'currency' => 'GBP',
            ]);
        });
        if (!$local->stripe_account_id) {
            abort_unless($local->created_at->gt(now()->subHours(23)), 409, 'Motonos must reconcile this pending Stripe account before retrying.');
            $remote = $stripe->accounts->create([
                'country' => $local->country,
                'controller' => self::accountController(),
                'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]],
                'metadata' => ['motonos_business_id' => (string) $owner->id, 'motonos_connect_reference' => $local->creation_reference],
            ], ['idempotency_key' => 'motonos-connect-' . $local->creation_reference]);
            $local->update(['stripe_account_id' => $remote->id]);
            $this->storeStatus($local, $remote);
        }
        $link = $stripe->accountLinks->create([
            'account' => $local->stripe_account_id, 'type' => 'account_onboarding',
            'refresh_url' => route('vender.commercial.connect.show', ['resume' => 1]),
            'return_url' => route('vender.commercial.connect.show', ['returned' => 1]),
        ]);
        return $link->url;
    }

    public function refresh(BusinessStripeAccount $account): void
    {
        abort_unless($account->stripe_account_id, 409, 'Stripe account creation is pending.');
        DB::transaction(function () use ($account) {
            $record = BusinessStripeAccount::lockForUpdate()->findOrFail($account->id);
            $this->storeStatus($record, $this->client()->accounts->retrieve($record->stripe_account_id));
        });
    }

    private function storeStatus(BusinessStripeAccount $local, Account $remote): void
    {
        abort_unless($remote->id === $local->stripe_account_id
            && (string) ($remote->metadata->motonos_business_id ?? '') === (string) $local->business_id
            && ($remote->metadata->motonos_connect_reference ?? '') === $local->creation_reference, 409,
            'Connected account ownership could not be verified.');
        $due = $remote->requirements->currently_due ?? [];
        $reason = $remote->requirements->disabled_reason ?? null;
        $capabilities = [
            'card_payments' => $remote->capabilities->card_payments ?? 'inactive',
            'transfers' => $remote->capabilities->transfers ?? 'inactive',
        ];
        $charges = (bool) $remote->charges_enabled && $capabilities['card_payments'] === 'active';
        $local->update([
            'details_submitted' => (bool) $remote->details_submitted,
            'charges_enabled' => $charges, 'payouts_enabled' => (bool) $remote->payouts_enabled,
            'capabilities' => $capabilities, 'requirements_due' => $due, 'disabled_reason' => $reason,
            'onboarding_status' => self::status((bool) $remote->details_submitted, $charges, (bool) $remote->payouts_enabled, $due, $reason),
            'last_synced_at' => now(),
        ]);
        if ($local->onboarding_status === 'enabled') {
            app(Founding50AllocationService::class)->afterVerification((int) $local->business_id);
        }
    }

    public static function status(bool $submitted, bool $charges, bool $payouts, array $due, ?string $reason): string
    {
        return match (true) {
            $charges && $payouts && !$due && !$reason => 'enabled',
            !$submitted => 'onboarding_pending',
            (bool) $reason && $reason !== 'requirements.pending_verification' => 'restricted',
            default => 'verification_pending',
        };
    }
}
