<?php

namespace Sinclear\Api\Services;

use Sinclear\Api\Repository\UserActivityRepository;

final readonly class UserActivityService
{
    public function __construct(
        private UserActivityRepository $activityRepo,
    ) {}

    private const string BASE_PATH_PREFIX = '/api/v2';

    public const int MAX_ENDPOINT_LENGTH = 100;

    /** @var list<string> */
    public const array EXCLUDED_PATHS = [
        '/auth/refresh',
        '/auth/token',
        '/chat/centrifugo/token',
        '/notifications/poll',
        '/notifications/unread-count',
        '/centrifugo/subscribe',
        '/centrifugo/publish',
        '/user/activity',
        '/chat/presence',
        '/webhooks/',
    ];

    /**
     * Normalize and filter a request path for UserActivity tracking.
     *
     * Strips an optional `/api/v2` base path prefix, returns `null` for
     * background/infra endpoints, and truncates to the column width.
     */
    public static function normalizeTrackablePath(string $path): ?string
    {
        if (str_starts_with($path, self::BASE_PATH_PREFIX . '/')) {
            $path = substr($path, strlen(self::BASE_PATH_PREFIX));
        } elseif ($path === self::BASE_PATH_PREFIX) {
            $path = '/';
        }

        foreach (self::EXCLUDED_PATHS as $excluded) {
            if (str_starts_with($path, $excluded)) {
                return null;
            }
        }

        return mb_substr($path, 0, self::MAX_ENDPOINT_LENGTH);
    }

    /**
     * Format a DB datetime string as RFC 3339 in UTC (`Z`).
     */
    public static function formatTimestamp(?string $value): ?string
    {
        $instant = \Sinclear\Api\Support\DateTimeValue::fromDatabase($value);
        if ($instant === null) {
            return null;
        }

        return \Sinclear\Api\Support\DateTimeValue::formatInstant($instant, new \DateTimeZone('UTC'));
    }

    /**
     * Best-effort tracking of an authenticated user request.
     */
    public function track(string $userId, string $path): void
    {
        $normalized = self::normalizeTrackablePath($path);
        if ($normalized === null) {
            return;
        }

        try {
            $this->activityRepo->updateActivity($userId, $normalized);
        } catch (\Throwable) {
            // Silent: activity tracking is best-effort, never break the request.
        }
    }

    /**
     * Get last known activity for a single user.
     *
     * @return array{lastActiveAt: string, lastActiveEndpoint: ?string}|null
     */
    public function getLastActive(string $userId): ?array
    {
        return $this->activityRepo->getLastActive($userId);
    }

    /**
     * Get last known activity for multiple users in bulk.
     *
     * @param list<string> $userIds
     * @return array<string, array{lastActiveAt: string, lastActiveEndpoint: ?string}>
     */
    public function getBulkLastActive(array $userIds): array
    {
        return $this->activityRepo->getBulkLastActive($userIds);
    }
}
