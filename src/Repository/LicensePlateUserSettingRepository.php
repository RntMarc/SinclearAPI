<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;

final readonly class LicensePlateUserSettingRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * @return array{
     *     gpsMode: string,
     *     gpsVisibility: string,
     *     onboardingCompleted: bool,
     *     displayMode: string,
     *     notificationMode: string,
     *     defaultTab: string,
     *     defaultCollectionView: string,
     *     notificationOnboardingCompleted: bool
     * }|null
     */
    public function findByUser(string $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT gpsMode, gpsVisibility, onboardingCompleted,
                    displayMode, notificationMode, defaultTab, defaultCollectionView,
                    notificationOnboardingCompleted
             FROM LicensePlateUserSetting
             WHERE userId = ?
             LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'gpsMode' => (string) $row['gpsMode'],
            'gpsVisibility' => (string) $row['gpsVisibility'],
            'onboardingCompleted' => (bool) $row['onboardingCompleted'],
            'displayMode' => (string) $row['displayMode'],
            'notificationMode' => (string) $row['notificationMode'],
            'defaultTab' => (string) $row['defaultTab'],
            'defaultCollectionView' => (string) $row['defaultCollectionView'],
            'notificationOnboardingCompleted' => (bool) $row['notificationOnboardingCompleted'],
        ];
    }

    /** @return list<string> */
    public function findUserIdsByNotificationMode(string $mode): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT userId
             FROM LicensePlateUserSetting
             WHERE notificationMode = ?'
        );
        $stmt->execute([$mode]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function upsert(
        string $userId,
        string $gpsMode,
        string $gpsVisibility,
        bool $onboardingCompleted,
        string $displayMode = 'district_first',
        string $notificationMode = 'disabled',
        string $defaultTab = 'overview',
        string $defaultCollectionView = 'all',
        bool $notificationOnboardingCompleted = false,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO LicensePlateUserSetting
                (userId, gpsMode, gpsVisibility, onboardingCompleted,
                 displayMode, notificationMode, defaultTab, defaultCollectionView,
                 notificationOnboardingCompleted, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3))
             ON DUPLICATE KEY UPDATE
                gpsMode = VALUES(gpsMode),
                gpsVisibility = VALUES(gpsVisibility),
                onboardingCompleted = VALUES(onboardingCompleted),
                displayMode = VALUES(displayMode),
                notificationMode = VALUES(notificationMode),
                defaultTab = VALUES(defaultTab),
                defaultCollectionView = VALUES(defaultCollectionView),
                notificationOnboardingCompleted = VALUES(notificationOnboardingCompleted),
                updatedAt = NOW(3)'
        );
        $stmt->execute([
            $userId,
            $gpsMode,
            $gpsVisibility,
            $onboardingCompleted ? 1 : 0,
            $displayMode,
            $notificationMode,
            $defaultTab,
            $defaultCollectionView,
            $notificationOnboardingCompleted ? 1 : 0,
        ]);
    }
}
