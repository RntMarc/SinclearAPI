<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Cron\CronTaskInterface;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredOtpTokensTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredStoriesTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredTokensTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupOldDirectMessagesTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupOldNotificationsTask;
use Sinclear\Api\Services\Cron\Tasks\PtRefreshStaleLegsTask;

final class CleanupCronTasksMetadataTest extends TestCase
{
    public function testCleanupTasksHaveUniqueNamesAndValidIntervals(): void
    {
        /** @var list<CronTaskInterface> $tasks */
        $tasks = [
            new CleanupExpiredOtpTokensTask(),
            new CleanupExpiredTokensTask(),
            new CleanupExpiredStoriesTask(),
            new CleanupOldNotificationsTask(),
            new CleanupOldDirectMessagesTask(),
            new PtRefreshStaleLegsTask(),
        ];

        $names = [];
        foreach ($tasks as $task) {
            $name = $task->getName();
            $this->assertNotSame('', $name);
            $this->assertNotSame('', trim($task->getDescription()));
            $this->assertGreaterThan(0, $task->getIntervalSeconds());
            $this->assertNotContains($name, $names, "Duplicate cron task name: $name");
            $names[] = $name;
        }

        $this->assertSame('cleanup_expired_tokens', (new CleanupExpiredTokensTask())->getName());
        $this->assertSame(86400, (new CleanupExpiredTokensTask())->getIntervalSeconds());
        $this->assertSame('cleanup_expired_stories', (new CleanupExpiredStoriesTask())->getName());
        $this->assertSame(86400, (new CleanupExpiredStoriesTask())->getIntervalSeconds());
        $this->assertSame('cleanup_notifications', (new CleanupOldNotificationsTask())->getName());
        $this->assertSame(86400, (new CleanupOldNotificationsTask())->getIntervalSeconds());
    }
}
