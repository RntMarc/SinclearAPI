<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Services\Cron\CronTaskInterface;

/**
 * Begrenzt das Wachstum der Notification-Tabelle durch gebatchtes Loeschen
 * alter gelesener (>90 Tage) und sehr alter ungelesener (>180 Tage) Eintraege.
 */
final class CleanupOldNotificationsTask implements CronTaskInterface
{
    private const int READ_RETENTION_DAYS = 90;
    private const int UNREAD_RETENTION_DAYS = 180;
    private const int BATCH_SIZE = 1000;

    public function getName(): string
    {
        return 'cleanup_notifications';
    }

    public function getDescription(): string
    {
        return 'Löscht alte gelesene (>90 Tage) und sehr alte ungelesene (>180 Tage) Benachrichtigungen (gebatcht)';
    }

    public function getIntervalSeconds(): int
    {
        return 86400; // 24 Stunden
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        $pdo = $container->get(PDO::class);

        $readDeleted = $this->deleteBatched($pdo, 1, self::READ_RETENTION_DAYS);
        $unreadDeleted = $this->deleteBatched($pdo, 0, self::UNREAD_RETENTION_DAYS);

        $logger->info(
            "Notification cleanup: $readDeleted gelesene, $unreadDeleted ungelesene Benachrichtigungen gelöscht"
        );
    }

    private function deleteBatched(PDO $pdo, int $isRead, int $retentionDays): int
    {
        $total = 0;

        do {
            $stmt = $pdo->prepare(
                'DELETE FROM Notification
                 WHERE isRead = ?
                   AND createdAt < DATE_SUB(NOW(3), INTERVAL ? DAY)
                 LIMIT ?'
            );
            $stmt->execute([$isRead, $retentionDays, self::BATCH_SIZE]);
            $deleted = $stmt->rowCount();
            $total += $deleted;
        } while ($deleted === self::BATCH_SIZE);

        return $total;
    }
}
