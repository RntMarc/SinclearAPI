<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\NotificationPreferenceService;

final class AnnouncementNotificationTypeTest extends TestCase
{
    public function testAnnouncementIsNotConfigurable(): void
    {
        self::assertNotContains('announcement', NotificationPreferenceService::KNOWN_TYPES);
    }
}
