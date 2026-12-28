<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Sinclear\Api\Services\OnFireCalculator;

final readonly class OnFireRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * @return array{
     *   enabled: bool,
     *   minActiveMode: string,
     *   defaultTimezone: string,
     *   eventRetentionDays: int,
     *   levelThresholds: list<int>,
     *   updatedAt: string|null,
     *   updatedBy: string|null
     * }
     */
    public function getConfig(): array
    {
        $stmt = $this->pdo->query(
            "SELECT enabled, minActiveMode, defaultTimezone, eventRetentionDays, levelThresholds, updatedAt, updatedBy
             FROM OnFireConfig
             WHERE id = 'default'
             LIMIT 1"
        );
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        if (!is_array($row)) {
            return [
                'enabled' => true,
                'minActiveMode' => 'end_of_next_day',
                'defaultTimezone' => 'Europe/Berlin',
                'eventRetentionDays' => 30,
                'levelThresholds' => OnFireCalculator::DEFAULT_THRESHOLDS,
                'updatedAt' => null,
                'updatedBy' => null,
            ];
        }

        $decoded = json_decode((string) $row['levelThresholds'], true);
        $thresholds = OnFireCalculator::DEFAULT_THRESHOLDS;
        if (is_array($decoded) && count($decoded) === OnFireCalculator::MAX_LEVEL) {
            $thresholds = array_values(array_map(static fn (mixed $v): int => (int) $v, $decoded));
        }

        return [
            'enabled' => (bool) $row['enabled'],
            'minActiveMode' => (string) $row['minActiveMode'],
            'defaultTimezone' => (string) $row['defaultTimezone'],
            'eventRetentionDays' => (int) $row['eventRetentionDays'],
            'levelThresholds' => $thresholds,
            'updatedAt' => isset($row['updatedAt']) ? (string) $row['updatedAt'] : null,
            'updatedBy' => isset($row['updatedBy']) ? (string) $row['updatedBy'] : null,
        ];
    }

    /** @param array<string, mixed> $fields */
    public function updateConfig(array $fields, ?string $updatedBy): void
    {
        $assignments = [];
        $params = [];

        foreach ($fields as $key => $value) {
            if ($key === 'levelThresholds') {
                $assignments[] = '`levelThresholds` = ?';
                $params[] = json_encode($value, JSON_THROW_ON_ERROR);
                continue;
            }
            $assignments[] = "`{$key}` = ?";
            $params[] = $value;
        }

        $assignments[] = '`updatedAt` = NOW(3)';
        $assignments[] = '`updatedBy` = ?';
        $params[] = $updatedBy;

        $sql = "UPDATE OnFireConfig SET " . implode(', ', $assignments) . " WHERE id = 'default'";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /** @return list<array<string, mixed>> */
    public function listRules(): array
    {
        $stmt = $this->pdo->query(
            'SELECT actionKey, label, category, description, enabled, points, dailyMaxCount, scope, cooldownSeconds, sortOrder, updatedAt
             FROM OnFireRule
             ORDER BY sortOrder ASC, actionKey ASC'
        );
        if ($stmt === false) {
            return [];
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => [
            'actionKey' => (string) $r['actionKey'],
            'label' => (string) $r['label'],
            'category' => (string) $r['category'],
            'description' => (string) $r['description'],
            'enabled' => (bool) $r['enabled'],
            'points' => (int) $r['points'],
            'dailyMaxCount' => (int) $r['dailyMaxCount'],
            'scope' => (string) $r['scope'],
            'cooldownSeconds' => (int) $r['cooldownSeconds'],
            'sortOrder' => (int) $r['sortOrder'],
            'updatedAt' => (string) $r['updatedAt'],
        ], $rows);
    }

    /** @return array<string, mixed>|null */
    public function findRule(string $actionKey): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT actionKey, label, category, description, enabled, points, dailyMaxCount, scope, cooldownSeconds, sortOrder, updatedAt
             FROM OnFireRule
             WHERE actionKey = ?
             LIMIT 1'
        );
        $stmt->execute([$actionKey]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            return null;
        }

        return [
            'actionKey' => (string) $r['actionKey'],
            'label' => (string) $r['label'],
            'category' => (string) $r['category'],
            'description' => (string) $r['description'],
            'enabled' => (bool) $r['enabled'],
            'points' => (int) $r['points'],
            'dailyMaxCount' => (int) $r['dailyMaxCount'],
            'scope' => (string) $r['scope'],
            'cooldownSeconds' => (int) $r['cooldownSeconds'],
            'sortOrder' => (int) $r['sortOrder'],
            'updatedAt' => (string) $r['updatedAt'],
        ];
    }

    /** @param array<string, mixed> $fields */
    public function updateRule(string $actionKey, array $fields): void
    {
        $assignments = [];
        $params = [];

        foreach ($fields as $key => $value) {
            $assignments[] = "`{$key}` = ?";
            $params[] = $value;
        }

        $assignments[] = '`updatedAt` = NOW(3)';
        $params[] = $actionKey;

        $sql = 'UPDATE OnFireRule SET ' . implode(', ', $assignments) . ' WHERE actionKey = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    public function hasEventWithinCooldown(string $userId, string $actionKey, DateTimeImmutable $sinceUtc): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1
             FROM OnFireEvent
             WHERE userId = ? AND actionKey = ? AND createdAt > ?
             LIMIT 1'
        );
        $stmt->execute([
            $userId,
            $actionKey,
            $sinceUtc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'),
        ]);
        return $stmt->fetchColumn() !== false;
    }

    public function countEventsForDay(string $userId, string $actionKey, string $dayDate, ?string $scopeKey): int
    {
        if ($scopeKey !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*)
                 FROM OnFireEvent
                 WHERE userId = ? AND actionKey = ? AND dayDate = ? AND scopeKey = ?'
            );
            $stmt->execute([$userId, $actionKey, $dayDate, $scopeKey]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*)
                 FROM OnFireEvent
                 WHERE userId = ? AND actionKey = ? AND dayDate = ?'
            );
            $stmt->execute([$userId, $actionKey, $dayDate]);
        }

        return (int) $stmt->fetchColumn();
    }

    public function insertEvent(
        string $id,
        string $userId,
        string $actionKey,
        string $scopeKey,
        int $points,
        string $dayDate,
        DateTimeImmutable $createdAtUtc,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO OnFireEvent (id, userId, actionKey, scopeKey, points, dayDate, createdAt)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $id,
            $userId,
            $actionKey,
            mb_substr($scopeKey, 0, 191),
            $points,
            $dayDate,
            $createdAtUtc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'),
        ]);
    }

    public function incrementDailySummary(string $userId, string $dayDate, int $deltaPoints): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO OnFireDailySummary (userId, dayDate, points, level, updatedAt)
             VALUES (?, ?, ?, 0, NOW(3))
             ON DUPLICATE KEY UPDATE
               points = points + VALUES(points),
               updatedAt = NOW(3)'
        );
        $stmt->execute([$userId, $dayDate, $deltaPoints]);

        $select = $this->pdo->prepare(
            'SELECT points FROM OnFireDailySummary WHERE userId = ? AND dayDate = ? LIMIT 1'
        );
        $select->execute([$userId, $dayDate]);
        return (int) $select->fetchColumn();
    }

    public function updateDailySummaryLevel(string $userId, string $dayDate, int $level): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE OnFireDailySummary SET level = ?, updatedAt = NOW(3) WHERE userId = ? AND dayDate = ?'
        );
        $stmt->execute([$level, $userId, $dayDate]);
    }

    /** @return array{points: int, level: int} */
    public function getDailySummary(string $userId, string $dayDate): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT points, level FROM OnFireDailySummary WHERE userId = ? AND dayDate = ? LIMIT 1'
        );
        $stmt->execute([$userId, $dayDate]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['points' => 0, 'level' => 0];
        }

        return [
            'points' => (int) $row['points'],
            'level' => (int) $row['level'],
        ];
    }

    /** @return array<string, array{count: int, points: int}> */
    public function getDailyBreakdownByAction(string $userId, string $dayDate): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT actionKey, COUNT(*) AS cnt, SUM(points) AS pts
             FROM OnFireEvent
             WHERE userId = ? AND dayDate = ?
             GROUP BY actionKey'
        );
        $stmt->execute([$userId, $dayDate]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['actionKey']] = [
                'count' => (int) $row['cnt'],
                'points' => (int) $row['pts'],
            ];
        }
        return $result;
    }

    /** @return array{activeLevel: int, activeFromDay: string, expiresAt: string, levelReachedAt: string}|null */
    public function getStatus(string $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT activeLevel, activeFromDay, expiresAt, levelReachedAt
             FROM OnFireStatus
             WHERE userId = ?
             LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'activeLevel' => (int) $row['activeLevel'],
            'activeFromDay' => (string) $row['activeFromDay'],
            'expiresAt' => (string) $row['expiresAt'],
            'levelReachedAt' => (string) $row['levelReachedAt'],
        ];
    }

    public function upsertStatus(
        string $userId,
        int $activeLevel,
        string $activeFromDay,
        DateTimeImmutable $expiresAtUtc,
        DateTimeImmutable $levelReachedAtUtc,
    ): void {
        $utc = new DateTimeZone('UTC');
        $stmt = $this->pdo->prepare(
            'INSERT INTO OnFireStatus (userId, activeLevel, activeFromDay, expiresAt, levelReachedAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, NOW(3))
             ON DUPLICATE KEY UPDATE
               activeLevel = VALUES(activeLevel),
               activeFromDay = VALUES(activeFromDay),
               expiresAt = VALUES(expiresAt),
               levelReachedAt = VALUES(levelReachedAt),
               updatedAt = NOW(3)'
        );
        $stmt->execute([
            $userId,
            $activeLevel,
            $activeFromDay,
            $expiresAtUtc->setTimezone($utc)->format('Y-m-d H:i:s.v'),
            $levelReachedAtUtc->setTimezone($utc)->format('Y-m-d H:i:s.v'),
        ]);
    }

    /**
     * Fetch active (non-expired) statuses for multiple users.
     *
     * @param list<string> $userIds
     * @return array<string, array{level: int, expiresAt: string}>
     */
    public function getActiveStatusesBulk(array $userIds, DateTimeImmutable $nowUtc): array
    {
        if ($userIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $params = $userIds;
        $params[] = $nowUtc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');

        $stmt = $this->pdo->prepare(
            "SELECT userId, activeLevel, expiresAt
             FROM OnFireStatus
             WHERE userId IN ({$placeholders})
               AND expiresAt > ?"
        );
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['userId']] = [
                'level' => (int) $row['activeLevel'],
                'expiresAt' => (string) $row['expiresAt'],
            ];
        }

        return $result;
    }

    /**
     * Fetch top currently active users for the admin dashboard overview.
     *
     * @return list<array{userId: string, name: string, image: string|null, activeLevel: int, activeFromDay: string, expiresAt: string, todayPoints: int}>
     */
    public function listActiveUsersForAdmin(DateTimeImmutable $nowUtc, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.userId, u.displayName, u.image, s.activeLevel, s.activeFromDay, s.expiresAt,
                    COALESCE(d.points, 0) AS todayPoints
             FROM OnFireStatus s
             JOIN User u ON u.id = s.userId
             LEFT JOIN OnFireDailySummary d ON d.userId = s.userId AND d.dayDate = s.activeFromDay
             WHERE s.expiresAt > ?
             ORDER BY s.activeLevel DESC, todayPoints DESC, s.expiresAt DESC
             LIMIT ?'
        );
        $stmt->execute([
            $nowUtc->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'),
            $limit,
        ]);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[] = [
                'userId' => (string) $row['userId'],
                'name' => (string) ($row['displayName'] ?? ''),
                'image' => isset($row['image']) ? (string) $row['image'] : null,
                'activeLevel' => (int) $row['activeLevel'],
                'activeFromDay' => (string) $row['activeFromDay'],
                'expiresAt' => (string) $row['expiresAt'],
                'todayPoints' => (int) $row['todayPoints'],
            ];
        }

        return $result;
    }

    public function getUserTimezone(string $userId, string $fallback): string
    {
        $stmt = $this->pdo->prepare(
            'SELECT timezone FROM UserPreferences WHERE userId = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $tz = $stmt->fetchColumn();
        if (!is_string($tz) || trim($tz) === '') {
            return $fallback;
        }
        return trim($tz);
    }

    public function findUserIdByMinecraftUuid(string $uuid): ?string
    {
        $normalized = strtolower(trim($uuid));
        if ($normalized === '') {
            return null;
        }
        $compact = str_replace('-', '', $normalized);
        $stmt = $this->pdo->prepare(
            "SELECT userId
             FROM GameAccount
             WHERE game = 'minecraft'
               AND (LOWER(accountId) = ? OR REPLACE(LOWER(accountId), '-', '') = ?)
             LIMIT 1"
        );
        $stmt->execute([$normalized, $compact]);
        $userId = $stmt->fetchColumn();
        return is_string($userId) && $userId !== '' ? $userId : null;
    }

    public function isGroupConversation(string $conversationId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ChatParticipant WHERE conversationId = ?'
        );
        $stmt->execute([$conversationId]);
        return ((int) $stmt->fetchColumn()) > 2;
    }

    /**
     * Find the other participant in a 1:1 conversation (or null for groups).
     */
    public function findOtherParticipant(string $conversationId, string $userId): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT userId FROM ChatParticipant WHERE conversationId = ? AND userId != ? LIMIT 2'
        );
        $stmt->execute([$conversationId, $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($rows) === 1 && is_string($rows[0])) {
            return $rows[0];
        }
        return null;
    }

    public function deleteExpiredData(int $retentionDays): array
    {
        $cutoffDate = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify("-{$retentionDays} days")
            ->format('Y-m-d');

        $events = $this->pdo->prepare('DELETE FROM OnFireEvent WHERE dayDate < ?');
        $events->execute([$cutoffDate]);

        $summaries = $this->pdo->prepare('DELETE FROM OnFireDailySummary WHERE dayDate < ?');
        $summaries->execute([$cutoffDate]);

        $statuses = $this->pdo->prepare('DELETE FROM OnFireStatus WHERE expiresAt < NOW(3)');
        $statuses->execute();

        return [
            'events' => $events->rowCount(),
            'summaries' => $summaries->rowCount(),
            'statuses' => $statuses->rowCount(),
        ];
    }

    public function findUserId(string $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT id FROM User WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $val = $stmt->fetchColumn();
        return is_string($val) ? $val : null;
    }
}
