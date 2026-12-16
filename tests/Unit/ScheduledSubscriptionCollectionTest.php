<?php

namespace Tests\Unit;

use App\Services\Commercial\ScheduledSubscriptionCollection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Vender\Entities\VendorProfile;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ScheduledSubscriptionCollectionTest extends TestCase
{
    public function test_recurring_collection_day_handles_month_end_and_issue_timing(): void
    {
        $issueDate = CarbonImmutable::parse('2026-12-12 12:00:00', 'Europe/London');
        foreach ([16, 20, 21, 22] as $day) {
            self::assertSame("2026-12-{$day} 09:00:00",
                ScheduledSubscriptionCollection::recurringCollectionTime($issueDate, $day)->toDateTimeString());
        }
        self::assertSame('2027-01-01 09:00:00',
            ScheduledSubscriptionCollection::recurringCollectionTime($issueDate, 1)->toDateTimeString());
        self::assertSame('2026-12-12 12:00:00',
            ScheduledSubscriptionCollection::recurringCollectionTime($issueDate, 12)->toDateTimeString());
        self::assertSame('2027-02-28 09:00:00',
            ScheduledSubscriptionCollection::recurringCollectionTime($issueDate->addMonths(2), 31)->toDateTimeString());
    }

    public function test_payment_window_has_ten_calendar_dates_and_can_cross_month_end(): void
    {
        self::assertSame(range(1, 10), array_keys(ScheduledSubscriptionCollection::paymentDayOptions('2027-01-01 12:00:00')));
        $options = ScheduledSubscriptionCollection::paymentDayOptions('2027-01-30 12:00:00');
        self::assertSame([30, 31, 1, 2, 3, 4, 5, 6, 7, 8], array_keys($options));
        self::assertSame('8 Feb 2027', $options[8]);
    }

    public function test_vendor_can_save_only_once_and_only_within_the_window(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
        });
        $migration = require database_path('migrations/2026_12_10_000003_add_recurring_collection_day_to_vendor_profiles.php');
        $migration->up();
        $profile = VendorProfile::create([]);
        $service = app(ScheduledSubscriptionCollection::class);
        try {
            $service->savePaymentDay($profile, '2027-01-01 12:00:00', 11);
            self::fail('Day 11 must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('collection_day', $exception->errors());
        }
        $service->savePaymentDay($profile, '2027-01-01 12:00:00', 10);
        self::assertSame(10, (int) $profile->fresh()->subscription_collection_day);

        $billingDateProfile = VendorProfile::create([]);
        $service->savePaymentDay($billingDateProfile, '2027-01-01 12:00:00', ScheduledSubscriptionCollection::PAY_ON_BILLING_DATE);
        $savedPreference = $billingDateProfile->fresh();
        self::assertNotNull($savedPreference->subscription_collection_consent_at);
        self::assertSame(0, (int) $savedPreference->subscription_collection_day);

        try {
            $service->savePaymentDay($profile, '2027-01-01 12:00:00', 9);
            self::fail('A second selection must be rejected.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
        } finally {
            self::assertSame(10, (int) $profile->fresh()->subscription_collection_day);
        }
    }

    public function test_default_due_date_uses_configured_window_and_never_precedes_issue(): void
    {
        config(['commercial_billing.collection_days_until_due' => 7]);
        $issued = CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC');
        self::assertSame('2026-12-17 09:00:00',
            ScheduledSubscriptionCollection::defaultDueDate($issued)->toDateTimeString());

        // A zero (or negative) window makes the invoice due immediately on issue.
        config(['commercial_billing.collection_days_until_due' => 0]);
        self::assertTrue(ScheduledSubscriptionCollection::defaultDueDate($issued)->eq($issued));
    }

    public function test_retry_backoff_maps_attempts_and_stops_beyond_the_schedule(): void
    {
        config(['commercial_billing.collection_retry_hours' => [24, 48]]);
        $from = CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC');
        self::assertSame('2026-12-11 09:00:00',
            ScheduledSubscriptionCollection::nextAttemptAt(1, $from)->toDateTimeString());
        self::assertSame('2026-12-12 09:00:00',
            ScheduledSubscriptionCollection::nextAttemptAt(2, $from)->toDateTimeString());
        // No further retry window is defined beyond the configured gaps.
        self::assertNull(ScheduledSubscriptionCollection::nextAttemptAt(3, $from));
        self::assertNull(ScheduledSubscriptionCollection::nextAttemptAt(0, $from));
    }

    public function test_feature_requires_explicit_opt_in_and_stripe_test_mode(): void
    {
        config(['commercial_billing.scheduled_collection' => false, 'commercial_billing.mode' => 'test']);
        self::assertFalse(ScheduledSubscriptionCollection::enabled());
        config(['commercial_billing.scheduled_collection' => true]);
        self::assertTrue(ScheduledSubscriptionCollection::enabled());
        config(['commercial_billing.mode' => 'live']);
        self::assertFalse(ScheduledSubscriptionCollection::enabled());
    }
}
