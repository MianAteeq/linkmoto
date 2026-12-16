<?php

namespace Modules\Admin\Http\Controllers\Admin;

use App\Services\Commercial\Founding50EligibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class Founding50Controller
{
    public function openTestAwards(Request $request)
    {
        abort_unless(config('commercial_billing.mode') === 'test', 404);
        $request->validate(['confirm_test_awards' => ['accepted']]);
        DB::transaction(function () {
            $programme = $this->programme()->lockForUpdate()->first();
            abort_unless($programme?->status === 'draft', 409);
            $policy = DB::table('discount_programme_versions')->where('programme_id', $programme->id)->latest('version')->first();
            abort_unless($policy?->qualification_starts_at && $policy?->qualification_ends_at && $policy?->discount_effective_at, 409);
            $this->programme()->update(['status' => 'accepting', 'updated_at' => now('UTC')]);
        }, 3);

        return redirect()->route('admin.founding50.show')->with('success', 'Test Founding awards enabled.');
    }

    public function show()
    {
        $programme = $this->programme()->first();
        abort_unless($programme, 404);
        $policy = DB::table('discount_programme_versions')->where('programme_id', $programme->id)
            ->orderByDesc('version')->first();

        return view('admin::admin.package.founding50', compact('programme', 'policy'));
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'beta_start' => ['required', 'date_format:Y-m-d'],
            'beta_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:beta_start'],
            'activation' => ['required', 'date_format:Y-m-d', 'after:beta_end'],
            'rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'max_members' => ['required', 'integer', 'min:1', 'max:100000'],
            'retention_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($data) {
            $programme = $this->programme()->lockForUpdate()->first();
            abort_unless($programme, 404);
            // Settings stay editable in every status: each save snapshots a new immutable policy
            // version. Businesses already awarded keep the rate and terms of the version they were
            // awarded under; the new version governs future awards only.
            $this->snapshotVersion((int) $programme->id, $data['reason'], [
                'rate_bps' => (int) round(((float) $data['rate_percent']) * 100),
                'retention_days' => (int) $data['retention_days'],
                'maximum_original_awards' => (int) $data['max_members'],
                'qualification_starts_at' => CarbonImmutable::parse($data['beta_start'], 'Europe/London')->utc(),
                'qualification_ends_at' => CarbonImmutable::parse($data['beta_end'], 'Europe/London')->addDay()->utc(),
                'discount_effective_at' => CarbonImmutable::parse($data['activation'], 'Europe/London')->utc(),
            ]);
        }, 3);

        return redirect()->route('admin.founding50.show')->with('success', 'Founding settings saved as a new policy version.');
    }

    /** Stop new awards immediately. Awarded memberships keep their discount. */
    public function stop(Request $request)
    {
        $data = $request->validate([
            'confirm_stop' => ['accepted'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($data) {
            $programme = $this->programme()->lockForUpdate()->first();
            abort_unless($programme?->status === 'accepting', 409);
            $this->programme()->update(['status' => 'paused', 'updated_at' => now('UTC')]);
            $this->snapshotVersion((int) $programme->id, 'Programme stopped: ' . $data['reason']);
        }, 3);

        return redirect()->route('admin.founding50.show')
            ->with('success', 'Founding awards stopped. Existing members keep their discount.');
    }

    public function resume(Request $request)
    {
        abort_unless(config('commercial_billing.mode') === 'test', 404);
        $data = $request->validate([
            'confirm_resume' => ['accepted'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($data) {
            $programme = $this->programme()->lockForUpdate()->first();
            abort_unless($programme?->status === 'paused', 409);
            $this->programme()->update(['status' => 'accepting', 'updated_at' => now('UTC')]);
            $this->snapshotVersion((int) $programme->id, 'Programme resumed: ' . $data['reason']);
        }, 3);

        return redirect()->route('admin.founding50.show')->with('success', 'Founding awards resumed.');
    }

    /** Append an immutable policy snapshot; stop/resume decisions are audited like edits. */
    private function snapshotVersion(int $programmeId, string $reason, array $overrides = []): int
    {
        $previous = DB::table('discount_programme_versions')->where('programme_id', $programmeId)
            ->orderByDesc('version')->first();
        abort_unless($previous, 409);
        $version = (int) $previous->version + 1;

        DB::table('discount_programme_versions')->insert(array_merge([
            'programme_id' => $programmeId,
            'version' => $version,
            'rate_bps' => $previous->rate_bps,
            'retention_days' => $previous->retention_days,
            'maximum_original_awards' => $previous->maximum_original_awards,
            'qualification_starts_at' => $previous->qualification_starts_at,
            'qualification_ends_at' => $previous->qualification_ends_at,
            'discount_effective_at' => $previous->discount_effective_at,
            'eligible_charge_types' => $previous->eligible_charge_types,
            'policy' => $previous->policy,
            'created_by' => auth('admin')->id(),
            'reason' => $reason,
            'created_at' => now('UTC'),
        ], $overrides));

        return $version;
    }

    private function programme(): \Illuminate\Database\Query\Builder
    {
        return DB::table('discount_programmes')->where('code', Founding50EligibilityService::CODE);
    }
}
