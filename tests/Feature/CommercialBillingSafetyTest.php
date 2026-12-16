<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Commercial\StripeBilling;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CommercialBillingSafetyTest extends TestCase
{
    public function test_initial_payment_and_trial_are_separate_activation_gates(): void
    {
        $gate = [\App\Http\Controllers\CommercialStripeWebhookController::class, 'initialAccessReady'];
        $this->assertTrue($gate(0, 'active', 'paid'));
        $this->assertFalse($gate(0, 'active', 'open'));
        $this->assertFalse($gate(0, 'active', null));
        $this->assertFalse($gate(0, 'incomplete', 'open'));
        $this->assertFalse($gate(0, 'trialing', 'paid'));
        $this->assertTrue($gate(1, 'trialing', 'paid'));
        $this->assertFalse($gate(1, 'active', 'paid'));
    }
    public function test_activation_requires_an_approved_business_owner(): void
    {
        $billing = app(StripeBilling::class);
        $this->assertTrue($billing->approvedOwner(new User(['vender_id' => 0, 'application_status' => 'ACCEPTED'])));
        $this->assertFalse($billing->approvedOwner(new User(['vender_id' => 12, 'application_status' => 'ACCEPTED'])));
        $this->assertFalse($billing->approvedOwner(new User(['vender_id' => 0, 'application_status' => 'Request for Info'])));
        $this->assertFalse($billing->approvedOwner(new User(['vender_id' => 0, 'application_status' => 'IN_REVIEW'])));
    }

    public function test_trial_uses_a_calendar_month_with_month_end_and_dst(): void
    {
        $start = Carbon::parse('2027-01-31 14:00:00', 'Europe/London');
        $this->assertSame(Carbon::parse('2027-02-28 14:00:00', 'Europe/London')->timestamp,
            StripeBilling::calendarTrialEnd($start->timestamp, 1));
        $start = Carbon::parse('2027-03-04 14:00:00', 'Europe/London');
        $this->assertSame(Carbon::parse('2027-04-04 14:00:00', 'Europe/London')->timestamp,
            StripeBilling::calendarTrialEnd($start->timestamp, 1));
    }

    public function test_checkout_rejects_a_live_key_in_test_mode_before_network_access(): void
    {
        config(['commercial_billing.enabled' => true, 'commercial_billing.mode' => 'test', 'commercial_billing.secret' => 'sk_live_placeholder']);
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Subscription billing is unavailable.');
        app(StripeBilling::class)->client();
    }

    public function test_webhook_rejects_invalid_signatures(): void
    {
        config(['commercial_billing.webhook_secret' => 'whsec_test_placeholder']);
        $this->postJson('/api/webhooks/stripe', ['id' => 'evt_example'], ['Stripe-Signature' => 'invalid'])
            ->assertStatus(400);
    }
}
