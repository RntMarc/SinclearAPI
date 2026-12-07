<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\AnnouncementRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Services\Cron\CronTaskInterface;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Stellt faellige Ankuendigungen als Notification an alle Nutzer zu.
 *
 * notifiedAt wird nach einem vollstaendigen Lauf gesetzt. Bei einem Fehler
 * waehrend der Schleife bleibt der Datensatz offen und wird beim naechsten
 * Lauf erneut verarbeitet; der dedupeKey verhindert dabei doppelte ungelesene
 * Eintraege pro Nutzer.
 */
final class AnnouncementNotificationTask implements CronTaskInterface
{
    private const int MAX_ANNOUNCEMENTS_PER_RUN = 10;

    public function getName(): string
    {
        return 'announcement_notifications';
    }

    public function getDescription(): string
    {
        return 'Stellt aktive Ankuendigungen als Notification an alle Nutzer zu';
    }

    public function getIntervalSeconds(): int
    {
        return 600; // alle 10 Minuten (passend zum System-Cron)
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        $announcementRepo = $container->get(AnnouncementRepository::class);
        $userRepo = $container->get(UserRepository::class);
        $notificationService = $container->get(NotificationService::class);

        $now = DateTimeValue::toDatabase(new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $pending = $announcementRepo->findPendingNotification($now, self::MAX_ANNOUNCEMENTS_PER_RUN);

        if ($pending === []) {
            $logger->info('Announcement Notifications: Keine faelligen Ankuendigungen');
            return;
        }

        $userIds = $userRepo->findAllIds();

        foreach ($pending as $announcement) {
            $announcementId = (string) $announcement['id'];
            $data = [[
                'relation' => 'announcement',
                'object' => 'Announcement',
                'identifier' => $announcementId,
            ]];

            $createdBy = $announcement['createdBy'] ?? null;
            if (is_string($createdBy) && $createdBy !== '') {
                $data[] = [
                    'relation' => 'created_by',
                    'object' => 'User',
                    'identifier' => $createdBy,
                ];
            }

            $sent = 0;
            $failed = 0;
            foreach ($userIds as $userId) {
                try {
                    $notificationService->create(
                        userId: $userId,
                        type: 'announcement',
                        title: (string) $announcement['title'],
                        body: (string) $announcement['text'],
                        data: $data,
                        respectPreferences: false,
                        dedupeKey: 'announcement:' . $announcementId,
                    );
                    $sent++;
                } catch (\Throwable $e) {
                    $failed++;
                    $logger->error('Announcement Notifications: Zustellung fehlgeschlagen', [
                        'announcementId' => $announcementId,
                        'userId' => $userId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Nur bei vollstaendigem Erfolg als zugestellt markieren. Bei
            // Fehlern bleibt der Datensatz offen und wird beim naechsten Lauf
            // erneut verarbeitet; der dedupeKey verhindert doppelte ungelesene
            // Eintraege.
            if ($failed === 0) {
                $announcementRepo->markNotified($announcementId);
            }

            $logger->info('Announcement Notifications: Ankuendigung verarbeitet', [
                'announcementId' => $announcementId,
                'recipients' => $sent,
                'failed' => $failed,
            ]);
        }
    }
}
