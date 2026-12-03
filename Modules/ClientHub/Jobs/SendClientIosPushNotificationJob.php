<?php

namespace Modules\ClientHub\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\ClientHub\Entities\ClientNotification;
use Modules\ClientHub\Entities\ClientPushDelivery;
use Modules\ClientHub\Entities\ClientPushToken;
use Modules\ClientHub\Services\Push\IosPushTransport;
use RuntimeException;

class SendClientIosPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 60, 180];

    public function __construct(public readonly int $clientNotificationId)
    {
    }

    public function handle(IosPushTransport $transport): void
    {
        $notification = ClientNotification::find($this->clientNotificationId);
        if (!$notification) {
            return;
        }

        $tokens = ClientPushToken::where('client_id', $notification->client_id)
            ->activeIos()
            ->get();

        if ($tokens->isEmpty()) {
            return;
        }

        $unreadBadge = ClientNotification::where('client_id', $notification->client_id)
            ->unread()
            ->count();

        $payload = [
            'aps' => [
                'alert' => [
                    'title' => (string) $notification->title,
                    'body' => (string) $notification->message,
                ],
                'sound' => 'default',
                'badge' => $unreadBadge,
            ],
            'notificationId' => (string) $notification->id,
            'type' => (string) $notification->type,
            'relatedEntityType' => $notification->related_entity_type,
            'relatedEntityId' => $notification->related_entity_id,
            'actionRoute' => $notification->action_route,
            'actionParams' => $notification->action_params,
        ];

        $transientErrors = [];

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
                $result = $transport->send(
                    $token->device_token,
                    $token->environment,
                    $token->bundle_id ?: config('services.apns.bundle_id', 'com.motonos.hub'),
                    $payload,
                    'client-notification-' . $notification->id
                );
            } catch (\Throwable $e) {
                $delivery->status = 'failed';
                $delivery->last_error = substr($e->getMessage(), 0, 250);
                $delivery->save();
                $transientErrors[] = $e->getMessage();
                continue;
            }

            if ($result->success) {
                $delivery->status = 'sent';
                $delivery->apns_id = $result->apnsId;
                $delivery->last_error = null;
                $delivery->sent_at = now();
                $delivery->save();
                continue;
            }

            if ($result->isInvalidToken) {
                $token->is_active = false;
                $token->disabled_at = now();
                $token->disable_reason = substr((string) ($result->reason ?: 'InvalidToken'), 0, 120);
                $token->save();

                $delivery->status = 'disabled';
                $delivery->last_error = substr((string) ($result->reason ?: 'InvalidToken'), 0, 250);
                $delivery->save();
                continue;
            }

            if ($result->isTransient) {
                $delivery->status = 'failed';
                $delivery->last_error = substr((string) ($result->reason ?: 'Transient APNs error'), 0, 250);
                $delivery->save();
                $transientErrors[] = $result->reason ?: 'Transient APNs error';
                continue;
            }

            $delivery->status = 'failed';
            $delivery->last_error = substr((string) ($result->reason ?: 'APNs delivery failed'), 0, 250);
            $delivery->save();
            Log::warning('Permanent iOS push failure', [
                'client_notification_id' => $notification->id,
                'client_push_token_id' => $token->id,
                'status_code' => $result->statusCode,
                'reason' => $result->reason,
            ]);
        }

        if (!empty($transientErrors)) {
            throw new RuntimeException('Transient APNs delivery failure: ' . $transientErrors[0]);
        }
    }
}
