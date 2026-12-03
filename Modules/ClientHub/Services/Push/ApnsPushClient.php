<?php

namespace Modules\ClientHub\Services\Push;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

class ApnsPushClient implements IosPushTransport
{
    private const INVALID_TOKEN_REASONS = [
        'BadDeviceToken',
        'Unregistered',
        'DeviceTokenNotForTopic',
    ];

    private const TRANSIENT_STATUS_CODES = [429, 500, 502, 503, 504];

    public function send(
        string $deviceToken,
        string $environment,
        string $bundleId,
        array $payload,
        ?string $collapseId = null
    ): ApnsDeliveryResult {
        $config = config('services.apns', []);

        if (empty($config['enabled'])) {
            return ApnsDeliveryResult::permanentFailure(0, 'APNs delivery is disabled (APNS_ENABLED=false).');
        }

        $jwt = $this->getBearerToken($config);
        $host = $environment === 'sandbox'
            ? 'https://api.sandbox.push.apple.com'
            : 'https://api.push.apple.com';
        $url = "{$host}/3/device/" . urlencode($deviceToken);

        $headers = [
            'authorization: bearer ' . $jwt,
            'apns-topic: ' . ($bundleId ?: ($config['bundle_id'] ?? 'com.motonos.hub')),
            'apns-push-type: alert',
            'apns-priority: 10',
            'content-type: application/json',
        ];
        if (!empty($collapseId)) {
            $headers[] = 'apns-collapse-id: ' . $collapseId;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ApnsDeliveryResult::transientFailure(0, 'Failed to initialize cURL for APNs.');
        }

        $responseHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2_0,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int) ($config['timeout'] ?? 10),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$responseHeaders) {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);

        $body = curl_exec($ch);
        $curlError = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $statusCode === 0) {
            return ApnsDeliveryResult::transientFailure(0, $curlError ?: 'APNs network error');
        }

        if ($statusCode === 200) {
            return ApnsDeliveryResult::succeeded($responseHeaders['apns-id'] ?? null);
        }

        $decoded = json_decode((string) $body, true);
        $reason = is_array($decoded) && !empty($decoded['reason'])
            ? (string) $decoded['reason']
            : ('HTTP ' . $statusCode);

        if (in_array($reason, self::INVALID_TOKEN_REASONS, true) || $statusCode === 410) {
            return ApnsDeliveryResult::invalidToken($statusCode, $reason);
        }

        if (in_array($statusCode, self::TRANSIENT_STATUS_CODES, true)) {
            return ApnsDeliveryResult::transientFailure($statusCode, $reason);
        }

        return ApnsDeliveryResult::permanentFailure($statusCode, $reason);
    }

    private function getBearerToken(array $config): string
    {
        $keyId = (string) ($config['key_id'] ?? '');
        $teamId = (string) ($config['team_id'] ?? '');
        if ($keyId === '' || $teamId === '') {
            throw new RuntimeException('APNs key_id and team_id must be configured.');
        }

        $cacheKey = 'apns_jwt_' . md5($teamId . ':' . $keyId);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $privateKeyPem = $this->resolvePrivateKey($config);
        $header = $this->base64UrlEncode(json_encode(['alg' => 'ES256', 'kid' => $keyId]));
        $claims = $this->base64UrlEncode(json_encode(['iss' => $teamId, 'iat' => time()]));
        $unsigned = "{$header}.{$claims}";

        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            throw new RuntimeException('Invalid APNs private key.');
        }

        $derSignature = '';
        if (!openssl_sign($unsigned, $derSignature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign APNs JWT.');
        }

        $rawSignature = $this->derToRawSignature($derSignature);
        $jwt = $unsigned . '.' . $this->base64UrlEncode($rawSignature);

        // Apple accepts tokens up to 60 minutes; cache for 50 minutes.
        Cache::put($cacheKey, $jwt, now()->addMinutes(50));

        return $jwt;
    }

    private function resolvePrivateKey(array $config): string
    {
        $inline = (string) ($config['private_key'] ?? '');
        if ($inline !== '') {
            return str_replace('\n', "\n", $inline);
        }

        $path = (string) ($config['private_key_path'] ?? '');
        if ($path !== '') {
            $resolved = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path)
                ? $path
                : base_path($path);
            if (is_file($resolved)) {
                $contents = file_get_contents($resolved);
                if ($contents !== false) {
                    return $contents;
                }
            }
        }

        throw new RuntimeException('APNs private key is not configured.');
    }

    private function derToRawSignature(string $der): string
    {
        $pos = 0;
        if (ord($der[$pos++]) !== 0x30) {
            throw new RuntimeException('Invalid DER signature sequence.');
        }
        $seqLen = ord($der[$pos++]);
        if ($seqLen & 0x80) {
            $pos += ($seqLen & 0x7F);
        }
        if (ord($der[$pos++]) !== 0x02) {
            throw new RuntimeException('Invalid DER signature R integer.');
        }
        $rLen = ord($der[$pos++]);
        $r = substr($der, $pos, $rLen);
        $pos += $rLen;

        if (ord($der[$pos++]) !== 0x02) {
            throw new RuntimeException('Invalid DER signature S integer.');
        }
        $sLen = ord($der[$pos++]);
        $s = substr($der, $pos, $sLen);

        $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
        $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);

        return substr($r, -32) . substr($s, -32);
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
