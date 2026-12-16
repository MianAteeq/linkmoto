<?php

namespace Modules\Admin\Http\Controllers\Admin;

use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\Product;
use App\Models\Commercial\SubscriptionPlan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Carbon;
use Stripe\StripeClient;

class CommercialPlanController
{
    private const PRICES = [
        'beta_base' => ['beta', 'base'],
        'beta_unit' => ['beta', 'additional_trade_unit'],
        'standard_base' => ['standard', 'base'],
        'standard_unit' => ['standard', 'additional_trade_unit'],
    ];

    public function show(SubscriptionPlan $plan)
    {
        return view('admin::admin.package.commercial-detail', [
            'plan' => $plan->load(['products.features', 'prices']),
            'changeRequests' => BusinessSubscription::query()
                ->join('users', 'users.id', '=', 'business_subscriptions.business_id')
                ->where('requested_plan_id', $plan->id)
                ->whereIn('access_status', ['active', 'trialing'])
                ->where('cancel_at_period_end', false)
                ->orderByDesc('plan_change_requested_at')
                ->get(['users.name as business_name', 'business_subscriptions.business_id', 'plan_change_requested_at']),
        ]);
    }

    public function form(?SubscriptionPlan $plan = null)
    {
        $plan = $plan?->exists ? $plan : new SubscriptionPlan();
        $prices = [];
        foreach (self::PRICES as $field => [$phase, $type]) {
            $price = $plan->exists ? $this->latestPrice($plan, $phase, $type) : null;
            $prices[$field] = $price ? sprintf('%d.%02d', intdiv($price->amount_minor, 100), $price->amount_minor % 100) : null;
        }
        return view('admin::admin.package.commercial-form', [
            'plan' => $plan,
            'prices' => $prices,
            'products' => Product::with(['features' => fn ($query) => $query->where('active', true)->orderBy('name')])
                ->orderBy('display_order')->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request)
    {
        return $this->save($request, new SubscriptionPlan());
    }

    public function update(Request $request, SubscriptionPlan $plan)
    {
        return $this->save($request, $plan);
    }

    private function save(Request $request, SubscriptionPlan $plan)
    {
        $moneyRules = array_fill_keys(array_keys(self::PRICES), ['present', 'nullable', 'regex:/^\d{1,6}(?:\.\d{1,2})?$/']);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('commercial_subscription_plans')->ignore($plan->id)],
            'code' => ['required', 'regex:/^[a-z][a-z0-9_]*$/', 'max:100',
                Rule::unique('commercial_subscription_plans')->ignore($plan->id)],
            'description' => 'nullable|string|max:5000',
            'display_order' => 'required|integer|min:0|max:100000',
            'products' => 'required|array|min:1',
            'products.*' => 'required|integer|distinct|exists:commercial_products,id',
            'free_period_months' => 'required|integer|min:0|max:120',
            'active' => 'required|boolean',
            'public' => 'required|boolean',
        ] + $moneyRules);

        $plan = DB::transaction(function () use ($plan, $data) {
            if ($plan->exists) {
                $plan = SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id);
                if ($plan->billing_interval === 'day') {
                    abort_unless(config('commercial_billing.mode') === 'test', 403);
                    $data['public'] = false;
                }
                if ($data['code'] !== $plan->code) {
                    throw ValidationException::withMessages(['code' => 'An existing plan code cannot be changed.']);
                }
                if (array_diff($plan->products()->pluck('commercial_products.id')->all(), $data['products']) && $this->hasSubscribers($plan)) {
                    throw ValidationException::withMessages(['products' => 'This change would remove products from subscribed businesses.']);
                }
            }

            $plan->fill(collect($data)->except(array_merge(['products'], array_keys(self::PRICES)))->all());
            $plan->save();
            $plan->products()->sync($data['products']);

            foreach (self::PRICES as $field => [$phase, $type]) {
                $this->savePrice($plan, $phase, $type, $data[$field]);
            }
            return $plan;
        });

        Log::info('Commercial plan saved', ['plan_id' => $plan->id, 'admin_id' => auth('admin')->id()]);
        $secret = (string) config('services.stripe.secret');
        try {
            if (!preg_match('/^(sk|rk)_(test|live)_/', $secret, $mode) ||
                Artisan::call('commercial:sync-stripe', ['--plan' => $plan->id, '--live' => $mode[2] === 'live']) !== 0) {
                return redirect()->route('admin.packages')->with('error', 'Plan saved locally. Stripe sync is pending.');
            }
        } catch (\Throwable $exception) {
            report($exception);
            return redirect()->route('admin.packages')->with('error', 'Plan saved locally. Stripe sync failed and can be retried.');
        }

        return redirect()->route('admin.packages')->with('success', 'Plan saved and synced to Stripe.');
    }

    private function latestPrice(SubscriptionPlan $plan, string $phase, string $type)
    {
        return $plan->prices()->where('phase', $phase)->where('price_type', $type)
            ->where('currency', 'GBP')->where('billing_interval', $plan->billing_interval ?: 'month')
            ->where('status', 'active')->whereNull('effective_until')->latest('effective_from')->first();
    }

    private function savePrice(SubscriptionPlan $plan, string $phase, string $type, ?string $value): void
    {
        $current = $this->latestPrice($plan, $phase, $type);
        $amount = null;
        if ($value !== null) {
            [$pounds, $pence] = array_pad(explode('.', $value, 2), 2, '');
            $amount = (int) $pounds * 100 + (int) str_pad($pence, 2, '0');
        }
        if ((!$current && $amount === null) || ($current && $amount !== null && (int) $current->amount_minor === $amount)) {
            return;
        }
        $effective = now()->startOfSecond();
        if ($current && $effective->lte(Carbon::parse($current->effective_from))) {
            $effective = Carbon::parse($current->effective_from)->addSecond();
        }
        $current?->update(['effective_until' => $effective]);
        if ($amount !== null) {
            $plan->prices()->create([
                'phase' => $phase, 'price_type' => $type, 'amount_minor' => $amount,
                'currency' => 'GBP', 'billing_interval' => $plan->billing_interval ?: 'month',
                'effective_from' => $effective, 'status' => 'active',
            ]);
        }
    }

    public function destroy(SubscriptionPlan $plan)
    {
        DB::transaction(function () use ($plan) {
            $plan = SubscriptionPlan::query()->lockForUpdate()->findOrFail($plan->id);
            abort_if($this->hasSubscribers($plan), 409, 'This plan has active subscriptions.');
            if ($plan->stripe_product_id) {
                $stripe = new StripeClient((string) config('services.stripe.secret'));
                foreach ($plan->prices()->whereNotNull('stripe_price_id')->pluck('stripe_price_id') as $priceId) {
                    $stripe->prices->update($priceId, ['active' => false]);
                }
                $stripe->products->update($plan->stripe_product_id, ['active' => false]);
            }
            $plan->update(['active' => false, 'public' => false]);
        });

        Log::info('Commercial plan archived', ['plan_id' => $plan->id, 'admin_id' => auth('admin')->id()]);
        return redirect()->route('admin.packages')->with('success', 'Plan archived.');
    }

    private function hasSubscribers(SubscriptionPlan $plan): bool
    {
        return BusinessSubscription::where('plan_id', $plan->id)
            ->whereIn('access_status', ['active', 'trialing'])
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }
}
