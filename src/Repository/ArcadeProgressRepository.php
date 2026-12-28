<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class ArcadeProgressRepository
{
    private const string COLUMNS =
        'id, userId, gameId, boardSize, levelNumber, bestTimeMs, bestMoves, hintsUsed, createdAt, updatedAt';

    public function __construct(
        private PDO $pdo,
    ) {}

    /** @return array<string, mixed>|null */
    public function find(
        string $userId,
        string $gameId,
        int $boardSize,
        int $levelNumber,
    ): ?array {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ArcadeLevelProgress
             WHERE userId = ? AND gameId = ? AND boardSize = ? AND levelNumber = ?
             LIMIT 1'
        );
        $stmt->execute([$userId, $gameId, $boardSize, $levelNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /** @return list<array<string, mixed>> */
    public function listByGameAndUser(string $gameId, string $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ArcadeLevelProgress
             WHERE gameId = ? AND userId = ?
             ORDER BY boardSize ASC, levelNumber ASC'
        );
        $stmt->execute([$gameId, $userId]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Legt einen Level-Abschluss an bzw. verbessert die Bestwerte.
     *
     * ponytail: SELECT-vor-UPDATE ist nicht atomar; bei einem exotischen
     * Doppelsubmit desselben Levels in Millisekunden gewinnt der letzte
     * Schreibzug. Für die Arcade-Nutzung (ein Spieler, ein Gerät) akzeptiert.
     *
     * @return array<string, mixed>
     */
    public function upsert(
        string $userId,
        string $gameId,
        int $boardSize,
        int $levelNumber,
        int $timeMs,
        ?int $moves,
        int $hintsUsed,
    ): array {
        $existing = $this->find($userId, $gameId, $boardSize, $levelNumber);

        if ($existing === null) {
            $this->insert($userId, $gameId, $boardSize, $levelNumber, $timeMs, $moves, $hintsUsed);
        } else {
            $bestTime = min($timeMs, (int) $existing['bestTimeMs']);
            $bestMoves = $this->minNotNull($existing['bestMoves'], $moves);
            $bestHints = min($hintsUsed, (int) $existing['hintsUsed']);

            $stmt = $this->pdo->prepare(
                'UPDATE ArcadeLevelProgress
                 SET bestTimeMs = ?, bestMoves = ?, hintsUsed = ?, updatedAt = NOW(3)
                 WHERE id = ?'
            );
            $stmt->execute([$bestTime, $bestMoves, $bestHints, $existing['id']]);
        }

        $row = $this->find($userId, $gameId, $boardSize, $levelNumber);
        if ($row === null) {
            throw new \RuntimeException('arcade_progress_persist_failed');
        }

        return $row;
    }

    public function deleteByGameId(string $gameId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM ArcadeLevelProgress WHERE gameId = ?');
        $stmt->execute([$gameId]);

        return $stmt->rowCount();
    }

    private function insert(
        string $userId,
        string $gameId,
        int $boardSize,
        int $levelNumber,
        int $timeMs,
        ?int $moves,
        int $hintsUsed,
    ): void {
        $id = Uuid::uuid7()->toString();

        $stmt = $this->pdo->prepare(
            'INSERT INTO ArcadeLevelProgress
                (id, userId, gameId, boardSize, levelNumber, bestTimeMs, bestMoves, hintsUsed, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))'
        );
        $stmt->execute([
            $id, $userId, $gameId, $boardSize, $levelNumber, $timeMs, $moves, $hintsUsed,
        ]);
    }

    private function minNotNull(mixed $a, mixed $b): ?int
    {
        if ($a === null) {
            return is_int($b) ? $b : null;
        }
        if ($b === null) {
            return is_int($a) ? $a : null;
        }

        return min((int) $a, (int) $b);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['boardSize'] = (int) $row['boardSize'];
        $row['levelNumber'] = (int) $row['levelNumber'];
        $row['bestTimeMs'] = (int) $row['bestTimeMs'];
        $row['bestMoves'] = $row['bestMoves'] !== null ? (int) $row['bestMoves'] : null;
        $row['hintsUsed'] = (int) $row['hintsUsed'];

        return $row;
    }
}
