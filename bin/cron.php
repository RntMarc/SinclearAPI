#!/usr/bin/env php
<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Sinclear\Api\Services\Cron\CronScheduler;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredOtpTokensTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredRefreshTokensTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredStoriesTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredTokensTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredJtiBlacklistTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupArcadeSessionsTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupOldDirectMessagesTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupOldLocationSharingTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupOldNotificationsTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExternalDataCacheTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupStalePushSubscriptionsTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupMediaThumbnailsTask;
use Sinclear\Api\Services\Cron\Tasks\PtRefreshStaleLegsTask;
use Sinclear\Api\Services\Cron\Tasks\PollDeadlineTask;
use Sinclear\Api\Services\Cron\Tasks\GameStatsRefreshTask;
use Sinclear\Api\Services\Cron\Tasks\AnnouncementNotificationTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupForumPostsTask;
use Sinclear\Api\Services\Cron\Tasks\NotifyMinecraftReleaseTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupOnFireEventsTask;
use Sinclear\Api\Services\Cron\Tasks\LicensePlateDigestNotificationTask;
use Sinclear\Api\Services\Cron\Tasks\FinalizeColorHuntRoundsTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupColorHuntPhotosTask;
use Sinclear\Api\Services\Cron\Tasks\DoomlingsAsyncReminderTask;


require_once __DIR__ . '/../vendor/autoload.php';

$rootDir = dirname(__DIR__);

date_default_timezone_set('UTC');

$dotenv = Dotenv\Dotenv::createImmutable($rootDir);
$dotenv->safeLoad();

$containerBuilder = new ContainerBuilder();
$containerBuilder->addDefinitions($rootDir . '/config/dependencies.php');

if (!isset($_ENV['APP_DEBUG']) || !filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
    $containerBuilder->enableCompilation($rootDir . '/var/cache');
}

$container = $containerBuilder->build();

$scheduler = $container->get(CronScheduler::class);
$settings = $container->get(\Sinclear\Api\Application\Settings::class);

// Tasks registrieren
$scheduler->register(new CleanupExpiredOtpTokensTask());
$scheduler->register(new CleanupExpiredRefreshTokensTask());
$scheduler->register(new CleanupExpiredJtiBlacklistTask());
$scheduler->register(new CleanupExpiredTokensTask());
$scheduler->register(new CleanupArcadeSessionsTask());
$scheduler->register(new CleanupOldLocationSharingTask());
$scheduler->register(new CleanupOldDirectMessagesTask());
$scheduler->register(new CleanupOldNotificationsTask());
$scheduler->register(new CleanupExpiredStoriesTask());
$scheduler->register(new CleanupExternalDataCacheTask());
$scheduler->register(new CleanupStalePushSubscriptionsTask());
$scheduler->register(new CleanupMediaThumbnailsTask());
$scheduler->register(new PtRefreshStaleLegsTask());
$scheduler->register(new PollDeadlineTask());
$scheduler->register(new GameStatsRefreshTask((int) ($settings->games['cache_ttl'] ?? 3600)));
$scheduler->register(new AnnouncementNotificationTask());
$scheduler->register(new CleanupForumPostsTask());
$scheduler->register(new NotifyMinecraftReleaseTask());
$scheduler->register(new CleanupOnFireEventsTask());
$scheduler->register(new LicensePlateDigestNotificationTask());
$scheduler->register(new FinalizeColorHuntRoundsTask());
$scheduler->register(new CleanupColorHuntPhotosTask());
$scheduler->register(new DoomlingsAsyncReminderTask());


// Ausstehende Tasks ausführen
$results = $scheduler->runDueTasks($container);

if ($results === []) {
    echo "Keine Tasks ausstehend.\n";
    exit(0);
}

foreach ($results as $name => $result) {
    $status = $result['status'];
    $detail = $status === 'success'
        ? "erfolgreich ({$result['durationMs']}ms)"
        : "fehlgeschlagen: {$result['error']}";
    echo "[$status] $name — $detail\n";
}

exit(0);
