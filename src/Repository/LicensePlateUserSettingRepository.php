<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;

final readonly class LicensePlateUserSettingRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /** @return array{gpsMode: string, gpsVisibility: string, onboardingCompleted: bool}|null */
    public function findByUser(string $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT gpsMode, gpsVisibility, onboardingCompleted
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
        ];
    }

    public function upsert(
        string $userId,
        string $gpsMode,
        string $gpsVisibility,
        bool $onboardingCompleted,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO LicensePlateUserSetting
                (userId, gpsMode, gpsVisibility, onboardingCompleted, updatedAt)
             VALUES (?, ?, ?, ?, NOW(3))
             ON DUPLICATE KEY UPDATE
                gpsMode = VALUES(gpsMode),
                gpsVisibility = VALUES(gpsVisibility),
                onboardingCompleted = VALUES(onboardingCompleted),
                updatedAt = NOW(3)'
        );
        $stmt->execute([
            $userId,
            $gpsMode,
            $gpsVisibility,
            $onboardingCompleted ? 1 : 0,
        ]);
    }
}
