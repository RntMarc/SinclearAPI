<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Games\Siege;

use RuntimeException;

/**
 * Fehler bei Aufrufen der stats.cc Rainbow Six Siege API.
 */
final class SiegeApiException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly ?string $errorKind = null,
        public readonly ?int $retryAfter = null,
        public readonly ?string $requestId = null,
        string $message = 'siege_api_error',
    ) {
        parent::__construct($message, $status);
    }

    public function isQuotaExceeded(): bool
    {
        return $this->status === 429 && $this->errorKind === 'quota_exceeded';
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429 && $this->errorKind !== 'quota_exceeded';
    }

    public function isProfileNotAllowed(): bool
    {
        return $this->status === 403 && $this->errorKind === 'profile_not_allowed';
    }
}
