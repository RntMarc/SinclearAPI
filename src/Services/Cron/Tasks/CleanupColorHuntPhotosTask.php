<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Services\ColorHuntService;
use Sinclear\Api\Services\Cron\CronTaskInterface;

final class CleanupColorHuntPhotosTask implements CronTaskInterface
{
    public function getName(): string
    {
        return 'cleanup_color_hunt_photos';
    }

    public function getDescription(): string
    {
        return 'Löscht Color-Hunt-Fotos 60 Tage nach Rundenende (Runden, Scores und Mini-Grids bleiben erhalten)';
    }

    public function getIntervalSeconds(): int
    {
        return 86400; // täglich
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        /** @var ColorHuntService $service */
        $service = $container->get(ColorHuntService::class);
        $result = $service->purgeExpiredPhotos();
        $logger->info(
            "Color Hunt Photo Cleanup: {$result['roundsPurged']} Runde(n) bereinigt, {$result['photosDeleted']} Foto(s) gelöscht"
        );
    }
}
