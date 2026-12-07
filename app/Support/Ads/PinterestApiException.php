<?php

namespace App\Support\Ads;

/**
 * A Pinterest API v5 failure. The message is already readable for the
 * seller; the HTTP status and Pinterest's numeric error code are kept for
 * the log.
 */
class PinterestApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly ?string $errorCode = null)
    {
        parent::__construct($message, $status);
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    /** Token revoked / expired, or the Pinterest user lost access. */
    public function isAuthError(): bool
    {
        return $this->status === 401;
    }
}
