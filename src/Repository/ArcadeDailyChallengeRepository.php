<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class ArcadeDailyChallengeRepository
{
    private const string COLUMNS = 'id, gameId, challengeDate, seed, generatorVersion, createdAt';

    public function __construct(
        private PDO $pdo,
    ) {}

    /** @return array<string, mixed>|null */
    public function findByGameAndDate(string $gameId, string $challengeDate): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM ArcadeDailyChallenge
             WHERE gameId = ? AND challengeDate = ? LIMIT 1'
        );
        $stmt->execute([$gameId, $challengeDate]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /**
     * Legt die Challenge für einen Tag an oder liefert die bestehende.
     *
     * ponytail: kein atomares "get-or-create"; bei gleichzeitigem ersten
     * Zugriff zweier Spieler auf einen frischen Tag verliert einer gegen den
     * Unique-Key. Die erste erfolgreiche Einfügung bleibt maßgeblich.
     *
     * @return array<string, mixed>
     */
    public function getOrCreate(
        string $gameId,
        string $challengeDate,
        string $seed,
        int $generatorVersion,
    ): array {
        $existing = $this->findByGameAndDate($gameId, $challengeDate);
        if ($existing !== null) {
            return $existing;
        }

        $id = Uuid::uuid7()->toString();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO ArcadeDailyChallenge
                    (id, gameId, challengeDate, seed, generatorVersion, createdAt)
                 VALUES (?, ?, ?, ?, ?, NOW(3))'
            );
            $stmt->execute([$id, $gameId, $challengeDate, $seed, $generatorVersion]);
        } catch (\PDOException) {
            $raced = $this->findByGameAndDate($gameId, $challengeDate);
            if ($raced !== null) {
                return $raced;
            }

            throw new \RuntimeException('arcade_daily_challenge_persist_failed');
        }

        $row = $this->findByGameAndDate($gameId, $challengeDate);

        return $row ?? throw new \RuntimeException('arcade_daily_challenge_persist_failed');
    }

    public function deleteByGameId(string $gameId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM ArcadeDailyChallenge WHERE gameId = ?');
        $stmt->execute([$gameId]);

        return $stmt->rowCount();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['generatorVersion'] = (int) $row['generatorVersion'];

        return $row;
    }
}
