<?php

namespace Modules\ClientHub\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Modules\ClientHub\Entities\Client;
use Modules\ClientHub\Entities\ClientPushToken;

class PushTokenController extends Controller
{
    private function authClient(Request $request): Client
    {
        abort_unless($request->user() instanceof Client, 403);
        return $request->user();
    }

    /**
     * Register or update a push device token (iOS APNs or Android FCM) for the authenticated client.
     */
    public function register(Request $request)
    {
        $client = $this->authClient($request);

        $platform = strtolower((string) $request->input('platform', 'ios'));
        $defaultBundleId = $platform === 'android'
            ? 'com.motonoshub'
            : config('services.apns.bundle_id', 'com.motonos.hub');

        $input = [
            'device_token' => $request->input('device_token', $request->input('deviceToken')),
            'environment' => $request->input('environment', config('services.apns.default_environment', 'production')),
            'bundle_id' => $request->input('bundle_id', $request->input('bundleId', $defaultBundleId)),
            'device_id' => $request->input('device_id', $request->input('deviceId')),
            'device_name' => $request->input('device_name', $request->input('deviceName')),
            'app_version' => $request->input('app_version', $request->input('appVersion')),
            'platform' => $platform,
        ];

        $tokenRules = $platform === 'android'
            ? ['required', 'string', 'min:20', 'max:512']
            : ['required', 'string', 'min:32', 'max:255', 'regex:/^[A-Fa-f0-9]+$/'];

        $validator = Validator::make($input, [
            'platform' => ['required', 'in:ios,android'],
            'device_token' => $tokenRules,
            'environment' => ['required', 'in:sandbox,production'],
            'bundle_id' => ['required', 'string', 'max:128'],
            'device_id' => ['nullable', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:128'],
            'app_version' => ['nullable', 'string', 'max:32'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $normalizedToken = $platform === 'ios'
            ? strtolower(trim((string) $input['device_token']))
            : trim((string) $input['device_token']);

        $record = ClientPushToken::updateOrCreate(
            [
                'platform' => $platform,
                'device_token' => $normalizedToken,
            ],
            [
                'client_id' => $client->id,
                'environment' => $input['environment'],
                'bundle_id' => $input['bundle_id'],
                'device_id' => $input['device_id'],
                'device_name' => $input['device_name'],
                'app_version' => $input['app_version'],
                'is_active' => true,
                'last_seen_at' => now(),
                'disabled_at' => null,
                'disable_reason' => null,
            ]
        );

        return response()->json([
            'status' => true,
            'message' => 'Push token registered.',
            'token' => $record->toApiArray(),
        ]);
    }

    /**
     * Refresh or rotate an existing push device token.
     */
    public function refresh(Request $request)
    {
        $client = $this->authClient($request);

        $platform = strtolower((string) $request->input('platform', 'ios'));
        $defaultBundleId = $platform === 'android'
            ? 'com.motonoshub'
            : config('services.apns.bundle_id', 'com.motonos.hub');

        $oldToken = $request->input('old_device_token', $request->input('oldDeviceToken'));
        $newToken = $request->input('device_token', $request->input('deviceToken'));

        $input = [
            'platform' => $platform,
            'old_device_token' => $oldToken,
            'device_token' => $newToken,
            'environment' => $request->input('environment', config('services.apns.default_environment', 'production')),
            'bundle_id' => $request->input('bundle_id', $request->input('bundleId', $defaultBundleId)),
            'device_id' => $request->input('device_id', $request->input('deviceId')),
            'device_name' => $request->input('device_name', $request->input('deviceName')),
            'app_version' => $request->input('app_version', $request->input('appVersion')),
        ];

        $tokenRules = $platform === 'android'
            ? ['required', 'string', 'min:20', 'max:512']
            : ['required', 'string', 'min:32', 'max:255', 'regex:/^[A-Fa-f0-9]+$/'];
        $oldTokenRules = $platform === 'android'
            ? ['nullable', 'string', 'min:20', 'max:512']
            : ['nullable', 'string', 'min:32', 'max:255', 'regex:/^[A-Fa-f0-9]+$/'];

        $validator = Validator::make($input, [
            'platform' => ['required', 'in:ios,android'],
            'old_device_token' => $oldTokenRules,
            'device_token' => $tokenRules,
            'environment' => ['required', 'in:sandbox,production'],
            'bundle_id' => ['required', 'string', 'max:128'],
            'device_id' => ['nullable', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:128'],
            'app_version' => ['nullable', 'string', 'max:32'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $normalizedNew = $platform === 'ios'
            ? strtolower(trim((string) $input['device_token']))
            : trim((string) $input['device_token']);

        if (!empty($input['old_device_token'])) {
            $normalizedOld = $platform === 'ios'
                ? strtolower(trim((string) $input['old_device_token']))
                : trim((string) $input['old_device_token']);
            if ($normalizedOld !== $normalizedNew) {
                ClientPushToken::where('client_id', $client->id)
                    ->where('platform', $platform)
                    ->where('device_token', $normalizedOld)
                    ->delete();
            }
        }

        $record = ClientPushToken::updateOrCreate(
            [
                'platform' => $platform,
                'device_token' => $normalizedNew,
            ],
            [
                'client_id' => $client->id,
                'environment' => $input['environment'],
                'bundle_id' => $input['bundle_id'],
                'device_id' => $input['device_id'],
                'device_name' => $input['device_name'],
                'app_version' => $input['app_version'],
                'is_active' => true,
                'last_seen_at' => now(),
                'disabled_at' => null,
                'disable_reason' => null,
            ]
        );

        return response()->json([
            'status' => true,
            'message' => 'Push token refreshed.',
            'token' => $record->toApiArray(),
        ]);
    }

    /**
     * Unregister a device token from the authenticated client account.
     */
    public function unregister(Request $request)
    {
        $client = $this->authClient($request);

        $platform = strtolower((string) $request->input('platform', 'ios'));
        $deviceToken = $request->input('device_token', $request->input('deviceToken'));
        $validator = Validator::make(['device_token' => $deviceToken], [
            'device_token' => ['required', 'string', 'max:512'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $normalized = $platform === 'ios'
            ? strtolower(trim((string) $deviceToken))
            : trim((string) $deviceToken);
        $deleted = ClientPushToken::where('client_id', $client->id)
            ->where('platform', $platform)
            ->where('device_token', $normalized)
            ->delete();

        return response()->json([
            'status' => true,
            'removed' => $deleted > 0,
            'message' => $deleted > 0
                ? 'Push token unregistered.'
                : 'No matching push token found for this account.',
        ]);
    }

    /**
     * Logout the authenticated client and remove the device's push token association.
     */
    public function logout(Request $request)
    {
        $client = $this->authClient($request);

        $platform = strtolower((string) $request->input('platform', ''));
        $deviceToken = $request->input('device_token', $request->input('deviceToken'));
        if (!empty($deviceToken)) {
            $trimmed = trim((string) $deviceToken);
            $query = ClientPushToken::where('client_id', $client->id);
            if ($platform === 'ios' || $platform === 'android') {
                $query->where('platform', $platform)
                    ->where('device_token', $platform === 'ios' ? strtolower($trimmed) : $trimmed);
            } else {
                $query->whereIn('device_token', [$trimmed, strtolower($trimmed)]);
            }
            $query->delete();
        }

        if (method_exists($client, 'currentAccessToken') && $client->currentAccessToken()) {
            $client->currentAccessToken()->delete();
        }

        return response()->json([
            'status' => true,
            'message' => 'Logged out successfully.',
        ]);
    }
}
