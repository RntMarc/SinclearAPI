<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\UserActivityService;

final class UserActivityServiceTest extends TestCase
{
    public function testNormalizeTrackablePathStripsApiPrefix(): void
    {
        self::assertSame('/forum/posts', UserActivityService::normalizeTrackablePath('/api/v2/forum/posts'));
        self::assertSame('/home', UserActivityService::normalizeTrackablePath('/home'));
        self::assertSame('/', UserActivityService::normalizeTrackablePath('/api/v2'));
    }

    public function testNormalizeTrackablePathExcludesBackgroundEndpoints(): void
    {
        self::assertNull(UserActivityService::normalizeTrackablePath('/api/v2/notifications/poll'));
        self::assertNull(UserActivityService::normalizeTrackablePath('/notifications/unread-count'));
        self::assertNull(UserActivityService::normalizeTrackablePath('/api/v2/user/activity'));
        self::assertNull(UserActivityService::normalizeTrackablePath('/api/v2/chat/presence/user-1'));
        self::assertNull(UserActivityService::normalizeTrackablePath('/api/v2/auth/refresh'));
        self::assertNull(UserActivityService::normalizeTrackablePath('/api/v2/webhooks/github'));
    }

    public function testNormalizeTrackablePathTruncatesToColumnLength(): void
    {
        $longPath = '/api/v2/forum/posts/' . str_repeat('a', 150);
        $normalized = UserActivityService::normalizeTrackablePath($longPath);

        self::assertNotNull($normalized);
        self::assertSame(UserActivityService::MAX_ENDPOINT_LENGTH, mb_strlen($normalized));
    }

    public function testFormatTimestampReturnsUtcRfc3339(): void
    {
        self::assertSame(
            '2026-12-23T16:30:00Z',
            UserActivityService::formatTimestamp('2026-12-23 16:30:00.000'),
        );
        self::assertNull(UserActivityService::formatTimestamp(null));
    }
}
