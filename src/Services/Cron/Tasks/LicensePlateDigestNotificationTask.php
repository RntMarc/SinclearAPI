<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\LicensePlateCatchRepository;
use Sinclear\Api\Repository\LicensePlateUserSettingRepository;
use Sinclear\Api\Repository\NotificationRepository;
use Sinclear\Api\Services\Cron\CronTaskInterface;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Sendet eine abendliche Tageszusammenfassung aller neuen Kennzeichenfunde
 * an Nutzer mit `notificationMode = 'daily_digest'`.
 *
 * Läuft stündlich; außerhalb des Zeitfensters 21:00–22:59 Europe/Berlin wird
 * nichts versendet. Der dedupeKey pro Tag verhindert doppelte Zustellungen.
 */
final class LicensePlateDigestNotificationTask implements CronTaskInterface
{
    private const int SEND_HOUR_BERLIN = 21;
    private const int MAX_PREVIEW_CODES = 8;

    public function getName(): string
    {
        return 'license_plate_daily_digest';
    }

    public function getDescription(): string
    {
        return 'Sendet eine Tageszusammenfassung neuer Kennzeichenfunde an Opt-in-Nutzer';
    }

    public function getIntervalSeconds(): int
    {
        return 3600; // stündlich prüfen, Versand ab 21:00 Europe/Berlin
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        $berlin = new DateTimeZone('Europe/Berlin');
        $utc = new DateTimeZone('UTC');
        $nowBerlin = new DateTimeImmutable('now', $berlin);

        if ((int) $nowBerlin->format('G') < self::SEND_HOUR_BERLIN) {
            $logger->info('License Plate Digest: Außerhalb des Versandfensters', [
                'berlinHour' => (int) $nowBerlin->format('G'),
            ]);
            return;
        }

        $settingsRepo = $container->get(LicensePlateUserSettingRepository::class);
        $recipients = $settingsRepo->findUserIdsByNotificationMode('daily_digest');
        if ($recipients === []) {
            $logger->info('License Plate Digest: Keine Opt-in-Empfänger');
            return;
        }

        $dayStartBerlin = $nowBerlin->setTime(0, 0, 0);
        $dayEndBerlin = $dayStartBerlin->modify('+1 day');
        $fromUtc = DateTimeValue::toDatabase($dayStartBerlin->setTimezone($utc));
        $toUtc = DateTimeValue::toDatabase($dayEndBerlin->setTimezone($utc));
        $dateKey = $dayStartBerlin->format('Y-m-d');

        $catchRepo = $container->get(LicensePlateCatchRepository::class);
        $catches = $catchRepo->listCreatedBetween($fromUtc, $toUtc);
        if ($catches === []) {
            $logger->info('License Plate Digest: Keine Funde heute', ['date' => $dateKey]);
            return;
        }

        $notificationRepo = $container->get(NotificationRepository::class);
        $notificationService = $container->get(NotificationService::class);
        $dedupeKey = 'license_plate_digest:' . $dateKey;
        $sent = 0;

        foreach ($recipients as $recipientId) {
            if ($notificationRepo->hasAnyByDedupeKey($recipientId, $dedupeKey)) {
                continue;
            }
            $others = array_values(array_filter(
                $catches,
                static fn (array $row): bool => (string) $row['userId'] !== $recipientId,
            ));
            if ($others === []) {
                continue;
            }

            $count = count($others);
            $codes = array_values(array_unique(array_map(
                static fn (array $row): string => (string) $row['code'],
                $others,
            )));
            $previewCodes = array_slice($codes, 0, self::MAX_PREVIEW_CODES);
            $suffix = count($codes) > self::MAX_PREVIEW_CODES
                ? ' und ' . (count($codes) - self::MAX_PREVIEW_CODES) . ' weitere'
                : '';

            $finderCount = count(array_unique(array_map(
                static fn (array $row): string => (string) $row['userId'],
                $others,
            )));

            $title = $count === 1
                ? 'Heute 1 neues Kennzeichen gesichtet'
                : "Heute {$count} neue Kennzeichen gesichtet";
            $finderLabel = $finderCount === 1 ? '1 Spieler' : "{$finderCount} Spieler";
            $body = $finderLabel . ': ' . implode(', ', $previewCodes) . $suffix;

            try {
                // Opt-in ueber LicensePlateUserSetting.notificationMode (Default: disabled)
                $notificationService->create(
                    userId: $recipientId,
                    type: 'license_plate_daily_digest',
                    title: $title,
                    body: $body,
                    data: [[
                        'relation' => 'digest_date',
                        'object' => 'LicensePlateDigest',
                        'identifier' => $dateKey,
                    ]],
                    respectPreferences: false,
                    dedupeKey: $dedupeKey,
                );
                $sent++;
            } catch (\Throwable $e) {
                $logger->error('License Plate Digest: Zustellung fehlgeschlagen', [
                    'userId' => $recipientId,
                    'date' => $dateKey,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $logger->info('License Plate Digest: Zusammenfassung verarbeitet', [
            'date' => $dateKey,
            'catches' => count($catches),
            'recipients' => $sent,
        ]);
    }
}
