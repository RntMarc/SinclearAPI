<?php

namespace Sinclear\Api\Repository;

use PDO;

final readonly class UserActivityRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public const int UPDATE_INTERVAL_SECONDS = 30;

    /**
     * Update the last active timestamp for a user.
     *
     * Throttled in SQL to at most one update per UPDATE_INTERVAL_SECONDS so
     * PHP-FPM requests do not hammer the table. `lastActiveEndpoint` is
     * assigned before `lastActiveAt` so both IF() checks read the old value.
     */
    public function updateActivity(string $userId, string $endpoint): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO UserActivity (userId, lastActiveAt, lastActiveEndpoint)
             VALUES (?, NOW(3), ?)
             ON DUPLICATE KEY UPDATE
               lastActiveEndpoint = IF(
                   lastActiveAt < DATE_SUB(NOW(3), INTERVAL ? SECOND),
                   VALUES(lastActiveEndpoint),
                   lastActiveEndpoint
               ),
               lastActiveAt = IF(
                   lastActiveAt < DATE_SUB(NOW(3), INTERVAL ? SECOND),
                   NOW(3),
                   lastActiveAt
               )'
        );
        $stmt->execute([
            $userId,
            $endpoint,
            self::UPDATE_INTERVAL_SECONDS,
            self::UPDATE_INTERVAL_SECONDS,
        ]);
    }

    /**
     * Get the last active timestamp for a single user.
     *
     * @return array{lastActiveAt: string, lastActiveEndpoint: ?string}|null
     */
    public function getLastActive(string $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT lastActiveAt, lastActiveEndpoint
             FROM UserActivity
             WHERE userId = ?'
        );
        $stmt->execute([$userId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * Get last active timestamps for multiple users in bulk.
     *
     * @param list<string> $userIds
     * @return array<string, array{lastActiveAt: string, lastActiveEndpoint: ?string}>
     */
    public function getBulkLastActive(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT userId, lastActiveAt, lastActiveEndpoint
             FROM UserActivity
             WHERE userId IN ({$placeholders})"
        );
        $stmt->execute($userIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        foreach ($rows as $row) {
            $results[$row['userId']] = [
                'lastActiveAt' => $row['lastActiveAt'],
                'lastActiveEndpoint' => $row['lastActiveEndpoint'],
            ];
        }
        return $results;
    }
}
