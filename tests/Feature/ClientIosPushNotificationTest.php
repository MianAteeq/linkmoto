<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\ClientHub\Entities\Client;
use Modules\ClientHub\Entities\ClientNotification;
use Modules\ClientHub\Entities\ClientPushDelivery;
use Modules\ClientHub\Entities\ClientPushToken;
use Modules\ClientHub\Jobs\SendClientIosPushNotificationJob;
use Modules\ClientHub\Services\Push\ApnsDeliveryResult;
use Modules\ClientHub\Services\Push\IosPushTransport;
use Modules\Vender\Entities\Booking;
use Modules\Vender\Entities\BookingTransaction;
use Modules\Vender\Entities\ContactDetail;
use Modules\Vender\Entities\Invoice;
use Modules\Vender\Entities\Quotation;
use RuntimeException;
use Tests\TestCase;

class ClientIosPushNotificationTest extends TestCase
{
    private array $sentPushes = [];

    /** @var callable|null */
    private $mockHandler = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
            'queue.default' => 'sync',
        ]);
        DB::purge('sqlite');

        $this->createTestSchema();

        $this->sentPushes = [];
        $this->mockHandler = null;

        $test = $this;
        $this->app->instance(IosPushTransport::class, new class($test) implements IosPushTransport {
            public function __construct(private ClientIosPushNotificationTest $test)
            {
            }

            public function send(
                string $deviceToken,
                string $environment,
                string $bundleId,
                array $payload,
                ?string $collapseId = null
            ): ApnsDeliveryResult {
                return $this->test->recordMockPush($deviceToken, $environment, $bundleId, $payload, $collapseId);
            }
        });
    }

    public function recordMockPush(
        string $deviceToken,
        string $environment,
        string $bundleId,
        array $payload,
        ?string $collapseId = null
    ): ApnsDeliveryResult {
        $this->sentPushes[] = compact('deviceToken', 'environment', 'bundleId', 'payload', 'collapseId');

        if ($this->mockHandler) {
            return ($this->mockHandler)($deviceToken, $environment, $bundleId, $payload, $collapseId);
        }

        return ApnsDeliveryResult::succeeded('mock-apns-id-' . count($this->sentPushes));
    }

    private function createTestSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vender_id')->nullable();
            $table->string('company_name')->nullable();
            $table->string('tru_id')->nullable();
            $table->timestamps();
        });

        Schema::create('trading_names', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('trading_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vender_id')->nullable();
            $table->unsignedBigInteger('trading_name_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->tinyInteger('status')->default(1);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->string('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('contact_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hub_id')->nullable();
            $table->unsignedBigInteger('vender_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vender_id')->nullable();
            $table->unsignedBigInteger('trading_id')->nullable();
            $table->unsignedBigInteger('contact_detail_id')->nullable();
            $table->unsignedBigInteger('job_id')->nullable();
            $table->string('booking_no')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });

        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vender_id')->nullable();
            $table->unsignedBigInteger('trading_id')->nullable();
            $table->unsignedBigInteger('contact_detail_id')->nullable();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vender_id')->nullable();
            $table->unsignedBigInteger('trading_id')->nullable();
            $table->unsignedBigInteger('booking_id')->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });

        Schema::create('booking_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vender_id')->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->string('payment_date')->nullable();
            $table->string('payment_type')->nullable();
            $table->string('payment_method')->nullable();
            $table->string('amount')->nullable();
            $table->string('payment_ref')->nullable();
            $table->string('payment_id')->nullable();
            $table->timestamps();
        });

        (require database_path('migrations/2026_11_17_000001_create_client_notifications_table.php'))->up();
        (require database_path('migrations/2026_12_03_000001_create_client_push_tokens_table.php'))->up();
    }

    private function seedClientWithToken(string $name = 'Alice', string $hexSeed = 'a'): array
    {
        $vendor = User::create(['name' => 'H&H Motors']);
        $client = Client::create(['name' => $name]);
        $contact = ContactDetail::create([
            'hub_id' => $client->id,
            'vender_id' => $vendor->id,
            'name' => $name,
        ]);

        $token = ClientPushToken::create([
            'client_id' => $client->id,
            'platform' => 'ios',
            'device_token' => str_repeat($hexSeed, 64),
            'environment' => 'sandbox',
            'bundle_id' => 'com.motonos.hub',
            'is_active' => true,
            'last_seen_at' => now(),
        ]);

        return [$vendor, $client, $contact, $token];
    }

    public function test_push_token_endpoints_require_client_auth_and_forbid_vendors(): void
    {
        $tokenHex = str_repeat('a', 64);

        $this->postJson('/api/client/push-tokens', ['device_token' => $tokenHex])->assertUnauthorized();
        $this->postJson('/api/client/push-tokens/refresh', ['device_token' => $tokenHex])->assertUnauthorized();
        $this->deleteJson('/api/client/push-tokens', ['device_token' => $tokenHex])->assertUnauthorized();
        $this->postJson('/api/client/logout', ['device_token' => $tokenHex])->assertUnauthorized();

        $vendor = User::create(['name' => 'Vendor']);
        Sanctum::actingAs($vendor);

        $this->postJson('/api/client/push-tokens', ['device_token' => $tokenHex])->assertForbidden();
        $this->postJson('/api/client/push-tokens/refresh', ['device_token' => $tokenHex])->assertForbidden();
        $this->deleteJson('/api/client/push-tokens', ['device_token' => $tokenHex])->assertForbidden();
        $this->postJson('/api/client/logout', ['device_token' => $tokenHex])->assertForbidden();
    }

    public function test_client_can_register_multiple_devices_refresh_unregister_and_logout_with_account_isolation(): void
    {
        $alice = Client::create(['name' => 'Alice']);
        $bob = Client::create(['name' => 'Bob']);

        $token1 = str_repeat('1', 64);
        $token2 = str_repeat('2', 64);
        $token2Rotated = str_repeat('3', 64);

        Sanctum::actingAs($alice);

        $this->postJson('/api/client/push-tokens', [
            'device_token' => $token1,
            'environment' => 'sandbox',
            'device_id' => 'iphone-1',
            'device_name' => 'Alice iPhone',
        ])->assertOk()->assertJsonPath('token.environment', 'sandbox');

        $this->postJson('/api/client/push-tokens', [
            'device_token' => $token2,
            'environment' => 'production',
            'device_id' => 'ipad-1',
        ])->assertOk()->assertJsonPath('token.environment', 'production');

        $this->assertEquals(2, ClientPushToken::where('client_id', $alice->id)->count());

        // Refresh / rotate token2
        $this->postJson('/api/client/push-tokens/refresh', [
            'old_device_token' => $token2,
            'device_token' => $token2Rotated,
            'environment' => 'production',
        ])->assertOk()->assertJsonPath('token.deviceToken', $token2Rotated);

        $this->assertDatabaseMissing('client_push_tokens', ['device_token' => $token2]);
        $this->assertDatabaseHas('client_push_tokens', ['client_id' => $alice->id, 'device_token' => $token2Rotated]);

        // Account isolation: Bob cannot unregister Alice's token1
        Sanctum::actingAs($bob);
        $this->deleteJson('/api/client/push-tokens', ['device_token' => $token1])
            ->assertOk()
            ->assertJsonPath('removed', false);
        $this->assertDatabaseHas('client_push_tokens', ['client_id' => $alice->id, 'device_token' => $token1]);

        // Logout removes Alice's token1 without removing token2Rotated
        Sanctum::actingAs($alice);
        $this->postJson('/api/client/logout', ['device_token' => $token1])->assertOk();
        $this->assertDatabaseMissing('client_push_tokens', ['device_token' => $token1]);
        $this->assertDatabaseHas('client_push_tokens', ['client_id' => $alice->id, 'device_token' => $token2Rotated]);
    }

    public function test_all_five_event_categories_send_ios_push_and_exclude_sensitive_payment_details(): void
    {
        [$vendor, $client, $contact, $token] = $this->seedClientWithToken('Alice', 'a');

        // 1. Provider creates/confirms a booking
        $booking = Booking::create([
            'vender_id' => $vendor->id,
            'trading_id' => 1,
            'contact_detail_id' => $contact->id,
            'status' => 'BOOKED',
        ]);
        $this->assertCount(1, $this->sentPushes);
        $this->assertSame('booking', $this->sentPushes[0]['payload']['relatedEntityType']);
        $this->assertSame((string) $booking->id, $this->sentPushes[0]['payload']['relatedEntityId']);
        $this->assertSame('default', $this->sentPushes[0]['payload']['aps']['sound']);

        // 2. Quotation sent to customer
        $quotation = Quotation::create([
            'vender_id' => $vendor->id,
            'trading_id' => 1,
            'contact_detail_id' => $contact->id,
            'status' => 'SENT',
        ]);
        $this->assertCount(2, $this->sentPushes);
        $this->assertSame('quote', $this->sentPushes[1]['payload']['relatedEntityType']);
        $this->assertSame((string) $quotation->id, $this->sentPushes[1]['payload']['relatedEntityId']);

        // 3. Booking/job customer-visible status change
        $booking->update(['status' => 'IN_PROGRESS', 'job_id' => 10]);
        $this->assertCount(3, $this->sentPushes);
        $this->assertSame('job', $this->sentPushes[2]['payload']['relatedEntityType']);
        $this->assertSame((string) $booking->id, $this->sentPushes[2]['payload']['relatedEntityId']);

        // 4. Invoice issued to customer
        $invoice = Invoice::create([
            'vender_id' => $vendor->id,
            'trading_id' => 1,
            'booking_id' => $booking->id,
            'contact_id' => $contact->id,
            'status' => 'DUE',
        ]);
        $this->assertCount(4, $this->sentPushes);
        $this->assertSame('invoice', $this->sentPushes[3]['payload']['relatedEntityType']);
        $this->assertSame((string) $invoice->id, $this->sentPushes[3]['payload']['relatedEntityId']);

        // 5. Payment confirmed successful (sensitive payment details excluded)
        $transaction = BookingTransaction::create([
            'vender_id' => $vendor->id,
            'contact_id' => $contact->id,
            'invoice_id' => $invoice->id,
            'payment_date' => '2026-12-03',
            'payment_type' => 'Card',
            'payment_method' => 'Visa **** 4242',
            'amount' => '199.99',
            'payment_ref' => 'ch_secret_ref_999',
            'payment_id' => 'pi_secret_123',
        ]);
        $this->assertCount(5, $this->sentPushes);
        $paymentPayload = $this->sentPushes[4]['payload'];
        $encoded = json_encode($paymentPayload);

        $this->assertSame('payment', $paymentPayload['relatedEntityType']);
        $this->assertSame((string) $transaction->id, $paymentPayload['relatedEntityId']);
        $this->assertStringNotContainsString('4242', $encoded);
        $this->assertStringNotContainsString('199.99', $encoded);
        $this->assertStringNotContainsString('ch_secret_ref_999', $encoded);
        $this->assertStringNotContainsString('pi_secret_123', $encoded);

        // Verify notification ID matches /client/notifications history
        $latestNotif = ClientNotification::latest('id')->first();
        $this->assertSame((string) $latestNotif->id, $paymentPayload['notificationId']);
    }

    public function test_account_isolation_for_push_delivery_and_after_commit_queueing(): void
    {
        Queue::fake();

        [$vendor, $alice, $aliceContact, $aliceToken] = $this->seedClientWithToken('Alice', 'a');
        [, $bob, , $bobToken] = $this->seedClientWithToken('Bob', 'b');

        DB::beginTransaction();
        Booking::create([
            'vender_id' => $vendor->id,
            'trading_id' => 1,
            'contact_detail_id' => $aliceContact->id,
            'status' => 'BOOKED',
        ]);
        // Must not dispatch before transaction commits
        Queue::assertNothingPushed();
        DB::commit();

        Queue::assertPushed(SendClientIosPushNotificationJob::class, 1);

        // Execute queued job synchronously and verify only Alice's token receives it
        $notif = ClientNotification::firstOrFail();
        (new SendClientIosPushNotificationJob($notif->id))->handle($this->app->make(IosPushTransport::class));

        $this->assertCount(1, $this->sentPushes);
        $this->assertSame($aliceToken->device_token, $this->sentPushes[0]['deviceToken']);
        $this->assertNotSame($bobToken->device_token, $this->sentPushes[0]['deviceToken']);
    }

    public function test_duplicate_events_and_job_retries_do_not_send_duplicate_pushes(): void
    {
        [$vendor, $client, $contact, $token] = $this->seedClientWithToken('Alice', 'a');

        $booking = Booking::create([
            'vender_id' => $vendor->id,
            'trading_id' => 1,
            'contact_detail_id' => $contact->id,
            'status' => 'BOOKED',
        ]);
        // Duplicate call within 30s should be deduplicated
        \Modules\ClientHub\Services\ClientNotificationService::notifyForBooking($booking);

        $this->assertEquals(1, ClientNotification::count());
        $this->assertCount(1, $this->sentPushes);

        // Retrying the job manually must NOT send a second push for the same notification+token
        $notif = ClientNotification::firstOrFail();
        (new SendClientIosPushNotificationJob($notif->id))->handle($this->app->make(IosPushTransport::class));
        $this->assertCount(1, $this->sentPushes);
    }

    public function test_transient_failure_retries_and_invalid_token_is_disabled(): void
    {
        [$vendor, $client, $contact, $badToken] = $this->seedClientWithToken('Alice', 'd');
        $goodToken = ClientPushToken::create([
            'client_id' => $client->id,
            'platform' => 'ios',
            'device_token' => str_repeat('e', 64),
            'environment' => 'production',
            'bundle_id' => 'com.motonos.hub',
            'is_active' => true,
        ]);

        // 1. Transient failure on goodToken, permanent invalid token on badToken
        $attempt = 0;
        $this->mockHandler = function (string $deviceToken) use (&$attempt, $badToken) {
            if ($deviceToken === $badToken->device_token) {
                return ApnsDeliveryResult::invalidToken(410, 'Unregistered');
            }
            $attempt++;
            if ($attempt === 1) {
                return ApnsDeliveryResult::transientFailure(503, 'ServiceUnavailable');
            }
            return ApnsDeliveryResult::succeeded('apns-ok-after-retry');
        };

        $notif = ClientNotification::create([
            'client_id' => $client->id,
            'title' => 'Booking update',
            'message' => 'H&H Motors has changed your booking status to Booked.',
            'type' => 'booking_update',
            'related_entity_type' => 'booking',
            'related_entity_id' => '99',
        ]);

        // First attempt: badToken disabled, goodToken throws transient error
        try {
            (new SendClientIosPushNotificationJob($notif->id))->handle($this->app->make(IosPushTransport::class));
            $this->fail('Expected RuntimeException on transient APNs failure.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ServiceUnavailable', $e->getMessage());
        }

        $badToken->refresh();
        $this->assertFalse($badToken->is_active);
        $this->assertSame('Unregistered', $badToken->disable_reason);
        $this->assertNotNull($badToken->disabled_at);

        // Second attempt (retry): only goodToken is attempted and succeeds
        (new SendClientIosPushNotificationJob($notif->id))->handle($this->app->make(IosPushTransport::class));

        $goodDelivery = ClientPushDelivery::where('client_push_token_id', $goodToken->id)->firstOrFail();
        $this->assertSame('sent', $goodDelivery->status);
        $this->assertSame('apns-ok-after-retry', $goodDelivery->apns_id);
        $this->assertSame(2, $goodDelivery->attempts);
    }
}
