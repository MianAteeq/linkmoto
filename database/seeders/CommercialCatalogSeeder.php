<?php

namespace Database\Seeders;

use App\Models\Commercial\Feature;
use App\Models\Commercial\PlanPrice;
use App\Models\Commercial\Product;
use App\Models\Commercial\SubscriptionPlan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CommercialCatalogSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $featuresByProduct = [
                'operations' => ['dashboard', 'customers', 'vehicles', 'services', 'jobs', 'appointments', 'estimates', 'invoices', 'payments'],
                'hub_listing' => ['business_profile', 'trade_units', 'services', 'opening_hours', 'contact_information', 'search_visibility'],
                'hub_connect' => ['bookings', 'booking_management', 'booking_confirmation', 'customer_interaction'],
            ];
            $products = [];
            foreach ($featuresByProduct as $productCode => $featureNames) {
                $product = Product::firstOrCreate(['code' => $productCode], ['name' => Str::headline($productCode)]);
                $products[$productCode] = $product->id;
                $featureIds = [];
                foreach ($featureNames as $name) {
                    $featureIds[] = Feature::firstOrCreate(['code' => "$productCode.$name"], [
                        'name' => Str::headline($name),
                        'category' => $productCode,
                        'application' => $productCode === 'operations' ? 'svp' : 'both',
                    ])->id;
                }
                if ($product->wasRecentlyCreated) {
                    $product->features()->attach($featureIds);
                }
            }

            $plans = [
                'essentials' => [1500, ['operations']],
                'discovery' => [1500, ['hub_listing']],
                'classic' => [2000, ['operations', 'hub_listing']],
                'connected' => [2500, array_keys($products)],
            ];
            foreach ($plans as $code => [$amount, $productCodes]) {
                $plan = SubscriptionPlan::firstOrCreate(['code' => $code], [
                    'name' => Str::headline($code),
                    'free_period_months' => 1,
                    'included_trade_units' => 1,
                    'display_order' => array_search($code, array_keys($plans), true) + 1,
                ]);
                if (!$plan->wasRecentlyCreated) {
                    continue;
                }
                $plan->products()->attach(array_map(fn ($productCode) => $products[$productCode], $productCodes));
                PlanPrice::create([
                    'plan_id' => $plan->id,
                    'phase' => 'beta',
                    'price_type' => 'base',
                    'currency' => 'GBP',
                    'billing_interval' => 'month',
                    'amount_minor' => $amount,
                    'effective_from' => now(),
                ]);
            }
        });
    }
}
