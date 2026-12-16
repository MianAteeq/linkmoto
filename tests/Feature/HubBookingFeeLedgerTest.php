<?php

namespace Tests\Feature;

use App\Services\Commercial\HubBookingFeeService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HubBookingFeeLedgerTest extends TestCase
{
    public function test_collection_reservations_share_one_fee_and_reversal_reuses_it(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $migration = require database_path('migrations/2026_12_10_000001_create_hub_booking_fee_ledger.php');
        $migration->up();
        $shared = require database_path('migrations/2026_12_11_000004_allow_shared_hub_fee_invoice_references.php');
        $shared->up();
        DB::table('hub_booking_fees')->insert([
            'booking_id' => 42,
            'business_id' => 5,
            'trade_unit_id' => 2,
            'origin_subscription_id' => 10,
            'origin_plan_code' => 'connected',
            'eligibility_status' => 'pending',
            'collection_status' => 'uncollected',
            'net_minor' => 100,
            'vat_minor' => 20,
            'vat_rate_bps' => 2000,
        ]);

        $service = app(HubBookingFeeService::class);
        $now = CarbonImmutable::now('UTC');
        self::assertTrue($service->recordCheckIn(42, 'check-in:1'));
        self::assertFalse($service->recordCheckIn(42, 'check-in:2'));
        self::assertTrue($service->accrueOffline(42, $now->subDay(), $now->addDay(), 'offline:1'));
        self::assertTrue($service->reserve(42, 'stripe_connect', 'attempt-1'));
        self::assertFalse($service->reserve(42, 'subscription_invoice', 'statement-1'));
        self::assertTrue($service->releaseElectronic(42, 'attempt-1'));
        self::assertFalse($service->releaseElectronic(42, 'attempt-1'));
        self::assertSame('accrued', DB::table('hub_booking_fees')->value('collection_status'));

        self::assertTrue($service->reverseErroneousCheckIn(42, 5, 'Arrived status selected in error', 'reverse:1'));
        self::assertSame('voided', DB::table('hub_booking_fees')->value('eligibility_status'));
        self::assertTrue($service->recordCheckIn(42, 'check-in:3'));
        self::assertSame(1, DB::table('hub_booking_fees')->count());
        self::assertSame(6, DB::table('hub_booking_fee_events')->count());

        self::assertTrue($service->reserve(42, 'stripe_connect', 'attempt-2'));
        self::assertFalse($service->confirmElectronicCollection(42, 'attempt-1', 'payment-A'));
        self::assertTrue($service->confirmElectronicCollection(42, 'attempt-2', 'payment-B'));
        self::assertFalse($service->confirmElectronicCollection(42, 'attempt-2', 'payment-B'));
        self::assertFalse($service->accrueOffline(42, $now->subDay(), $now->addDay(), 'offline:2'));
        self::assertSame('payment-B', DB::table('hub_booking_fees')->value('collection_reference'));
    }

    public function test_invoice_lifecycle_accrues_only_in_period_fees_and_is_idempotent(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $migration = require database_path('migrations/2026_12_10_000001_create_hub_booking_fee_ledger.php');
        $migration->up();
        $shared = require database_path('migrations/2026_12_11_000004_allow_shared_hub_fee_invoice_references.php');
        $shared->up();

        $row = fn (int $bookingId, string $eligibility) => [
            'booking_id' => $bookingId, 'business_id' => 5, 'trade_unit_id' => 2,
            'origin_subscription_id' => 10, 'origin_plan_code' => 'connected',
            'eligibility_status' => $eligibility, 'collection_status' => 'uncollected',
            'net_minor' => 100, 'vat_minor' => 20, 'vat_rate_bps' => 2000,
        ];
        DB::table('hub_booking_fees')->insert([
            $row(1, 'pending'), $row(2, 'pending'), $row(3, 'pending'), $row(4, 'pending'),
        ]);

        $service = app(HubBookingFeeService::class);
        $now = CarbonImmutable::now('UTC');
        self::assertTrue($service->recordCheckIn(1, 'check-in:1'));
        self::assertTrue($service->recordCheckIn(2, 'check-in:2'));
        // Booking 3 stays pending (never checked in); booking 4 was checked in before this period.
        DB::table('hub_booking_fees')->where('booking_id', 4)
            ->update(['eligibility_status' => 'eligible', 'checked_in_at' => $now->subDays(40)]);

        $periodStart = $now->subHour();
        $periodEnd = $now->addHour();
        $prepared = $service->prepareForInvoice(5, $periodStart, $periodEnd, 'in_test_1');
        self::assertSame([1, 2], array_map(fn ($fee) => (int) $fee->booking_id, $prepared));
        self::assertSame('reserved_for_monthly_invoice', DB::table('hub_booking_fees')->where('booking_id', 1)->value('collection_status'));
        self::assertSame('subscription_invoice', DB::table('hub_booking_fees')->where('booking_id', 2)->value('collection_method'));
        self::assertSame('uncollected', DB::table('hub_booking_fees')->where('booking_id', 3)->value('collection_status'));
        self::assertSame('uncollected', DB::table('hub_booking_fees')->where('booking_id', 4)->value('collection_status'));

        // A retried finalize re-receives the same reserved fees without duplicating events.
        $events = DB::table('hub_booking_fee_events')->count();
        $again = $service->prepareForInvoice(5, $periodStart, $periodEnd, 'in_test_1');
        self::assertSame([1, 2], array_map(fn ($fee) => (int) $fee->booking_id, $again));
        self::assertSame($events, DB::table('hub_booking_fee_events')->count());

        // Fees reserved for a different invoice are never swept into this one.
        self::assertSame([], $service->prepareForInvoice(5, $periodStart, $periodEnd, 'in_test_2'));

        $service->confirmInvoiceFinalized('in_test_1');
        self::assertSame('invoiced', DB::table('hub_booking_fees')->where('booking_id', 1)->value('collection_status'));
        self::assertSame('in_test_1', DB::table('hub_booking_fees')->where('booking_id', 2)->value('collection_reference'));
        $service->confirmInvoiceFinalized('in_test_1');

        $service->confirmInvoiceCollected('in_test_1');
        self::assertSame('collected', DB::table('hub_booking_fees')->where('booking_id', 1)->value('collection_status'));
        self::assertSame('collected', DB::table('hub_booking_fees')->where('booking_id', 2)->value('collection_status'));
        $service->confirmInvoiceCollected('in_test_1');
        self::assertSame(2, DB::table('hub_booking_fee_events')->where('event_type', 'invoice_paid')->count());
    }
}
