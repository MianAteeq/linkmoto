<?php

namespace Modules\ClientHub\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use Modules\ClientHub\Entities\ClientNotification;
use Modules\ClientHub\Entities\ClientPushDelivery;
use Modules\ClientHub\Entities\ClientPushToken;

class SendClientAndroidPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 60, 180];

    public function __construct(public readonly int $clientNotificationId)
    {
    }

    public function handle(): void
    {
        $notification = ClientNotification::find($this->clientNotificationId);
        if (!$notification) {
            return;
        }

        $tokens = ClientPushToken::where('client_id', $notification->client_id)
            ->activeAndroid()
            ->get();

        if ($tokens->isEmpty()) {
            return;
        }

        $messaging = app('firebase.messaging');

        $fcmNotification = Notification::create(
            (string) ($notification->title ?: 'Motonos Hub Update'),
            (string) ($notification->message ?: '')
        );

        $androidConfig = AndroidConfig::fromArray([
            'priority' => 'high',
            'notification' => [
                'channel_id' => 'motonos_updates',
                'sound' => 'default',
            ],
        ]);

        $data = [
            'notificationId' => (string) $notification->id,
            'title' => (string) ($notification->title ?: 'Motonos Hub Update'),
            'body' => (string) ($notification->message ?: ''),
            'type' => (string) $notification->type,
            'relatedEntityType' => (string) ($notification->related_entity_type ?? ''),
            'relatedEntityId' => (string) ($notification->related_entity_id ?? ''),
            'actionRoute' => (string) ($notification->action_route ?? ''),
            'actionParams' => $notification->action_params ? json_encode($notification->action_params) : '',
        ];

        foreach ($tokens as $token) {
            $delivery = ClientPushDelivery::firstOrCreate(
                [
                    'client_notification_id' => $notification->id,
                    'client_push_token_id' => $token->id,
                ],
                [
                    'status' => 'pending',
                    'attempts' => 0,
                ]
            );

            if (in_array($delivery->status, ['sent', 'disabled'], true)) {
                continue;
            }

            $delivery->attempts = $delivery->attempts + 1;

            try {
                $message = CloudMessage::withTarget('token', $token->device_token)
                    ->withNotification($fcmNotification)
                    ->withAndroidConfig($androidConfig)
                    ->withData($data);

                $messaging->send($message);

                $delivery->status = 'sent';
                $delivery->sent_at = now();
                $delivery->last_error = null;
                $delivery->save();
            } catch (NotFound $e) {
                $token->is_active = false;
                $token->disabled_at = now();
                $token->disable_reason = 'FCM token unregistered';
                $token->save();

                $delivery->status = 'disabled';
                $delivery->last_error = substr($e->getMessage(), 0, 250);
                $delivery->save();
            } catch (\Throwable $e) {
                $delivery->status = 'failed';
                $delivery->last_error = substr($e->getMessage(), 0, 250);
                $delivery->save();

                Log::warning('FCM Android push failed', [
                    'client_notification_id' => $notification->id,
                    'client_push_token_id' => $token->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
