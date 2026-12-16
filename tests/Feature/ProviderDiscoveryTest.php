<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\ClientHub\Entities\Client;
use Tests\TestCase;

class ProviderDiscoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        $pdo = DB::connection()->getPdo();
        foreach (['radians' => fn ($v) => $v === null ? null : deg2rad($v),
            'cos' => fn ($v) => $v === null ? null : cos($v), 'sin' => fn ($v) => $v === null ? null : sin($v),
            'acos' => fn ($v) => $v === null ? null : acos($v),
            'least' => fn (...$v) => in_array(null, $v, true) ? null : min($v),
            'greatest' => fn (...$v) => in_array(null, $v, true) ? null : max($v)] as $name => $function) {
            $pdo->sqliteCreateFunction($name, $function);
        }
        foreach ([
            'users' => ['name', 'status', 'application_status', 'vender_id', 'email', 'password'],
            'clients' => ['name'],
            'vendor_profiles' => ['vender_id', 'package_id', 'company_name', 'bank_account_no', 'document_proof'],
            'packages' => ['name'],
            'business_subscriptions' => ['business_id', 'plan_id', 'product_area', 'access_status', 'starts_at', 'ends_at'],
            'commercial_subscription_plans' => ['name'],
            'commercial_products' => ['code', 'active'],
            'commercial_plan_products' => ['plan_id', 'product_id'],
            'commercial_features' => ['code', 'active'],
            'commercial_product_features' => ['product_id', 'feature_id'],
            'trading_names' => ['name'],
            'trading_units' => ['vender_id', 'name', 'status', 'site_id', 'trading_name_id', 'trading_template', 'operation_type', 'lat', 'long', 'city', 'postcode', 'radius'],
            'vender_addresses' => ['address_line_1', 'address_line_2', 'address_line_3', 'address_line_4', 'city', 'postcode', 'lat', 'long', 'proof'],
            'trading_unit_job_types' => ['trading_id', 'job_type_id'],
            'job_types' => ['name', 'parent_id'],
            'quick_products' => ['trading_id', 'product_name', 'job_type_id', 'description', 'price', 'price_type'],
            'trading_unit_hub_profiles' => ['trading_id', 'website'],
            'trading_unit_payment_methods' => ['trading_id', 'payment_method_id'],
            'payment_methods' => ['name'],
            'trading_unit_warrenty_jobs' => ['trading_id', 'warranty_job_id'],
            'warranty_jobs' => ['name'],
            'trading_unit_vehicle_specialists' => ['trading_id', 'vehicle_specialist_id'],
            'vehicle_specialists' => ['name'],
            'trading_unit_accreditation_schemes' => ['trading_id', 'accreditation_id'],
            'accreditation_schemes' => ['name'],
            'link_venders' => ['vender_id', 'hub_id'],
        ] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id(); foreach ($columns as $column) $table->string($column)->nullable();
                $table->timestamps();
            });
        }
        Schema::table('clients', fn (Blueprint $table) => $table->softDeletes());
        DB::table('packages')->insert(['id' => 1, 'name' => 'Legacy Package']);
        DB::table('commercial_subscription_plans')->insert([
            ['id' => 1, 'name' => 'Connected'], ['id' => 2, 'name' => 'Essentials'],
            ['id' => 3, 'name' => 'Discovery'], ['id' => 4, 'name' => 'Classic'],
        ]);
        DB::table('commercial_products')->insert([
            ['id' => 1, 'code' => 'hub_listing', 'active' => 1],
            ['id' => 2, 'code' => 'hub_connect', 'active' => 1],
        ]);
        DB::table('commercial_plan_products')->insert([
            ['plan_id' => 1, 'product_id' => 1], ['plan_id' => 1, 'product_id' => 2],
            ['plan_id' => 3, 'product_id' => 1], ['plan_id' => 4, 'product_id' => 1],
        ]);
        $this->provider(1, 'Real Garage', 51.5, -0.12);
        DB::table('vender_addresses')->insert(['id' => 1, 'address_line_1' => '10 Real Street', 'city' => 'London', 'postcode' => 'E1 1AA', 'proof' => 'private.pdf']);
        DB::table('trading_units')->where('id', 1)->update(['site_id' => 1]);
        DB::table('job_types')->insert(['id' => 1, 'name' => 'MOT']);
        DB::table('trading_unit_job_types')->insert(['trading_id' => 1, 'job_type_id' => 1]);
    }

    private function provider(int $id, string $name, ?float $lat = null, ?float $lng = null, string $status = 'ACTIVE'): void
    {
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'status' => $status, 'vender_id' => 0, 'email' => 'private@example.com', 'password' => 'secret']);
        DB::table('vendor_profiles')->insert(['vender_id' => $id, 'package_id' => 1, 'company_name' => $name, 'bank_account_no' => 'private']);
        DB::table('business_subscriptions')->insert([
            'business_id' => $id, 'plan_id' => 1, 'product_area' => 'motonos',
            'access_status' => 'trialing', 'starts_at' => now()->subDay(),
        ]);
        DB::table('trading_units')->insert(['id' => $id, 'vender_id' => $id, 'name' => $name, 'status' => $status, 'operation_type' => 'On-site', 'lat' => $lat, 'long' => $lng]);
    }

    public function test_guest_filter_options_use_all_database_job_types_with_stable_ids(): void
    {
        DB::table('job_types')->insert([
            ['id' => 2, 'name' => 'Custom EV Repairs'], ['id' => 3, 'name' => '  '],
            ['id' => 4, 'name' => null],
        ]);
        $this->getJson('/api/client/providers/filters')->assertOk()->assertJsonCount(5, 'filters')
            ->assertJsonPath('filters.0', ['id' => 'operation-onsite', 'name' => 'On-site', 'hasDropdown' => false])
            ->assertJsonPath('filters.1.id', 'operation-mobile')
            ->assertJsonPath('filters.2', ['id' => 'hub-connect', 'name' => 'Hub Connect', 'hasDropdown' => false, 'parentId' => null])
            ->assertJsonPath('filters.3', ['id' => 'job-2', 'name' => 'Custom EV Repairs', 'hasDropdown' => true, 'parentId' => null])
            ->assertJsonPath('filters.4.id', 'job-1');
        DB::table('job_types')->where('id', 2)->update(['name' => 'Renamed Job']);
        $this->getJson('/api/client/providers/filters')->assertOk()->assertJsonPath('filters.4.id', 'job-2')
            ->assertJsonPath('filters.4.name', 'Renamed Job');
    }

    public function test_filter_metadata_identifies_categories_and_child_jobs(): void
    {
        DB::table('job_types')->insert(['id' => 2, 'name' => 'MOT - Class 4', 'parent_id' => 1]);
        $this->getJson('/api/client/providers/filters')->assertOk()
            ->assertJsonPath('filters.3.id', 'job-1')->assertJsonPath('filters.3.parentId', null)
            ->assertJsonPath('filters.4.id', 'job-2')->assertJsonPath('filters.4.parentId', 'job-1');
    }

    public function test_category_filters_include_nested_child_jobs_without_matching_similar_names(): void
    {
        foreach ([2, 3, 4] as $id) $this->provider($id, "Garage $id");
        DB::table('job_types')->insert([
            ['id' => 2, 'name' => 'MOT - Class 4', 'parent_id' => 1],
            ['id' => 3, 'name' => 'Class 4 Retest', 'parent_id' => 2],
            ['id' => 4, 'name' => 'MOT Repairs', 'parent_id' => 0],
        ]);
        foreach ([2, 3, 4] as $id) DB::table('trading_unit_job_types')->insert(['trading_id' => $id, 'job_type_id' => $id]);
        $result = $this->postJson('/api/client/providers/search', ['filterIds' => ['job-1']])
            ->assertOk()->assertJsonCount(3, 'providers')->json('providers');
        $this->assertEqualsCanonicalizing(['1', '2', '3'], array_column($result, 'id'));
        $this->postJson('/api/client/providers/search', ['filterIds' => ['job-2']])
            ->assertOk()->assertJsonCount(2, 'providers');
    }

    public function test_hub_connect_follows_the_vendor_product_and_combines_with_other_filters_before_pagination(): void
    {
        for ($id = 2; $id <= 23; $id++) $this->provider($id, "Garage $id");
        // Hub Connect is the provider's product, not a per-account state, so the chip
        // already lists the Connected-plan garages for a guest.
        $this->postJson('/api/client/providers/search', ['filterIds' => ['hub-connect']])
            ->assertOk()->assertJsonCount(20, 'providers')->assertJsonPath('nextPage', 2);
        // A plan without hub_connect drops that provider out of the chip.
        DB::table('business_subscriptions')->where('business_id', 23)->update(['plan_id' => 3]);
        $result = $this->postJson('/api/client/providers/search', ['filterIds' => ['hub-connect']])
            ->assertOk()->assertJsonCount(20, 'providers')->json('providers');
        $this->assertNotContains('23', array_column($result, 'id'));
        $this->postJson('/api/client/providers/search', ['filterIds' => ['hub-connect', 'operation-onsite', 'job-1']])
            ->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.id', '1')
            ->assertJsonPath('nextPage', null);
        // A provider the account linked stays listed even after its product lapses.
        $client = Client::create(['name' => 'Viewer']);
        DB::table('link_venders')->insert(['vender_id' => 23, 'hub_id' => $client->id]);
        Sanctum::actingAs($client);
        $this->postJson('/api/client/providers/search', ['filterIds' => ['hub-connect']])
            ->assertOk()->assertJsonCount(20, 'providers')->assertJsonPath('providers.0.id', '23')
            ->assertJsonPath('providers.0.isLinked', true);
    }

    public function test_api_filter_ids_combine_operation_and_exact_job_before_pagination(): void
    {
        // Only the older mobile MOT provider should survive both filters.
        for ($id = 2; $id <= 23; $id++) {
            $this->provider($id, "Mobile $id");
            DB::table('trading_units')->where('id', $id)->update(['operation_type' => 'Mobile', 'postcode' => 'E2 9HD']);
        }
        DB::table('trading_unit_job_types')->insert(['trading_id' => 2, 'job_type_id' => 1]);
        foreach ([['filterIds' => ['operation-mobile', 'job-1']], ['categories' => ['Mobile', 'MOT']]] as $filters) {
            $this->postJson('/api/client/providers/search', $filters + ['postcode' => 'E2 9HD'])
                ->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.id', '2')
                ->assertJsonPath('nextPage', null);
        }
        $this->postJson('/api/client/providers/search', ['filterIds' => ['operation-onsite', 'job-1']])
            ->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.id', '1');
    }

    public function test_both_operation_type_satisfies_either_operation_filter(): void
    {
        $this->provider(2, 'On-site Only');
        $this->provider(3, 'Mobile Only');
        DB::table('trading_units')->where('id', 1)->update(['operation_type' => 'Both']);
        DB::table('trading_units')->where('id', 3)->update(['operation_type' => 'Mobile', 'postcode' => 'E2 9HD']);
        foreach ([['filterIds' => ['operation-onsite']], ['categories' => ['On-site']]] as $filters) {
            $result = $this->postJson('/api/client/providers/search', $filters)
                ->assertOk()->assertJsonCount(2, 'providers')->json('providers');
            $this->assertEqualsCanonicalizing(['1', '2'], array_column($result, 'id'));
        }
        $result = $this->postJson('/api/client/providers/search', ['filterIds' => ['operation-mobile'], 'postcode' => 'E2 9HD'])
            ->assertOk()->assertJsonCount(2, 'providers')->json('providers');
        $this->assertEqualsCanonicalizing(['1', '3'], array_column($result, 'id'));
        // A dual provider keeps its physical site address on the card.
        $this->postJson('/api/client/providers/search', ['filterIds' => ['operation-onsite'], 'providerIds' => [1]])
            ->assertOk()->assertJsonPath('providers.0.address', '10 Real Street, London E1 1AA');
    }

    public function test_multiple_jobs_match_any_selected_id_and_clearing_restores_all_providers(): void
    {
        $this->provider(2, 'Tyre Garage');
        $this->provider(3, 'Other Garage');
        DB::table('job_types')->insert(['id' => 2, 'name' => 'Tyres']);
        DB::table('trading_unit_job_types')->insert(['trading_id' => 2, 'job_type_id' => 2]);
        $this->postJson('/api/client/providers/search', ['filterIds' => ['job-1', 'job-2']])
            ->assertOk()->assertJsonCount(2, 'providers');
        $this->postJson('/api/client/providers/search', ['filterIds' => ['job-999']])
            ->assertOk()->assertJsonCount(0, 'providers');
        $this->postJson('/api/client/providers/search', ['filterIds' => []])
            ->assertOk()->assertJsonCount(3, 'providers');
    }

    public function test_filter_ids_do_not_match_similar_job_names_and_keep_postcode_rules(): void
    {
        $this->provider(2, 'MOT Repairs');
        DB::table('job_types')->insert(['id' => 2, 'name' => 'MOT Repairs']);
        DB::table('trading_unit_job_types')->insert(['trading_id' => 2, 'job_type_id' => 2]);
        $this->postJson('/api/client/providers/search', ['filterIds' => ['job-1']])
            ->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.id', '1');
        DB::table('trading_units')->where('id', 1)->update(['operation_type' => 'Mobile', 'postcode' => 'E2 9HD']);
        $this->postJson('/api/client/providers/search', ['filterIds' => ['operation-mobile', 'job-1'], 'postcode' => 'N1 5PA'])
            ->assertOk()->assertJsonCount(0, 'providers');
    }

    public function test_malformed_filter_ids_are_rejected(): void
    {
        foreach ([['unknown'], ['job-0'], ['job-1 OR 1=1'], ['operation-air'], array_fill(0, 31, 'job-1')] as $filters) {
            $this->postJson('/api/client/providers/search', ['filterIds' => $filters])->assertUnprocessable();
        }
    }

    public function test_guests_receive_real_public_fields_without_account_or_document_data(): void
    {
        $this->provider(2, 'Pending Garage', null, null, 'PENDING');
        $response = $this->postJson('/api/client/providers/search', ['lat' => 51.5, 'lng' => -0.12]);
        $response->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.name', 'Real Garage')
            ->assertJsonPath('providers.0.id', '1')->assertJsonPath('providers.0.services', 'MOT')
            ->assertJsonPath('providers.0.address', '10 Real Street, London E1 1AA')
            ->assertJsonPath('providers.0.distanceOrCoverage', '0.0 miles away')
            ->assertJsonPath('providers.0.isLinked', false)->assertJsonPath('providers.0.ratings', []);
        $this->assertStringNotContainsString('private', $response->getContent());
        $this->assertStringNotContainsString('secret', $response->getContent());
    }

    public function test_only_providers_with_current_hub_listing_entitlement_are_visible(): void
    {
        $this->provider(2, 'Legacy Only');
        $this->provider(3, 'Commercial Trial');
        $this->provider(4, 'Expired Plan');
        $this->provider(5, 'Essentials Only');
        DB::table('vendor_profiles')->where('vender_id', 3)->update(['package_id' => null]);
        DB::table('business_subscriptions')->where('business_id', 2)->delete();
        DB::table('business_subscriptions')->where('business_id', 4)->update(['ends_at' => now()->subHour()]);
        DB::table('business_subscriptions')->where('business_id', 5)->update(['plan_id' => 2]);

        $response = $this->postJson('/api/client/providers/search')->assertOk();
        $this->assertEqualsCanonicalizing(['1', '3'], array_column($response->json('providers'), 'id'));
        $this->getJson('/api/client/providers/2')->assertNotFound();
        $this->getJson('/api/client/providers/5')->assertNotFound();
        $this->getJson('/api/client/providers/3')->assertOk();
    }

    public function test_listing_only_plans_are_visible_but_cannot_accept_requests(): void
    {
        $this->getJson('/api/client/providers/1')->assertOk()
            ->assertJsonPath('profile.canAcceptHubRequests', true);

        foreach ([3, 4] as $planId) {
            DB::table('business_subscriptions')->where('business_id', 1)->update(['plan_id' => $planId]);
            $this->getJson('/api/client/providers/1')->assertOk()
                ->assertJsonPath('profile.canAcceptHubRequests', false);
        }

        Sanctum::actingAs(new Client(['id' => 1]));
        $payload = ['trading_id' => 1, 'vehicle_id' => 1, 'service_id' => 1];
        $this->postJson('/api/client/booking/save', $payload)->assertForbidden();
        $this->postJson('/api/client/quotation/save', $payload)->assertForbidden();
    }

    public function test_search_and_filters_apply_before_pagination_and_include_product_names(): void
    {
        $this->provider(2, 'Mobile Garage');
        DB::table('trading_units')->where('id', 2)->update(['operation_type' => 'Mobile', 'radius' => 15, 'city' => 'London', 'postcode' => 'E2 9HD']);
        DB::table('quick_products')->insert(['trading_id' => 2, 'product_name' => 'Battery replacement']);
        foreach ([['search' => 'Battery'], ['categories' => ['Mobile']], ['providerNames' => ['Mobile Garage']]] as $filter) {
            $this->postJson('/api/client/providers/search', $filter + ['postcode' => 'E2 9HD'])->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.id', '2');
        }
        $this->postJson('/api/client/providers/search', ['categories' => ['MOT']])->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.id', '1');
        $this->postJson('/api/client/providers/search', ['jobTerms' => ['unknown']])->assertJsonCount(0, 'providers');
    }

    public function test_mobile_coverage_matches_the_complete_postcode_ignoring_spaces_and_case(): void
    {
        $this->provider(2, 'Matching Mobile');
        $this->provider(3, 'Different Inward Code');
        DB::table('trading_units')->where('id', 2)->update(['operation_type' => 'Mobile', 'postcode' => ' e2  9hD ', 'radius' => 10, 'city' => 'London']);
        DB::table('trading_units')->where('id', 3)->update(['operation_type' => 'Mobile', 'postcode' => 'E2 9HE', 'radius' => 100]);
        $this->postJson('/api/client/providers/search', ['postcode' => 'e29hd', 'categories' => ['Mobile']])
            ->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.id', '2')
            ->assertJsonPath('providers.0.distanceOrCoverage', 'Serves your area')
            ->assertJsonPath('providers.0.isCoverageItalic', true);
        $this->postJson('/api/client/providers/search', ['postcode' => ' E2 9HD '])
            ->assertJsonCount(2, 'providers')->assertJsonPath('providers.1.id', '1')
            ->assertJsonPath('providers.1.distanceOrCoverage', '0.0 miles away')
            ->assertJsonPath('providers.1.isCoverageItalic', false);
    }

    public function test_missing_or_different_postcodes_hide_mobile_providers_but_keep_onsite_results(): void
    {
        $this->provider(2, 'Mobile');
        DB::table('trading_units')->where('id', 2)->update(['operation_type' => 'Mobile', 'postcode' => 'E2 9HD', 'radius' => 100]);
        foreach ([[], ['postcode' => ''], ['postcode' => 'E2 9HE']] as $input) {
            $this->postJson('/api/client/providers/search', $input)->assertOk()->assertJsonCount(1, 'providers')
                ->assertJsonPath('providers.0.id', '1');
        }
        DB::table('trading_units')->where('id', 2)->update(['postcode' => null]);
        $this->postJson('/api/client/providers/search', ['postcode' => 'E2 9HD', 'categories' => ['Mobile']])
            ->assertOk()->assertJsonCount(0, 'providers');
    }

    public function test_mobile_postcode_matching_happens_before_pagination(): void
    {
        for ($id = 2; $id <= 23; $id++) {
            $this->provider($id, "Mobile $id");
            DB::table('trading_units')->where('id', $id)->update(['operation_type' => 'Mobile', 'postcode' => $id === 2 ? 'E2 9HD' : 'N1 5PA']);
        }
        $this->postJson('/api/client/providers/search', ['postcode' => 'E2 9HD', 'categories' => ['Mobile']])
            ->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.id', '2')->assertJsonPath('nextPage', null);
    }

    public function test_distance_ordering_missing_coordinates_and_pagination_are_real(): void
    {
        for ($id = 2; $id <= 23; $id++) $this->provider($id, "Garage $id", $id === 23 ? null : 52.0, $id === 23 ? null : -0.12);
        $this->postJson('/api/client/providers/search', ['lat' => 51.5, 'lng' => -0.12])
            ->assertJsonCount(20, 'providers')->assertJsonPath('providers.0.id', '1')->assertJsonPath('nextPage', 2);
        $this->postJson('/api/client/providers/search', ['lat' => 51.5, 'lng' => -0.12, 'page' => 2])
            ->assertJsonCount(3, 'providers')->assertJsonPath('providers.2.distanceOrCoverage', '0.0 miles away')->assertJsonPath('nextPage', null);
    }

    public function test_linked_status_is_scoped_to_the_signed_in_client(): void
    {
        $client = Client::create(['name' => 'Viewer']);
        DB::table('link_venders')->insert(['vender_id' => 1, 'hub_id' => $client->id]);
        Sanctum::actingAs($client);
        $this->postJson('/api/client/providers/search')->assertOk()->assertJsonPath('providers.0.isLinked', true);
        Sanctum::actingAs(Client::create(['name' => 'Other']));
        $this->postJson('/api/client/providers/search')->assertOk()->assertJsonPath('providers.0.isLinked', false);
    }

    public function test_invalid_coordinates_and_unbounded_filter_input_are_rejected(): void
    {
        foreach ([['lat' => 99, 'lng' => 0], ['lat' => 1], ['page' => 0], ['categories' => array_fill(0, 31, 'MOT')]] as $input) {
            $this->postJson('/api/client/providers/search', $input)->assertUnprocessable();
        }
    }

    public function test_missing_coordinates_use_the_requested_zero_mile_display_fallback(): void
    {
        DB::table('trading_units')->where('id', 1)->update(['lat' => 0, 'long' => 0]);
        $this->postJson('/api/client/providers/search', ['lat' => 51.5, 'lng' => -0.12])
            ->assertOk()->assertJsonPath('providers.0.distanceOrCoverage', '0.0 miles away');
        $this->postJson('/api/client/providers/search', ['lat' => 0, 'lng' => 0])
            ->assertOk()->assertJsonPath('providers.0.distanceOrCoverage', '0.0 miles away');
    }

    public function test_cards_keep_services_compact_while_filters_search_all_services(): void
    {
        foreach ([2 => 'Tyres', 3 => 'Diagnostics', 4 => 'Electrical'] as $id => $name) {
            DB::table('job_types')->insert(['id' => $id, 'name' => $name]);
            DB::table('trading_unit_job_types')->insert(['trading_id' => 1, 'job_type_id' => $id]);
        }
        $this->postJson('/api/client/providers/search', ['categories' => ['Electrical'], 'providerIds' => ['1']])
            ->assertOk()->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.services', 'MOT • Tyres')
            ->assertJsonPath('providers.0.additionalServices', 'Diagnostics… and more');
    }

    public function test_profile_link_status_belongs_to_the_current_client(): void
    {
        $this->getJson('/api/client/providers/1')->assertOk()->assertJsonPath('profile.isLinked', false);
        $client = Client::create(['name' => 'Linked client']);
        DB::table('link_venders')->insert(['vender_id' => 1, 'hub_id' => $client->id]);
        Sanctum::actingAs($client);
        $this->getJson('/api/client/providers/1')->assertOk()->assertJsonPath('profile.isLinked', true);
        Sanctum::actingAs(Client::create(['name' => 'Other client']));
        $this->getJson('/api/client/providers/1')->assertOk()->assertJsonPath('profile.isLinked', false);
    }

    public function test_live_details_are_public_and_cannot_fall_back_to_a_different_or_pending_provider(): void
    {
        $this->getJson('/api/client/providers/1')->assertOk()->assertJsonPath('profile.id', '1')
            ->assertJsonPath('profile.name', 'Real Garage')->assertJsonPath('profile.location.address', '10 Real Street, London E1 1AA')
            ->assertJsonPath('profile.serviceCategories.0.title', 'MOT')->assertJsonCount(0, 'profile.products')
            ->assertJsonPath('profile.openingHours.schedule', [])->assertJsonMissingPath('profile.vender')
            ->assertJsonMissingPath('profile.bank_account_no');
        $this->provider(2, 'Pending', null, null, 'PENDING');
        $this->getJson('/api/client/providers/2')->assertNotFound();
        $this->getJson('/api/client/providers/999')->assertNotFound();
    }
}
