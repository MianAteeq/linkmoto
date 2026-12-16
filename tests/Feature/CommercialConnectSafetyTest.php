<?php

namespace Tests\Feature;

use App\Services\Commercial\CustomerPaymentFeeCalculator;
use App\Services\Commercial\EntitlementService;
use App\Services\Commercial\StripeConnect;
use App\Models\Commercial\BusinessSubscription;
use App\Models\Commercial\SubscriptionPlan;
use App\Models\User;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CommercialConnectSafetyTest extends TestCase
{
    /** @dataProvider addOnEligibility */
    public function test_electronic_payment_add_on_requires_both_products(array $products, bool $paymentFeature, bool $eligible): void
    {
        $owner = (new User())->forceFill(['id' => 5, 'vender_id' => 0, 'application_status' => 'ACCEPTED']);
        $subscription = (new BusinessSubscription())->setRelation('plan', new SubscriptionPlan(['name' => 'Test plan']));
        $entitlements = $this->createMock(EntitlementService::class);
        $entitlements->method('currentSubscription')->with(5)->willReturn($subscription);
        $entitlements->method('getAvailableProducts')->with(5)->willReturn($products);
        $entitlements->method('hasFeature')->with(5, 'operations.payments')->willReturn($paymentFeature);

        self::assertSame($eligible, (new StripeConnect($entitlements))->eligible($owner));
    }

    public function addOnEligibility(): array
    {
        return [
            'Essentials' => [['operations'], true, false],
            'Discovery' => [['hub_listing'], false, false],
            'Classic' => [['operations', 'hub_listing'], true, false],
            'Hub Connect without Operations' => [['hub_listing', 'hub_connect'], false, false],
            'Connected' => [['operations', 'hub_listing', 'hub_connect'], true, true],
            'Payments feature inactive' => [['operations', 'hub_listing', 'hub_connect'], false, false],
        ];
    }

    /** @dataProvider feeExamples */
    public function test_fees_round_separately(int $amount, bool $booking, int $vat, int $platform, int $tax, int $combined): void
    {
        $fees = (new CustomerPaymentFeeCalculator())->calculate($amount, $booking, $vat);
        self::assertSame($platform, $fees['platform_fee_minor']);
        self::assertSame($tax, $fees['platform_vat_minor']);
        self::assertSame($combined, $fees['application_fee_minor']);
    }

    public function feeExamples(): array
    {
        return [
            [10000, false, 0, 25, 0, 25],
            [10000, true, 0, 25, 0, 125],
            [10000, true, 2000, 25, 5, 150],
            [2125, false, 0, 5, 0, 5],
            [2125, false, 2000, 5, 1, 6],
            [200, false, 0, 1, 0, 1],
        ];
    }

    public function test_a_small_booking_payment_cannot_carry_the_full_fee(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CustomerPaymentFeeCalculator())->calculate(100, true, 0);
    }

    public function test_card_and_payout_readiness_are_separate(): void
    {
        self::assertSame('onboarding_pending', StripeConnect::status(false, false, false, [], null));
        self::assertSame('verification_pending', StripeConnect::status(true, true, false, [], null));
        self::assertSame('restricted', StripeConnect::status(true, false, false, ['external_account'], 'requirements.past_due'));
        self::assertSame('enabled', StripeConnect::status(true, true, true, [], null));
    }

    public function test_connect_rejects_live_credentials_before_network_access(): void
    {
        config(['commercial_connect.enabled' => true, 'commercial_connect.mode' => 'test', 'commercial_billing.secret' => 'sk_live_placeholder']);
        $this->expectException(HttpException::class);
        app(StripeConnect::class)->client();
    }

    public function test_connect_webhook_rejects_invalid_signatures(): void
    {
        config(['commercial_connect.enabled' => true, 'commercial_connect.secret' => 'whsec_test_placeholder']);
        $this->postJson('/api/webhooks/stripe/connect', ['id' => 'evt_example'], ['Stripe-Signature' => 'invalid'])
            ->assertStatus(400);
    }
}
