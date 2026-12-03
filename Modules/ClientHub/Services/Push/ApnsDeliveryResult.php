<?php

namespace Modules\ClientHub\Services\Push;

class ApnsDeliveryResult
{
    public function __construct(
        public readonly bool $success,
        public readonly int $statusCode,
        public readonly ?string $apnsId = null,
        public readonly ?string $reason = null,
        public readonly bool $isInvalidToken = false,
        public readonly bool $isTransient = false,
    ) {
    }

    public static function succeeded(?string $apnsId = null): self
    {
        return new self(
            success: true,
            statusCode: 200,
            apnsId: $apnsId,
        );
    }

    public static function invalidToken(int $statusCode, string $reason): self
    {
        return new self(
            success: false,
            statusCode: $statusCode,
            reason: $reason,
            isInvalidToken: true,
            isTransient: false,
        );
    }

    public static function transientFailure(int $statusCode, string $reason): self
    {
        return new self(
            success: false,
            statusCode: $statusCode,
            reason: $reason,
            isInvalidToken: false,
            isTransient: true,
        );
    }

    public static function permanentFailure(int $statusCode, string $reason): self
    {
        return new self(
            success: false,
            statusCode: $statusCode,
            reason: $reason,
            isInvalidToken: false,
            isTransient: false,
        );
    }
}
