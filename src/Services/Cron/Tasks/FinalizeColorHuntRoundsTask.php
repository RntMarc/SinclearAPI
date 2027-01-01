<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Services\ColorHuntService;
use Sinclear\Api\Services\Cron\CronTaskInterface;

final class FinalizeColorHuntRoundsTask implements CronTaskInterface
{
    public function getName(): string
    {
        return 'finalize_color_hunt_rounds';
    }

    public function getDescription(): string
    {
        return 'Beendet abgelaufene Color-Hunt-Runden, synchronisiert Arcade-Scores und versendet Abschluss-Benachrichtigungen';
    }

    public function getIntervalSeconds(): int
    {
        return 300; // alle 5 Minuten
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        /** @var ColorHuntService $service */
        $service = $container->get(ColorHuntService::class);
        $count = $service->finalizeExpiredRounds();
        $logger->info("Color Hunt Finalize: {$count} abgelaufene Runde(n) abgeschlossen");
    }
}
