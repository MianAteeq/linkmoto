<?php

namespace Modules\ClientHub\Services\Push;

interface IosPushTransport
{
    /**
     * Send an alert push notification to an iOS device token.
     *
     * @param string $deviceToken Hex-encoded APNs device token
     * @param string $environment 'sandbox' or 'production'
     * @param string $bundleId    APNs topic (e.g. 'com.motonos.hub')
     * @param array  $payload     Full APNs JSON payload including 'aps' and custom keys
     * @param string|null $collapseId Optional apns-collapse-id header
     */
    public function send(
        string $deviceToken,
        string $environment,
        string $bundleId,
        array $payload,
        ?string $collapseId = null
    ): ApnsDeliveryResult;
}
