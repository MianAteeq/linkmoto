<?php

namespace App\Http\Controllers;

use App\Models\Commercial\BusinessStripeAccount;
use App\Services\Commercial\ConnectSettlementService;
use App\Services\Commercial\StripeConnect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

class CommercialConnectWebhookController extends Controller
{
    public function __invoke(Request $request, StripeConnect $connect)
    {
        $secret = (string) config('commercial_connect.secret');
        abort_unless(config('commercial_connect.enabled') && str_starts_with($secret, 'whsec_'), 503);
        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (SignatureVerificationException | UnexpectedValueException $exception) {
            abort(400, 'Invalid Stripe signature.');
        }
        abort_unless(config('commercial_connect.mode') === 'test' && !$event->livemode
            && $event->api_version === config('commercial_billing.api_version'), 400);
        $object = $event->data->object;
        $accountScoped = in_array($event->type, ['account.updated', 'capability.updated'], true);
        $financial = in_array($event->type, ConnectSettlementService::EVENTS, true);
        if (!$accountScoped && !$financial) {
            return response()->json(['received' => true]);
        }
        $accountId = $event->type === 'account.updated' ? $object->id : (string) ($object->account ?? $event->account ?? '');
        if ($accountScoped) {
            // Capability events must describe the account the platform already knows about. A money event is
            // not checked the same way: it arrives against the platform, with the connected account only inside
            // the object, and the settlement service resolves the Business from that instead.
            abort_unless(is_string($accountId) && $accountId !== '' && $accountId === $event->account, 400, 'Invalid connected account context.');
        }

        DB::transaction(function () use ($event, $accountId, $connect, $financial) {
            if (!DB::table('commercial_connect_events')->insertOrIgnore([
                'stripe_event_id' => $event->id, 'stripe_account_id' => $accountId ?: null,
                'type' => $event->type, 'processed_at' => now(),
            ])) {
                return;
            }
            if ($financial) {
                // Gap A: the platform fee on a Hub payment had no ledger. Amounts come from a fresh retrieval
                // inside the service, never from this payload, and nothing is written while the gate is closed.
                app(ConnectSettlementService::class)->project($connect->client(), $event);

                return;
            }
            $account = BusinessStripeAccount::where('stripe_account_id', $accountId)->first();
            if ($account) {
                $connect->refresh($account);
            }
        }, 3);

        return response()->json(['received' => true]);
    }
}
