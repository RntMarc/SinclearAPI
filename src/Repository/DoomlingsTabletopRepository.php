<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

/**
 * Persistence for tabletop Doomlings matches (Score Calculator) and unified
 * career statistics (combining online & tabletop matches, similar to Bowling).
 */
final readonly class DoomlingsTabletopRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * @param array<string, mixed> $matchData
     * @param list<array<string, mixed>> $players
     */
    public function createMatch(array $matchData, array $players): string
    {
        $matchId = Uuid::uuid7()->toString();
        $tx = !$this->pdo->inTransaction();
        if ($tx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO DoomlingsTabletopMatch
                    (id, createdByUserId, title, playedDate, timezone, placeId, locationName, finalCatastropheKey, notes, createdAt, updatedAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))'
            );
            $stmt->execute([
                $matchId,
                $matchData['createdByUserId'],
                $matchData['title'],
                $matchData['playedDate'],
                $matchData['timezone'],
                $matchData['placeId'],
                $matchData['locationName'],
                $matchData['finalCatastropheKey'],
                $matchData['notes'],
            ]);

            $this->insertPlayers($matchId, $players);

            if ($tx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($tx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $matchId;
    }

    /**
     * @param array<string, mixed> $matchData
     * @param list<array<string, mixed>> $players
     */
    public function updateMatch(string $matchId, array $matchData, array $players): void
    {
        $tx = !$this->pdo->inTransaction();
        if ($tx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE DoomlingsTabletopMatch
                 SET title = ?, playedDate = ?, timezone = ?, placeId = ?, locationName = ?,
                     finalCatastropheKey = ?, notes = ?, updatedAt = NOW(3)
                 WHERE id = ?'
            );
            $stmt->execute([
                $matchData['title'],
                $matchData['playedDate'],
                $matchData['timezone'],
                $matchData['placeId'],
                $matchData['locationName'],
                $matchData['finalCatastropheKey'],
                $matchData['notes'],
                $matchId,
            ]);

            $this->pdo->prepare('DELETE FROM DoomlingsTabletopPlayer WHERE matchId = ?')->execute([$matchId]);
            $this->insertPlayers($matchId, $players);

            if ($tx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($tx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function deleteMatch(string $matchId): void
    {
        $this->pdo->prepare('DELETE FROM DoomlingsTabletopPlayer WHERE matchId = ?')->execute([$matchId]);
        $this->pdo->prepare('DELETE FROM DoomlingsTabletopMatch WHERE id = ?')->execute([$matchId]);
    }

    /** @return array<string, mixed>|null */
    public function findById(string $matchId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, createdByUserId, title, playedDate, timezone, placeId, locationName,
                    finalCatastropheKey, notes, createdAt, updatedAt
             FROM DoomlingsTabletopMatch
             WHERE id = ?
             LIMIT 1'
        );
        $stmt->execute([$matchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['players'] = $this->listPlayers($matchId);
        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function listPlayers(string $matchId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.matchId, p.userId, p.guestName, p.seatIndex, p.entryMode,
                    p.genePool, p.handCount, p.cardsJson, p.faceValueScore, p.bonusScore,
                    p.catastropheScore, p.totalScore, p.placement, p.isWinner, p.dominantColor,
                    u.displayName AS username, u.displayName, u.image AS avatarUrl
             FROM DoomlingsTabletopPlayer p
             LEFT JOIN User u ON u.id = p.userId
             WHERE p.matchId = ?
             ORDER BY p.placement ASC, p.seatIndex ASC'
        );
        $stmt->execute([$matchId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['cards'] = json_decode((string) ($r['cardsJson'] ?? '[]'), true) ?: [];
            unset($r['cardsJson']);
        }
        unset($r);
        return $rows;
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function listMatches(int $limit, int $offset, ?string $userId = null): array
    {
        $where = '1=1';
        $params = [];
        if ($userId !== null && $userId !== '') {
            $where = 'EXISTS (SELECT 1 FROM DoomlingsTabletopPlayer p WHERE p.matchId = m.id AND p.userId = ?)';
            $params[] = $userId;
        }

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM DoomlingsTabletopMatch m WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            "SELECT m.id, m.createdByUserId, m.title, m.playedDate, m.timezone, m.placeId,
                    m.locationName, m.finalCatastropheKey, m.notes, m.createdAt, m.updatedAt
             FROM DoomlingsTabletopMatch m
             WHERE {$where}
             ORDER BY m.playedDate DESC, m.createdAt DESC
             LIMIT ? OFFSET ?"
        );
        $i = 1;
        foreach ($params as $p) {
            $stmt->bindValue($i++, $p);
        }
        $stmt->bindValue($i++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            $row['players'] = $this->listPlayers((string) $row['id']);
        }
        unset($row);

        return ['items' => $rows, 'total' => $total];
    }

    /**
     * Unified leaderboard across online and/or tabletop Doomlings matches (Beyond users only).
     *
     * @return list<array<string, mixed>>
     */
    public function leaderboard(string $source = 'all', string $sort = 'wins'): array
    {
        $union = $this->unifiedEntriesSubquery($source);
        $orderBy = match ($sort) {
            'avg' => 'avgScore DESC, matchesPlayed DESC',
            'best' => 'bestScore DESC, wins DESC',
            'matches' => 'matchesPlayed DESC, wins DESC',
            'win_rate' => 'winRate DESC, wins DESC',
            default => 'wins DESC, avgScore DESC',
        };

        $sql = "SELECT e.userId,
                       u.displayName AS username,
                       u.displayName,
                       u.image AS avatarUrl,
                       COUNT(*) AS matchesPlayed,
                       SUM(e.isWinner) AS wins,
                       ROUND(SUM(e.isWinner) / COUNT(*), 4) AS winRate,
                       ROUND(AVG(e.totalScore), 1) AS avgScore,
                       MAX(e.totalScore) AS bestScore,
                       MIN(e.totalScore) AS worstScore,
                       SUM(e.totalScore) AS totalPoints
                FROM ({$union}) e
                INNER JOIN User u ON u.id = e.userId
                GROUP BY e.userId, u.displayName, u.image
                ORDER BY {$orderBy}";

        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return [];
        }

        return array_values(array_map(static fn(array $r): array => [
            'userId' => (string) $r['userId'],
            'username' => (string) ($r['username'] ?? ''),
            'displayName' => (string) ($r['displayName'] ?? $r['username'] ?? ''),
            'avatarUrl' => $r['avatarUrl'] ?? null,
            'matchesPlayed' => (int) $r['matchesPlayed'],
            'wins' => (int) $r['wins'],
            'winRate' => (float) $r['winRate'],
            'avgScore' => (float) $r['avgScore'],
            'bestScore' => (int) $r['bestScore'],
            'worstScore' => (int) $r['worstScore'],
            'totalPoints' => (int) $r['totalPoints'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Unified single-user career statistics + recent match history.
     *
     * @return array<string, mixed>
     */
    public function userStats(string $userId, string $source = 'all'): array
    {
        $union = $this->unifiedEntriesSubquery($source);
        $stmt = $this->pdo->prepare(
            "SELECT e.matchId, e.source, e.title, e.playedAt, e.totalScore, e.faceValueScore,
                    e.bonusScore, e.catastropheScore, e.placement, e.isWinner, e.dominantColor
             FROM ({$union}) e
             WHERE e.userId = ?
             ORDER BY e.playedAt DESC
             LIMIT 100"
        );
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $matches = count($rows);
        $wins = 0;
        $sum = 0;
        $best = null;
        $onlineCount = 0;
        $tabletopCount = 0;
        $colorFreq = [];

        foreach ($rows as $r) {
            $sc = (int) $r['totalScore'];
            $sum += $sc;
            if ($best === null || $sc > $best) {
                $best = $sc;
            }
            if ((int) $r['isWinner'] === 1) {
                $wins++;
            }
            if ($r['source'] === 'online') {
                $onlineCount++;
            } else {
                $tabletopCount++;
            }
            $col = (string) ($r['dominantColor'] ?? '');
            if ($col !== '') {
                $colorFreq[$col] = ($colorFreq[$col] ?? 0) + 1;
            }
        }
        arsort($colorFreq);
        $favoriteColor = $colorFreq !== [] ? (string) array_key_first($colorFreq) : null;

        return [
            'userId' => $userId,
            'summary' => [
                'matchesPlayed' => $matches,
                'onlineMatches' => $onlineCount,
                'tabletopMatches' => $tabletopCount,
                'wins' => $wins,
                'winRate' => $matches > 0 ? round($wins / $matches, 4) : 0.0,
                'avgScore' => $matches > 0 ? round($sum / $matches, 1) : 0.0,
                'bestScore' => $best ?? 0,
                'totalPoints' => $sum,
                'favoriteColor' => $favoriteColor,
            ],
            'colorBreakdown' => $colorFreq,
            'history' => array_values(array_map(static fn(array $r): array => [
                'matchId' => (string) $r['matchId'],
                'source' => (string) $r['source'],
                'title' => (string) $r['title'],
                'playedAt' => (string) $r['playedAt'],
                'totalScore' => (int) $r['totalScore'],
                'faceValueScore' => (int) $r['faceValueScore'],
                'bonusScore' => (int) $r['bonusScore'],
                'catastropheScore' => (int) $r['catastropheScore'],
                'placement' => (int) $r['placement'],
                'isWinner' => (int) $r['isWinner'] === 1,
                'dominantColor' => $r['dominantColor'],
            ], $rows)),
        ];
    }

    /**
     * Head-to-head comparison between two Beyond users across shared matches.
     *
     * @return array<string, mixed>
     */
    public function compare(string $userA, string $userB, string $source = 'all'): array
    {
        $statsA = $this->userStats($userA, $source);
        $statsB = $this->userStats($userB, $source);

        $mapA = [];
        foreach ($statsA['history'] as $h) {
            $mapA[$h['source'] . ':' . $h['matchId']] = $h;
        }

        $shared = 0;
        $winsA = 0;
        $winsB = 0;
        $ties = 0;
        foreach ($statsB['history'] as $hb) {
            $key = $hb['source'] . ':' . $hb['matchId'];
            if (!isset($mapA[$key])) {
                continue;
            }
            $ha = $mapA[$key];
            $shared++;
            if ($ha['totalScore'] > $hb['totalScore']) {
                $winsA++;
            } elseif ($hb['totalScore'] > $ha['totalScore']) {
                $winsB++;
            } else {
                $ties++;
            }
        }

        return [
            'userA' => $statsA['summary'] + ['userId' => $userA],
            'userB' => $statsB['summary'] + ['userId' => $userB],
            'headToHead' => [
                'sharedMatches' => $shared,
                'winsA' => $winsA,
                'winsB' => $winsB,
                'ties' => $ties,
            ],
        ];
    }

    private function unifiedEntriesSubquery(string $source): string
    {
        $online = "SELECT p.matchId, 'online' AS source, m.title, COALESCE(m.finishedAt, m.updatedAt) AS playedAt,
                          p.userId, p.finalScore AS totalScore, p.faceValueScore, p.bonusScore,
                          p.catastropheScore, COALESCE(p.placement, 1) AS placement, p.isWinner, p.dominantColor
                   FROM DoomlingsMatchPlayer p
                   INNER JOIN DoomlingsMatch m ON m.id = p.matchId
                   WHERE m.status = 'finished' AND p.status = 'joined' AND p.userId IS NOT NULL";

        $tabletop = "SELECT p.matchId, 'tabletop' AS source, m.title, CAST(m.playedDate AS DATETIME) AS playedAt,
                            p.userId, p.totalScore, p.faceValueScore, p.bonusScore,
                            p.catastropheScore, p.placement, p.isWinner, p.dominantColor
                     FROM DoomlingsTabletopPlayer p
                     INNER JOIN DoomlingsTabletopMatch m ON m.id = p.matchId
                     WHERE p.userId IS NOT NULL";

        return match ($source) {
            'online' => $online,
            'tabletop' => $tabletop,
            default => "({$online}) UNION ALL ({$tabletop})",
        };
    }

    /** @param list<array<string, mixed>> $players */
    private function insertPlayers(string $matchId, array $players): void
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO DoomlingsTabletopPlayer
                (id, matchId, userId, guestName, seatIndex, entryMode, genePool, handCount,
                 cardsJson, faceValueScore, bonusScore, catastropheScore, totalScore,
                 placement, isWinner, dominantColor, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))'
        );
        foreach ($players as $idx => $p) {
            $ins->execute([
                Uuid::uuid7()->toString(),
                $matchId,
                $p['userId'] ?? null,
                $p['guestName'] ?? null,
                $idx,
                $p['entryMode'] ?? 'cards',
                (int) ($p['genePool'] ?? 5),
                (int) ($p['handCount'] ?? 0),
                json_encode($p['cards'] ?? [], JSON_UNESCAPED_UNICODE),
                (int) ($p['faceValueScore'] ?? 0),
                (int) ($p['bonusScore'] ?? 0),
                (int) ($p['catastropheScore'] ?? 0),
                (int) ($p['totalScore'] ?? 0),
                (int) ($p['placement'] ?? 1),
                !empty($p['isWinner']) ? 1 : 0,
                $p['dominantColor'] ?? null,
            ]);
        }
    }
}
