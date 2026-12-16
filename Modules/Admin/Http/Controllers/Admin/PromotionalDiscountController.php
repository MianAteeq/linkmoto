<?php

namespace Modules\Admin\Http\Controllers\Admin;

use App\Models\Commercial\SubscriptionPlan;
use App\Models\User;
use App\Services\Commercial\Founding50EligibilityService;
use App\Services\Commercial\PromotionalDiscountService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PromotionalDiscountController
{
    public function index(Request $request)
    {
        $canManage = config('commercial_billing.mode') === 'test';
        $now = CarbonImmutable::now('UTC');

        // Catalogue read model: each redeemable programme carries its current policy terms and
        // live usage so the page can show caps, expiry and restrictions without extra queries in view.
        $programmes = DB::table('discount_programmes')->where('status', 'redeemable')->orderBy('name')->get()
            ->map(function ($programme) use ($now) {
                $version = DB::table('discount_programme_versions')->where('programme_id', $programme->id)
                    ->latest('version')->first();
                $policy = json_decode($version->policy ?? '{}', true) ?: [];
                $cap = $version->maximum_original_awards !== null ? (int) $version->maximum_original_awards : null;
                $expiresAt = $version->qualification_ends_at
                    ? CarbonImmutable::parse($version->qualification_ends_at, 'UTC') : null;
                $programme->rate_bps = (int) $version->rate_bps;
                $programme->cap = $cap;
                $programme->used = (int) $programme->original_awards;
                $programme->months = $policy['months'] ?? null;
                $programme->plan_ids = $policy['plan_ids'] ?? [];
                $programme->restricted_business_id = $policy['business_id'] ?? null;
                $programme->expires_at = $expiresAt;
                $programme->expired = $expiresAt !== null && $now->gte($expiresAt);
                $programme->full = $cap !== null && $programme->used >= $cap;
                $programme->active_redemptions = DB::table('business_discounts')
                    ->where('programme_id', $programme->id)->where('status', 'active')->count();

                return $programme;
            });

        $plans = SubscriptionPlan::orderBy('name')->get(['id', 'name']);
        $businesses = User::query()->where('users.vender_id', 0)->where('users.application_status', 'ACCEPTED')
            ->leftJoin('vendor_profiles', 'vendor_profiles.vender_id', '=', 'users.id')
            ->orderBy('vendor_profiles.company_name')
            ->get(['users.id', 'vendor_profiles.company_name']);

        $redemptions = fn () => DB::table('business_discounts as d')
            ->join('discount_programmes as p', 'p.id', '=', 'd.programme_id')
            ->where('p.code', '<>', Founding50EligibilityService::CODE);
        $stats = [
            'programmes' => $programmes->count(),
            'redemptions' => $redemptions()->count(),
            'active' => $redemptions()->where('d.status', 'active')->count(),
            'revoked' => $redemptions()->where('d.status', 'revoked')->count(),
        ];

        $query = $redemptions()
            ->leftJoin('vendor_profiles as vp', 'vp.vender_id', '=', 'd.business_id');
        $status = (string) $request->query('status', '');
        if (in_array($status, ['active', 'revoked', 'awarded_pending_post_beta', 'cancellation_grace_period', 'permanently_forfeited'], true)) {
            $query->where('d.status', $status);
        }
        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $query->where(fn ($where) => $where->where('p.code', 'like', $like)
                ->orWhere('p.name', 'like', $like)
                ->orWhere('vp.company_name', 'like', $like)
                ->orWhere('d.business_id', 'like', $like));
        }
        $assignments = $query->latest('d.id')
            ->paginate(15, ['d.*', 'p.code', 'p.name as programme_name', 'vp.company_name'])
            ->appends($request->query());

        return view('admin::admin.package.promotions', compact(
            'programmes', 'plans', 'assignments', 'businesses', 'stats', 'canManage', 'status', 'q'
        ));
    }

    public function store(Request $request, PromotionalDiscountService $discounts)
    {
        abort_unless(config('commercial_billing.mode') === 'test', 404);
        $request->merge(['code' => strtolower(trim((string) $request->input('code', '')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'regex:/^[a-z0-9][a-z0-9_-]{2,63}$/', 'unique:discount_programmes,code'],
            'percentage' => ['required', 'integer', 'between:1,100'],
            'months' => ['nullable', 'integer', 'between:1,120'],
            'max_redemptions' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'plan_ids' => ['nullable', 'array'],
            'plan_ids.*' => ['integer', 'distinct', 'exists:commercial_subscription_plans,id'],
            'business_id' => ['nullable', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        if (!empty($data['business_id'])) {
            User::whereKey($data['business_id'])->where('vender_id', 0)->where('application_status', 'ACCEPTED')->firstOrFail();
        }
        $discounts->create([
            ...$data,
            // The code is an internal redemption handle; leaving it blank generates one so an
            // admin only ever names the promotion and assigns it to a business. Must follow the
            // spread, otherwise the empty submitted value overwrites the generated code.
            'code' => ($data['code'] ?? '') !== '' ? $data['code'] : $discounts->generateCode($data['name']),
            'months' => isset($data['months']) ? (int) $data['months'] : null,
            'plan_ids' => array_map('intval', $data['plan_ids'] ?? []),
        ] + ['max_redemptions' => null, 'expires_on' => null, 'business_id' => null], (int) auth('admin')->id());

        return back()->with('success', 'Promotion created.');
    }

    public function update(Request $request, int $id, PromotionalDiscountService $discounts)
    {
        abort_unless(config('commercial_billing.mode') === 'test', 404);
        $data = $request->validate([
            "edit.$id" => ['required', 'array'],
            "edit.$id.name" => ['required', 'string', 'max:255'],
            "edit.$id.percentage" => ['required', 'integer', 'between:1,100'],
            "edit.$id.months" => ['nullable', 'integer', 'between:1,120'],
            "edit.$id.max_redemptions" => ['nullable', 'integer', 'min:1', 'max:1000000'],
            "edit.$id.expires_on" => ['nullable', 'date_format:Y-m-d'],
            "edit.$id.plan_ids" => ['nullable', 'array'],
            "edit.$id.plan_ids.*" => ['integer', 'distinct', 'exists:commercial_subscription_plans,id'],
            "edit.$id.business_id" => ['nullable', 'integer', 'exists:users,id'],
            "edit.$id.reason" => ['required', 'string', 'max:2000'],
        ]);
        $edit = $data['edit'][$id];
        if (!empty($edit['business_id'])) {
            User::whereKey($edit['business_id'])->where('vender_id', 0)->where('application_status', 'ACCEPTED')->firstOrFail();
        }
        $version = $discounts->update($id, [
            'name' => $edit['name'],
            'percentage' => (int) $edit['percentage'],
            'months' => isset($edit['months']) && $edit['months'] !== null ? (int) $edit['months'] : null,
            'max_redemptions' => isset($edit['max_redemptions']) && $edit['max_redemptions'] !== null ? (int) $edit['max_redemptions'] : null,
            'expires_on' => $edit['expires_on'] ?? null,
            'plan_ids' => array_map('intval', $edit['plan_ids'] ?? []),
            'business_id' => isset($edit['business_id']) && $edit['business_id'] !== null ? (int) $edit['business_id'] : null,
            'reason' => $edit['reason'],
        ], (int) auth('admin')->id());

        return back()->with('success', "Promotion saved as policy version {$version}. New terms apply to future assignments; businesses that already redeemed keep their rate.");
    }

    public function assign(Request $request, PromotionalDiscountService $discounts)
    {
        abort_unless(config('commercial_billing.mode') === 'test', 404);
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:users,id'],
            'programme_id' => ['required', 'integer', 'exists:discount_programmes,id'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);
        $discounts->assignToBusiness(User::findOrFail($data['business_id']), (int) $data['programme_id'], (int) auth('admin')->id(), $data['reason']);

        return back()->with('success', 'Promotion assigned.');
    }

    public function revoke(Request $request, int $id, PromotionalDiscountService $discounts)
    {
        abort_unless(config('commercial_billing.mode') === 'test', 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $discounts->revoke($id, (int) auth('admin')->id(), $data['reason']);

        return back()->with('success', 'Promotion revoked.');
    }
}
