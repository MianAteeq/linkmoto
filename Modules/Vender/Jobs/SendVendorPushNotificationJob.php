<?php

namespace Modules\Vender\Jobs;

use App\Models\User;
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

class SendVendorPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 60, 180];

    public function __construct(
        public readonly int $venderId,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
    ) {
    }

    public function handle(): void
    {
        $tokens = User::where(function ($query) {
            $query->where('id', $this->venderId)
                ->orWhere('vender_id', $this->venderId);
        })
            ->whereNotNull('token')
            ->where('token', '!=', '')
            ->pluck('token')
            ->map(fn ($t) => trim((string) $t))
            ->filter()
            ->unique()
            ->values();

        if ($tokens->isEmpty()) {
            return;
        }

        $messaging = app('firebase.messaging');
        $notification = Notification::create($this->title, $this->body);
        $androidConfig = AndroidConfig::fromArray([
            'priority' => 'high',
            'notification' => [
                'sound' => 'default',
            ],
        ]);
        $payloadData = array_merge([
            'title' => $this->title,
            'body' => $this->body,
        ], array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $this->data));

        foreach ($tokens as $fcmToken) {
            try {
                $message = CloudMessage::withTarget('token', $fcmToken)
                    ->withNotification($notification)
                    ->withAndroidConfig($androidConfig)
                    ->withData($payloadData);

                $messaging->send($message);
            } catch (NotFound $e) {
                User::where('token', $fcmToken)->update(['token' => null]);
            } catch (\Throwable $e) {
                Log::warning('FCM Vendor push failed', [
                    'vender_id' => $this->venderId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
