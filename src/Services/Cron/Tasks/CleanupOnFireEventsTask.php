<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\OnFireRepository;
use Sinclear\Api\Services\Cron\CronTaskInterface;

/**
 * Bereinigt alte OnFireEvent- und OnFireDailySummary-Einträge entsprechend der
 * im Admin konfigurierten Aufbewahrungsdauer sowie abgelaufene OnFireStatus-Zeilen.
 */
final class CleanupOnFireEventsTask implements CronTaskInterface
{
    public function getName(): string
    {
        return 'cleanup_on_fire_events';
    }

    public function getDescription(): string
    {
        return 'Löscht alte On-Fire-Events und Tageszähler (gemäß OnFireConfig.eventRetentionDays) sowie abgelaufene On-Fire-Status';
    }

    public function getIntervalSeconds(): int
    {
        return 86400; // 24 Stunden
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        /** @var OnFireRepository $repo */
        $repo = $container->get(OnFireRepository::class);
        $config = $repo->getConfig();
        $retentionDays = max(1, (int) $config['eventRetentionDays']);

        $deleted = $repo->deleteExpiredData($retentionDays);
        $logger->info(sprintf(
            'OnFire Cleanup: %d Events, %d Tageszähler, %d abgelaufene Status gelöscht (Retention: %d Tage)',
            $deleted['events'],
            $deleted['summaries'],
            $deleted['statuses'],
            $retentionDays,
        ));
    }
}
