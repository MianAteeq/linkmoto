<?php

namespace App\Console\Commands;

use App\Models\Commercial\SubscriptionPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Stripe\StripeClient;

class SyncCommercialStripeCatalog extends Command
{
    protected $signature = 'commercial:sync-stripe {--plan= : Sync one commercial plan ID} {--live : Allow writes with a live Stripe key}';

    protected $description = 'Publish active commercial plans and their configured prices to Stripe';

    public function handle(): int
    {
        $secret = (string) (config('commercial_billing.secret') ?: config('services.stripe.secret'));
        if (!preg_match('/^(sk|rk)_(test|live)_/', $secret, $mode)) {
            $this->error('Configure a Stripe secret key first.');
            return self::FAILURE;
        }
        if ($mode[2] === 'live' && !$this->option('live')) {
            $this->error('Live Stripe catalog writes require --live.');
            return self::FAILURE;
        }

        $stripe = new StripeClient(['api_key' => $secret, 'stripe_version' => config('commercial_billing.api_version')]);
        $now = now();
        Cache::lock('commercial:sync-stripe', 600)->block(1, function () use ($stripe, $now, $mode) {
            SubscriptionPlan::where('active', true)
                ->when($mode[2] === 'live', fn ($query) => $query->where('billing_interval', '<>', 'day'))
                ->when($this->option('plan'), fn ($query, $planId) => $query->whereKey($planId))
                ->with(['prices' => fn ($query) => $query
                ->where('status', 'active')->where('effective_from', '<=', $now)
                ->where(fn ($dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>', $now))])
                ->eachById(function (SubscriptionPlan $plan) use ($stripe) {
                    $createProduct = function () use ($plan, $stripe) {
                        $product = $stripe->products->create([
                            'name' => $plan->name,
                            'metadata' => ['commercial_plan_code' => $plan->code],
                        ], ['idempotency_key' => 'motonos-plan-v1-' . $plan->id . '-' . substr(md5($stripe->getApiKey()), 0, 8)]);
                        $plan->update(['stripe_product_id' => $product->id]);
                        // Any existing price IDs belong to the old Stripe product/account and must be recreated.
                        $plan->prices()->update(['stripe_price_id' => null]);
                        $plan->load(['prices' => fn ($query) => $query
                            ->where('status', 'active')->where('effective_from', '<=', now())
                            ->where(fn ($dates) => $dates->whereNull('effective_until')->orWhere('effective_until', '>', now()))]);
                    };

                    if (!$plan->stripe_product_id) {
                        $createProduct();
                    } else {
                        try {
                            $stripe->products->update($plan->stripe_product_id, ['name' => $plan->name]);
                        } catch (\Stripe\Exception\InvalidRequestException $e) {
                            if ($e->getStripeCode() === 'resource_missing') {
                                $createProduct();
                            } else {
                                throw $e;
                            }
                        }
                    }

                    foreach ($plan->prices as $price) {
                        if ($price->billing_interval !== $plan->billing_interval) {
                            continue;
                        }
                        if ($price->stripe_price_id) {
                            try {
                                $stripe->prices->retrieve($price->stripe_price_id);
                                continue;
                            } catch (\Stripe\Exception\InvalidRequestException $e) {
                                if ($e->getStripeCode() !== 'resource_missing') {
                                    throw $e;
                                }
                            }
                        }
                        $remote = $stripe->prices->create([
                            'product' => $plan->stripe_product_id,
                            'currency' => strtolower($price->currency),
                            'unit_amount' => $price->amount_minor,
                            'recurring' => ['interval' => $price->billing_interval],
                            'metadata' => ['phase' => $price->phase, 'price_type' => $price->price_type],
                        ], ['idempotency_key' => 'motonos-price-v1-' . $price->id . '-' . substr(md5($stripe->getApiKey()), 0, 8)]);
                        $price->update(['stripe_price_id' => $remote->id]);
                    }

                    $this->line('Synced ' . $plan->code);
                });
        });

        return self::SUCCESS;
    }
}
