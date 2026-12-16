<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessStripeAccount;
use App\Models\Commercial\SubscriptionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Vender\Entities\TradingUnit;

class Founding50EligibilityService
{
    public const CODE = 'founding_50';
    public const RATE_BPS = 3000;
    public const MAX_MEMBERS = 50;
    public const RETENTION_DAYS = 30;

    public function __construct(private EntitlementService $entitlements)
    {
    }

    /**
     * The Founding 50 rate that will genuinely be honoured for this Business and plan, or 0 when
     * there is no discount to show or apply. The checkout screens and the activation charge both
     * quote through here so the advertised amount is the amount Stripe is asked to collect.
     */
    public function rateBps(int $businessId, int $planId): int
    {
        if (!$this->stripeCanDiscount() || !$businessId || !$planId) {
            return 0;
        }
        $verdict = $this->evaluate($businessId, ['plan_id' => $planId, 'prospective' => true]);

        return in_array($verdict['reason'], [null, 'membership_exists'], true) ? (int) $verdict['rate_bps'] : 0;
    }

    /**
     * Stripe line discounts are only wired up for test mode, so a Business must never be shown or
     * charged a discount the gateway would not actually apply.
     */
    public function stripeCanDiscount(): bool
    {
        return config('commercial_billing.mode') === 'test'
            && (bool) config('commercial_billing.test_invoice_discounts');
    }

    /** Membership ceiling for the current policy version, matching the admin settings screen. */
    public function memberCap(?\stdClass $policy): int
    {
        return (int) ($policy->maximum_original_awards ?? 0) ?: self::MAX_MEMBERS;
    }

    /**
     * @param array{plan_id?: int, prospective?: bool} $context Prospective mode answers "would this
     *        Business qualify if it activated now", which is what the pre-approval checkout quote and
     *        the award made while an activation starts both need. Historical evaluation is unchanged.
     */
    public function evaluate(int $businessId, array $context = []): array
    {
        $prospective = (bool) ($context['prospective'] ?? false);
        $owner = User::query()->find($businessId);
        $subscription = $this->entitlements->currentSubscription($businessId);
        $plan = isset($context['plan_id'])
            ? SubscriptionPlan::query()->find((int) $context['plan_id'])
            : $subscription?->plan;
        $programme = Schema::hasTable('discount_programmes')
            ? DB::table('discount_programmes')->where('code', self::CODE)->first()
            : null;
        $membership = $programme ? DB::table('business_discounts')->where('programme_id', $programme->id)
            ->where('business_id', $businessId)->first() : null;
        $policy = $programme ? DB::table('discount_programme_versions')->where('programme_id', $programme->id)
            ->orderByDesc('version')->first() : null;
        $requirements = $this->setupRequirements($owner, $plan, $prospective);
        $activatedAt = $subscription?->activated_at ?: ($prospective ? CarbonImmutable::now('UTC')->toDateTimeString() : null);
        $activation = $activatedAt ? CarbonImmutable::parse($activatedAt, 'UTC') : null;
        $betaConfigured = $policy?->qualification_starts_at && $policy?->qualification_ends_at
            && $policy?->discount_effective_at;
        $activatedDuringBeta = $betaConfigured && $activation
            && $activation->gte(CarbonImmutable::parse($policy->qualification_starts_at, 'UTC'))
            && $activation->lt(CarbonImmutable::parse($policy->qualification_ends_at, 'UTC'));
        $reason = match (true) {
            !$programme => 'programme_missing',
            !$owner || (int) $owner->vender_id !== 0
                || (!$prospective && $owner->application_status !== 'ACCEPTED') => 'business_not_approved',
            $membership?->status === 'permanently_forfeited' => 'permanently_forfeited',
            $membership !== null => 'membership_exists',
            !$activatedAt => 'subscription_not_activated',
            !$plan || $requirements === null || !$this->planAllowed($plan, $policy) => 'plan_not_eligible',
            !$betaConfigured => 'programme_dates_unconfigured',
            !$activatedDuringBeta => 'activation_outside_beta',
            in_array(false, $requirements, true) => 'pending_setup',
            $programme->status !== 'accepting' => 'programme_closed',
            $this->memberCap($policy) - (int) $programme->original_awards <= 0 => 'programme_full',
            default => null,
        };

        return [
            'eligible' => $reason === null,
            'reason' => $reason,
            'plan' => $plan?->code,
            'rate_bps' => (int) ($membership->rate_bps ?? $policy->rate_bps ?? self::RATE_BPS),
            'activated_at' => $activatedAt,
            'requirements' => $requirements ?? [],
            'membership_number' => $membership?->membership_number,
            'membership_status' => $membership?->status,
            'qualified_at' => $membership?->qualified_at,
        ];
    }

    /** Mirrors BusinessDiscounts::quote(): an empty plan_ids policy covers every plan. */
    private function planAllowed(SubscriptionPlan $plan, ?\stdClass $policy): bool
    {
        $decoded = json_decode((string) ($policy->policy ?? ''), true);
        $ids = is_array($decoded) ? array_map('intval', (array) ($decoded['plan_ids'] ?? [])) : [];

        return !$ids || in_array((int) $plan->id, $ids, true);
    }

    /**
     * Setup evidence a Business must show to earn a membership. The seeded plans each set their own
     * bar; any other plan is judged on the baseline every Business must clear anyway, so publishing
     * a new plan does not require a code change before it can qualify for Founding 50.
     */
    private function setupRequirements(?User $owner, ?SubscriptionPlan $plan, bool $prospective = false): ?array
    {
        if (!$owner || !$plan) {
            return null;
        }
        $units = fn () => TradingUnit::query()->where('vender_id', $owner->id)->whereRaw("UPPER(status) = 'ACTIVE'");
        // A prospective verdict answers "would this Business qualify if it completed registration and
        // activated now": approval provisions the Main trading unit and the plan's products while the
        // subscription is still pending_activation, so live entitlements cannot serve as a bar here.
        // The programme-wide discount is not gated on post-activation merchandising (service menu, hub
        // publishing, Stripe Connect onboarding); those bars only apply to the historical,
        // event-sourced qualification path below.
        if ($prospective) {
            return ['business_details' => $this->businessDetails($owner)];
        }

        return match ($plan->code) {
            'essentials' => [
                'operations_workspace' => $this->entitlements->hasProduct($owner->id, 'operations') && $units()->exists(),
                'business_details' => $this->businessDetails($owner),
                'service_menu' => $units()->whereHas('job_types.job_type')->exists(),
            ],
            'discovery', 'classic' => ['hub_profile_published' => $this->hubProfilePublished($units())],
            'connected' => [
                'hub_profile_published' => $this->hubProfilePublished($units()),
                'stripe_connect_verified' => BusinessStripeAccount::where('business_id', $owner->id)
                    ->whereNotNull('stripe_account_id')->whereNotNull('last_synced_at')
                    ->where('details_submitted', true)->where('charges_enabled', true)
                    ->where('payouts_enabled', true)->where('onboarding_status', 'enabled')->exists(),
            ],
            default => [
                'business_details' => $this->businessDetails($owner),
                'operations_workspace' => $units()->exists(),
            ],
        };
    }

    private function businessDetails(?User $owner): bool
    {
        $profile = $owner?->profile;

        return filled($profile?->company_name) && filled($profile?->address_line_1)
            && filled($profile?->city) && filled($profile?->postcode);
    }

    private function hubProfilePublished($units): bool
    {
        return $units->whereHas('hub_setting',
            fn ($profile) => $profile->where('is_marketplace', true))->exists();
    }
}
