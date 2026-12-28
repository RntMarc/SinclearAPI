<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class ArcadeDailyAttemptRepository
{
    private const string COLUMNS =
        'id, challengeId, userId, gameId, challengeDate, status, startedAt, completedAt, durationMs, state, stateUpdatedAt, createdAt, updatedAt';

    public function __construct(
        private PDO $pdo,
    ) {}

    /** @return array<string, mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ArcadeDailyAttempt WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /** @return array<string, mixed>|null */
    public function findByUserAndGameDate(string $userId, string $gameId, string $challengeDate): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ArcadeDailyAttempt
             WHERE userId = ? AND gameId = ? AND challengeDate = ? LIMIT 1'
        );
        $stmt->execute([$userId, $gameId, $challengeDate]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function create(
        string $challengeId,
        string $userId,
        string $gameId,
        string $challengeDate,
    ): array {
        $id = Uuid::uuid7()->toString();

        $stmt = $this->pdo->prepare(
            'INSERT INTO ArcadeDailyAttempt
                (id, challengeId, userId, gameId, challengeDate, status, startedAt, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, NOW(3), NOW(3), NOW(3))'
        );
        $stmt->execute([$id, $challengeId, $userId, $gameId, $challengeDate, 'in_progress']);

        $row = $this->findByUserAndGameDate($userId, $gameId, $challengeDate);

        return $row ?? throw new \RuntimeException('arcade_daily_attempt_persist_failed');
    }

    public function updateState(string $id, ?string $stateJson): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ArcadeDailyAttempt
             SET state = ?, stateUpdatedAt = NOW(3), updatedAt = NOW(3)
             WHERE id = ?'
        );
        $stmt->execute([$stateJson, $id]);
    }

    public function markCompleted(string $id, string $completedAt, int $durationMs): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ArcadeDailyAttempt
             SET status = ?, completedAt = ?, durationMs = ?, state = NULL, stateUpdatedAt = NULL, updatedAt = NOW(3)
             WHERE id = ?'
        );
        $stmt->execute(['completed', $completedAt, $durationMs, $id]);
    }

    /** @return list<array<string, mixed>> */
    public function listByGameAndUser(string $gameId, string $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ArcadeDailyAttempt
             WHERE gameId = ? AND userId = ?
             ORDER BY challengeDate ASC'
        );
        $stmt->execute([$gameId, $userId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<string> */
    public function listCompletedDates(string $gameId, string $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT challengeDate FROM ArcadeDailyAttempt
             WHERE gameId = ? AND userId = ? AND status = ?
             ORDER BY challengeDate ASC'
        );
        $stmt->execute([$gameId, $userId, 'completed']);

        return array_values(array_map(
            static fn (array $row): string => (string) $row['challengeDate'],
            $stmt->fetchAll(PDO::FETCH_ASSOC),
        ));
    }

    public function deleteByGameId(string $gameId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM ArcadeDailyAttempt WHERE gameId = ?');
        $stmt->execute([$gameId]);

        return $stmt->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['durationMs'] = $row['durationMs'] !== null ? (int) $row['durationMs'] : null;

        if (isset($row['state']) && is_string($row['state']) && $row['state'] !== '') {
            $decoded = json_decode($row['state'], true);
            $row['state'] = is_array($decoded) ? $decoded : null;
        } elseif (array_key_exists('state', $row)) {
            $row['state'] = null;
        }

        return $row;
    }
}
