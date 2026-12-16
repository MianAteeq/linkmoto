<?php

namespace App\Services\Commercial;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PromotionalDiscountService
{
    public const CHARGES = ['base_subscription', 'additional_trade_unit', 'subscription_proration'];

    public function __construct(private EntitlementService $entitlements)
    {
    }

    public function create(array $data, int $adminId): void
    {
        DB::transaction(function () use ($data, $adminId) {
            $programme = DB::table('discount_programmes')->insertGetId([
                'code' => $data['code'], 'name' => $data['name'], 'status' => 'redeemable',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            DB::table('discount_programme_versions')->insert([
                'programme_id' => $programme, 'version' => 1, 'rate_bps' => $data['percentage'] * 100,
                'qualification_ends_at' => $data['expires_on']
                    ? CarbonImmutable::parse($data['expires_on'], 'Europe/London')->addDay()->utc() : null,
                'maximum_original_awards' => $data['max_redemptions'],
                'eligible_charge_types' => json_encode(self::CHARGES, JSON_THROW_ON_ERROR),
                'policy' => json_encode([
                    'months' => $data['months'], 'plan_ids' => $data['plan_ids'], 'business_id' => $data['business_id'],
                ], JSON_THROW_ON_ERROR),
                'created_by' => $adminId, 'reason' => $data['reason'], 'created_at' => now('UTC'),
            ]);
        }, 3);
    }

    /**
     * Builds a unique lowercase code from the promotion name so an admin never has to invent
     * one. Codes stay in the table because the self-serve billing redemption path is code-based.
     */
    public function generateCode(string $name): string
    {
        $base = rtrim(Str::slug($name), '-');
        $base = $base === '' ? 'promo' : Str::limit($base, 52, '');
        $short = strlen($base) < 3;
        $code = $short ? $base . '-' . strtolower(Str::random(3)) : $base;
        while (DB::table('discount_programmes')->where('code', $code)->exists()) {
            $code = $base . '-' . strtolower(Str::random($short ? 3 : 4));
        }

        return $code;
    }

    /**
     * Edit a promotion. Programme versions are immutable snapshots, so this appends a new one:
     * businesses that already redeemed keep the rate and terms stored on their entitlement row
     * (BusinessDiscounts::quote() joins d.programme_version_id), and the new terms govern
     * future assignments only.
     */
    public function update(int $programmeId, array $data, int $adminId): int
    {
        return DB::transaction(function () use ($programmeId, $data, $adminId) {
            $programme = DB::table('discount_programmes')->where('id', $programmeId)
                ->where('code', '<>', Founding50EligibilityService::CODE)->lockForUpdate()->first();
            abort_unless($programme, 404);
            $previous = DB::table('discount_programme_versions')->where('programme_id', $programme->id)
                ->latest('version')->first();
            abort_unless($previous, 409);
            $version = (int) $previous->version + 1;

            DB::table('discount_programme_versions')->insert([
                'programme_id' => $programme->id, 'version' => $version, 'rate_bps' => $data['percentage'] * 100,
                'qualification_ends_at' => $data['expires_on']
                    ? CarbonImmutable::parse($data['expires_on'], 'Europe/London')->addDay()->utc() : null,
                'maximum_original_awards' => $data['max_redemptions'],
                'eligible_charge_types' => $previous->eligible_charge_types,
                'policy' => json_encode([
                    'months' => $data['months'], 'plan_ids' => $data['plan_ids'], 'business_id' => $data['business_id'],
                ], JSON_THROW_ON_ERROR),
                'created_by' => $adminId, 'reason' => $data['reason'], 'created_at' => now('UTC'),
            ]);
            if ($data['name'] !== $programme->name) {
                DB::table('discount_programmes')->where('id', $programme->id)
                    ->update(['name' => $data['name'], 'updated_at' => now('UTC')]);
            }

            return $version;
        }, 3);
    }

    public function redeem(User $owner, string $code, ?int $assignedBy = null, ?string $reason = null): void
    {
        $this->resolve($owner, function () use ($code) {
            return DB::table('discount_programmes')->where('code', strtolower(trim($code)))
                ->where('code', '<>', Founding50EligibilityService::CODE)->lockForUpdate()->first();
        }, 'This promotion code is not recognised or is no longer available.', 'promo_code', $assignedBy, $reason);
    }

    /** Admin assignment: the promotion is picked from the catalogue, so no code is involved. */
    public function assignToBusiness(User $owner, int $programmeId, ?int $assignedBy = null, ?string $reason = null): void
    {
        $this->resolve($owner, function () use ($programmeId) {
            return DB::table('discount_programmes')->where('id', $programmeId)
                ->where('code', '<>', Founding50EligibilityService::CODE)->lockForUpdate()->first();
        }, 'Choose the promotion you want to assign.', 'programme_id', $assignedBy, $reason);
    }

    private function resolve(User $owner, callable $lookup, string $missingMessage, string $field, ?int $assignedBy, ?string $reason): void
    {
        abort_unless((int) $owner->vender_id === 0 && $owner->application_status === 'ACCEPTED', 403);

        DB::transaction(function () use ($owner, $lookup, $missingMessage, $field, $assignedBy, $reason) {
            $programme = $lookup();
            if (!$programme || $programme->status !== 'redeemable') {
                $this->invalid($missingMessage, $field);
            }
            $this->grant($owner, $programme, $assignedBy, $reason, $field);
        }, 3);
    }

    private function grant(User $owner, object $programme, ?int $assignedBy, ?string $reason, string $field): void
    {
        $now = CarbonImmutable::now('UTC');
        if (DB::table('business_discounts')->where('programme_id', $programme->id)
            ->where('business_id', $owner->id)->exists()) {
            return;
        }

        $version = DB::table('discount_programme_versions')->where('programme_id', $programme->id)
            ->latest('version')->first();
        $policy = json_decode($version->policy, true, flags: JSON_THROW_ON_ERROR);
        $subscription = $this->entitlements->currentSubscription($owner->id);
        // Each gate reports its own reason so the admin/business knows exactly what blocked the redemption.
        if ($version->qualification_ends_at && $now->gte($endsAt = CarbonImmutable::parse($version->qualification_ends_at, 'UTC'))) {
            $this->invalid('This promotion expired on ' . $endsAt->setTimezone('Europe/London')->subDay()->format('j M Y') . ' and can no longer be redeemed.', $field);
        }
        if ($version->maximum_original_awards !== null && $programme->original_awards >= $version->maximum_original_awards) {
            $this->invalid('This promotion has reached its redemption limit.', $field);
        }
        if ($policy['business_id'] && (int) $policy['business_id'] !== (int) $owner->id) {
            $reservedFor = DB::table('vendor_profiles')->where('vender_id', (int) $policy['business_id'])->value('company_name');
            $this->invalid('This promotion is reserved for ' . ($reservedFor ?: 'another business') . ' (#' . (int) $policy['business_id'] . ') and cannot be applied to this business.', $field);
        }
        if ($policy['plan_ids'] && !$assignedBy && !in_array((int) $subscription?->plan_id, $policy['plan_ids'], true)) {
            $this->invalid('This promotion is not available on your current plan.', $field);
        }

        $id = DB::table('business_discounts')->insertGetId([
            'programme_id' => $programme->id, 'programme_version_id' => $version->id,
            'business_id' => $owner->id, 'rate_bps' => $version->rate_bps, 'status' => 'active',
            // An admin assignment is an explicit grant, so pricing must skip the plan allow-list too.
            'plan_restriction_waived' => $assignedBy !== null,
            'effective_from' => $now, 'effective_until' => $policy['months'] ? $now->addMonthsNoOverflow($policy['months']) : null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('discount_programmes')->where('id', $programme->id)->increment('original_awards');
        $this->event($id, $assignedBy ? 'assigned' : 'redeemed', null, 'active', $assignedBy ?: $owner->id, $reason);
    }

    public function revoke(int $id, int $adminId, string $reason): void
    {
        DB::transaction(function () use ($id, $adminId, $reason) {
            $discount = DB::table('business_discounts as discount')
                ->join('discount_programmes as programme', 'programme.id', '=', 'discount.programme_id')
                ->where('programme.code', '<>', Founding50EligibilityService::CODE)->where('discount.id', $id)
                ->select('discount.*')->lockForUpdate()->first();
            abort_unless($discount, 404);
            if ($discount->status === 'active') {
                $now = CarbonImmutable::now('UTC');
                $expires = $discount->effective_until ? CarbonImmutable::parse($discount->effective_until, 'UTC') : $now;
                DB::table('business_discounts')->where('id', $id)->update([
                    'status' => 'revoked', 'effective_until' => $expires->isBefore($now) ? $expires : $now, 'updated_at' => $now,
                ]);
                $this->event($id, 'revoked', 'active', 'revoked', $adminId, $reason);
            }
        }, 3);
    }

    private function event(int $id, string $type, ?string $before, string $after, int $actor, ?string $reason): void
    {
        DB::table('discount_events')->insert([
            'business_discount_id' => $id, 'operation_reference' => 'promo:' . $id . ':' . $type,
            'event_type' => $type, 'previous_status' => $before, 'new_status' => $after,
            'performed_by' => $actor, 'metadata' => json_encode(['reason' => $reason], JSON_THROW_ON_ERROR),
            'created_at' => now('UTC'),
        ]);
    }

    private function invalid(string $message, string $field = 'promo_code'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
