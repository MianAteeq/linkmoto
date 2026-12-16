<?php

namespace App\Services\Commercial;

use App\Models\Commercial\BusinessSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Founding50AllocationService
{
    public function __construct(private Founding50EligibilityService $eligibility)
    {
    }

    public function afterVerification(int $businessId): void
    {
        if (config('commercial_billing.mode') !== 'test' || !Schema::hasTable('founding50_qualifications')) {
            return;
        }
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->recordCompletion($businessId));
            return;
        }
        $this->recordCompletion($businessId);
    }

    /** Record verified setup evidence at the originating backend event, not from a historical scan. */
    public function recordCompletion(int $businessId, array $context = []): void
    {
        DB::transaction(function () use ($businessId, $context) {
            $programme = $this->lockProgramme();
            if (!$programme || $programme->status !== 'accepting') {
                return;
            }

            $policy = DB::table('discount_programme_versions')->where('programme_id', $programme->id)->latest('version')->first();
            $observedAt = CarbonImmutable::now('UTC');
            if (!$policy?->qualification_starts_at || !$policy->qualification_ends_at
                || !$policy->discount_effective_at
                || $observedAt->lt(CarbonImmutable::parse($policy->qualification_starts_at, 'UTC'))
                || $observedAt->gte(CarbonImmutable::parse($policy->qualification_ends_at, 'UTC'))) {
                return;
            }

            $evidence = $this->eligibility->evaluate($businessId, $context);
            if ($evidence['eligible']) {
                DB::table('founding50_qualifications')->insertOrIgnore([
                    'business_id' => $businessId,
                    'programme_version_id' => $policy->id,
                    'completed_at' => $observedAt->format('Y-m-d H:i:s.u'),
                    'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
                ]);
            }
        }, 3);
    }

    /**
     * Award the membership while the Business is being approved so the very first charge can be
     * discounted. Qualification is recorded from the same prospective verdict the checkout screens
     * quoted, then the normal FIFO allocation writes the entitlement inside the shared 50-cap lock.
     */
    public function qualifyForActivation(BusinessSubscription $subscription): void
    {
        if (config('commercial_billing.mode') !== 'test' || !Schema::hasTable('founding50_qualifications')) {
            return;
        }
        DB::transaction(function () use ($subscription) {
            $this->recordCompletion((int) $subscription->business_id, [
                'plan_id' => (int) $subscription->plan_id, 'prospective' => true,
            ]);
            $this->allocate();
        }, 3);
    }

    public function allocate(): int
    {
        return DB::transaction(function () {
            $programme = $this->lockProgramme();
            if (!$programme || $programme->status !== 'accepting') {
                return 0;
            }
            $cap = $this->eligibility->memberCap(DB::table('discount_programme_versions')
                ->where('programme_id', $programme->id)->orderByDesc('version')->first());
            $awarded = (int) $programme->original_awards;
            $remaining = $cap - $awarded;
            if ($remaining <= 0) {
                return 0;
            }
            $qualified = DB::table('founding50_qualifications as qualification')
                ->join('discount_programme_versions as policy', 'policy.id', '=', 'qualification.programme_version_id')
                ->leftJoin('business_discounts as membership', fn ($join) => $join
                    ->on('membership.business_id', '=', 'qualification.business_id')
                    ->on('membership.programme_id', '=', 'policy.programme_id'))
                ->where('policy.programme_id', $programme->id)->whereNull('membership.id')
                ->orderBy('qualification.completed_at')->orderBy('qualification.business_id')->limit($remaining)
                ->get(['qualification.*', 'policy.discount_effective_at']);
            foreach ($qualified as $candidate) {
                // effective_from is second precision while completed_at keeps microseconds, so MySQL
                // rounds a sub-second qualification UP into the next second. Truncate here or an
                // entitlement awarded moments ago is invisible to a quote taken in the same second.
                $effectiveFrom = CarbonImmutable::parse($candidate->completed_at, 'UTC')->startOfSecond();
                $id = DB::table('business_discounts')->insertGetId([
                    'programme_id' => $programme->id, 'programme_version_id' => $candidate->programme_version_id,
                    'business_id' => $candidate->business_id, 'membership_number' => ++$awarded,
                    'rate_bps' => Founding50EligibilityService::RATE_BPS, 'status' => 'awarded_pending_post_beta',
                    // The discount applies immediately from qualification (during beta) and continues for life.
                    'qualified_at' => $effectiveFrom, 'effective_from' => $effectiveFrom,
                    'qualification_evidence' => $candidate->evidence, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                DB::table('discount_events')->insert([
                    'business_discount_id' => $id, 'operation_reference' => 'founding50-award:' . $candidate->business_id,
                    'event_type' => 'membership_awarded', 'new_status' => 'awarded_pending_post_beta', 'created_at' => now('UTC'),
                ]);
            }
            DB::table('discount_programmes')->where('id', $programme->id)->update(['original_awards' => $awarded]);

            return $qualified->count();
        }, 3);
    }

    private function lockProgramme(): ?\stdClass
    {
        return DB::table('discount_programmes')->where('code', Founding50EligibilityService::CODE)->lockForUpdate()->first();
    }
}
