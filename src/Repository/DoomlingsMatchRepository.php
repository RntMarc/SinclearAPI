<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

/**
 * Persistence for online Doomlings matches (live & async), participants, and event log.
 */
final readonly class DoomlingsMatchRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /** @return array<string, mixed>|null */
    public function findById(string $matchId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, title, mode, status, createdByUserId, stateVersion, currentEra,
                    catastropheCount, phase, activePlayerSeat, firstPlayerSeat, winnerUserId,
                    stateJson, turnStartedAt, turnNotifiedAt, startedAt, finishedAt, timezone,
                    createdAt, updatedAt
             FROM DoomlingsMatch
             WHERE id = ?
             LIMIT 1'
        );
        $stmt->execute([$matchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function listPlayers(string $matchId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.matchId, p.userId, p.seatIndex, p.status, p.genePool,
                    p.faceValueScore, p.bonusScore, p.catastropheScore, p.finalScore,
                    p.placement, p.isWinner, p.traitCount, p.dominantCount, p.dominantColor,
                    p.joinedAt, p.createdAt,
                    u.displayName AS username, u.displayName, u.image AS avatarUrl
             FROM DoomlingsMatchPlayer p
             LEFT JOIN User u ON u.id = p.userId
             WHERE p.matchId = ?
             ORDER BY p.seatIndex ASC'
        );
        $stmt->execute([$matchId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function isParticipant(string $matchId, string $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM DoomlingsMatchPlayer
             WHERE matchId = ? AND userId = ? AND status IN ('invited','joined')
             LIMIT 1"
        );
        $stmt->execute([$matchId, $userId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listMatchesForUser(string $userId, string $filter, int $page, int $limit): array
    {
        $offset = ($page - 1) * $limit;
        $where = match ($filter) {
            'open' => "m.status = 'lobby'",
            'finished' => "m.status = 'finished' AND EXISTS (SELECT 1 FROM DoomlingsMatchPlayer p WHERE p.matchId = m.id AND p.userId = :uid AND p.status = 'joined')",
            default => "m.status IN ('lobby','active') AND EXISTS (SELECT 1 FROM DoomlingsMatchPlayer p WHERE p.matchId = m.id AND p.userId = :uid AND p.status IN ('invited','joined'))",
        };

        $countSql = "SELECT COUNT(*) FROM DoomlingsMatch m WHERE {$where}";
        $countStmt = $this->pdo->prepare($countSql);
        if (str_contains($where, ':uid')) {
            $countStmt->bindValue(':uid', $userId);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT m.id, m.title, m.mode, m.status, m.createdByUserId, m.stateVersion,
                       m.currentEra, m.catastropheCount, m.phase, m.activePlayerSeat,
                       m.winnerUserId, m.turnStartedAt, m.startedAt, m.finishedAt,
                       m.timezone, m.createdAt, m.updatedAt
                FROM DoomlingsMatch m
                WHERE {$where}
                ORDER BY m.updatedAt DESC
                LIMIT :limit OFFSET :offset";
        $stmt = $this->pdo->prepare($sql);
        if (str_contains($where, ':uid')) {
            $stmt->bindValue(':uid', $userId);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            $row['players'] = $this->listPlayers((string) $row['id']);
        }
        unset($row);

        return ['items' => $rows, 'total' => $total];
    }

    /**
     * @param list<string> $invitedUserIds
     */
    public function createLobby(
        string $creatorUserId,
        string $title,
        string $mode,
        string $timezone,
        array $invitedUserIds,
    ): string {
        $matchId = Uuid::uuid7()->toString();
        $tx = !$this->pdo->inTransaction();
        if ($tx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO DoomlingsMatch
                    (id, title, mode, status, createdByUserId, stateVersion, phase, timezone, createdAt, updatedAt)
                 VALUES (?, ?, ?, 'lobby', ?, 1, 'lobby', ?, NOW(3), NOW(3))"
            );
            $stmt->execute([$matchId, $title, $mode, $creatorUserId, $timezone]);

            $insertPlayer = $this->pdo->prepare(
                'INSERT INTO DoomlingsMatchPlayer
                    (id, matchId, userId, seatIndex, status, joinedAt, createdAt, updatedAt)
                 VALUES (?, ?, ?, ?, ?, ?, NOW(3), NOW(3))'
            );
            $insertPlayer->execute([Uuid::uuid7()->toString(), $matchId, $creatorUserId, 0, 'joined', gmdate('Y-m-d H:i:s.v')]);

            $seat = 1;
            foreach (array_unique($invitedUserIds) as $uid) {
                if ($uid === '' || $uid === $creatorUserId) {
                    continue;
                }
                $insertPlayer->execute([Uuid::uuid7()->toString(), $matchId, $uid, $seat++, 'invited', null]);
            }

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

    public function upsertParticipantStatus(string $matchId, string $userId, string $status): void
    {
        $existing = $this->pdo->prepare('SELECT id FROM DoomlingsMatchPlayer WHERE matchId = ? AND userId = ? LIMIT 1');
        $existing->execute([$matchId, $userId]);
        $id = $existing->fetchColumn();

        if (is_string($id)) {
            $upd = $this->pdo->prepare(
                "UPDATE DoomlingsMatchPlayer
                 SET status = ?, joinedAt = IF(? = 'joined' AND joinedAt IS NULL, NOW(3), joinedAt), updatedAt = NOW(3)
                 WHERE id = ?"
            );
            $upd->execute([$status, $status, $id]);
        } else {
            $maxStmt = $this->pdo->prepare('SELECT COALESCE(MAX(seatIndex), -1) FROM DoomlingsMatchPlayer WHERE matchId = ?');
            $maxStmt->execute([$matchId]);
            $nextSeat = (int) $maxStmt->fetchColumn() + 1;

            $ins = $this->pdo->prepare(
                "INSERT INTO DoomlingsMatchPlayer (id, matchId, userId, seatIndex, status, joinedAt, createdAt, updatedAt)
                 VALUES (?, ?, ?, ?, ?, IF(? = 'joined', NOW(3), NULL), NOW(3), NOW(3))"
            );
            $ins->execute([Uuid::uuid7()->toString(), $matchId, $userId, $nextSeat, $status, $status]);
        }

        $this->pdo->prepare('UPDATE DoomlingsMatch SET updatedAt = NOW(3) WHERE id = ?')->execute([$matchId]);
    }

    /**
     * Re-indexes joined players to seats 0..N-1 and activates the match with initial engine state.
     *
     * @param list<string> $orderedUserIds
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     */
    public function startMatch(string $matchId, array $orderedUserIds, array $state, array $events): void
    {
        $tx = !$this->pdo->inTransaction();
        if ($tx) {
            $this->pdo->beginTransaction();
        }
        try {
            // Remove declined/unaccepted invites on start so seats are contiguous 0..N-1
            $this->pdo->prepare("DELETE FROM DoomlingsMatchPlayer WHERE matchId = ? AND status <> 'joined'")
                ->execute([$matchId]);

            $updSeat = $this->pdo->prepare('UPDATE DoomlingsMatchPlayer SET seatIndex = ?, updatedAt = NOW(3) WHERE matchId = ? AND userId = ?');
            foreach ($orderedUserIds as $seat => $uid) {
                $updSeat->execute([$seat, $matchId, $uid]);
            }

            $updMatch = $this->pdo->prepare(
                "UPDATE DoomlingsMatch
                 SET status = 'active',
                     stateVersion = stateVersion + 1,
                     currentEra = ?,
                     catastropheCount = ?,
                     phase = ?,
                     activePlayerSeat = ?,
                     firstPlayerSeat = ?,
                     stateJson = ?,
                     startedAt = NOW(3),
                     turnStartedAt = NOW(3),
                     updatedAt = NOW(3)
                 WHERE id = ? AND status = 'lobby'"
            );
            $updMatch->execute([
                (int) ($state['currentEra'] ?? 1),
                count((array) ($state['catastrophesRevealed'] ?? [])),
                (string) ($state['phase'] ?? 'player_turn'),
                (int) ($state['activePlayerSeat'] ?? 0),
                (int) ($state['firstPlayerSeat'] ?? 0),
                json_encode($state, JSON_UNESCAPED_UNICODE),
                $matchId,
            ]);

            $this->appendEvents($matchId, $events, $orderedUserIds);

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

    /**
     * Atomically persists a new engine state using Optimistic Locking (`stateVersion = $expectedVersion`).
     *
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     * @param list<string> $seatToUserId
     * @return bool False if version conflict occurred
     */
    public function saveState(
        string $matchId,
        int $expectedVersion,
        array $state,
        array $events,
        array $seatToUserId,
        bool $turnChanged,
    ): bool {
        $isFinished = ($state['phase'] ?? '') === 'finished';
        $winnerUserId = null;

        $tx = !$this->pdo->inTransaction();
        if ($tx) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($isFinished && is_array($state['scores'] ?? null)) {
                foreach ($state['scores'] as $sc) {
                    if (!empty($sc['isWinner'])) {
                        $winnerUserId = $seatToUserId[(int) $sc['seatIndex']] ?? null;
                        break;
                    }
                }
            }

            $stmt = $this->pdo->prepare(
                "UPDATE DoomlingsMatch
                 SET status = IF(:finished = 1, 'finished', 'active'),
                     stateVersion = stateVersion + 1,
                     currentEra = :era,
                     catastropheCount = :cats,
                     phase = :phase,
                     activePlayerSeat = :activeSeat,
                     firstPlayerSeat = :firstSeat,
                     winnerUserId = IF(:finished2 = 1, :winnerId, winnerUserId),
                     stateJson = :stateJson,
                     turnStartedAt = IF(:turnChanged = 1, NOW(3), turnStartedAt),
                     turnNotifiedAt = IF(:turnChanged2 = 1, NULL, turnNotifiedAt),
                     finishedAt = IF(:finished3 = 1, NOW(3), finishedAt),
                     updatedAt = NOW(3)
                 WHERE id = :id AND stateVersion = :expectedVersion AND status = 'active'"
            );
            $stmt->execute([
                ':finished' => $isFinished ? 1 : 0,
                ':finished2' => $isFinished ? 1 : 0,
                ':finished3' => $isFinished ? 1 : 0,
                ':era' => (int) ($state['currentEra'] ?? 1),
                ':cats' => count((array) ($state['catastrophesRevealed'] ?? [])),
                ':phase' => (string) ($state['phase'] ?? 'player_turn'),
                ':activeSeat' => (int) ($state['activePlayerSeat'] ?? 0),
                ':firstSeat' => (int) ($state['firstPlayerSeat'] ?? 0),
                ':winnerId' => $winnerUserId,
                ':stateJson' => json_encode($state, JSON_UNESCAPED_UNICODE),
                ':turnChanged' => $turnChanged ? 1 : 0,
                ':turnChanged2' => $turnChanged ? 1 : 0,
                ':id' => $matchId,
                ':expectedVersion' => $expectedVersion,
            ]);

            if ($stmt->rowCount() === 0) {
                if ($tx) {
                    $this->pdo->rollBack();
                }
                return false;
            }

            // Sync player summary columns (genePool, traitCount, scores on finish)
            $scoresBySeat = [];
            if ($isFinished && is_array($state['scores'] ?? null)) {
                foreach ($state['scores'] as $sc) {
                    $scoresBySeat[(int) $sc['seatIndex']] = $sc;
                }
            }

            $updPlayer = $this->pdo->prepare(
                'UPDATE DoomlingsMatchPlayer
                 SET genePool = ?, traitCount = ?,
                     faceValueScore = ?, bonusScore = ?, catastropheScore = ?, finalScore = ?,
                     placement = ?, isWinner = ?, dominantCount = ?, dominantColor = ?, updatedAt = NOW(3)
                 WHERE matchId = ? AND seatIndex = ?'
            );
            foreach ($state['players'] as $p) {
                $seat = (int) $p['seatIndex'];
                $sc = $scoresBySeat[$seat] ?? null;
                $updPlayer->execute([
                    (int) $p['genePool'],
                    count((array) $p['traitPile']),
                    $sc !== null ? (int) $sc['faceValueScore'] : 0,
                    $sc !== null ? (int) $sc['bonusScore'] : 0,
                    $sc !== null ? (int) $sc['catastropheScore'] : 0,
                    $sc !== null ? (int) $sc['totalScore'] : 0,
                    $sc !== null ? (int) $sc['placement'] : null,
                    $sc !== null && !empty($sc['isWinner']) ? 1 : 0,
                    $sc !== null ? (int) $sc['dominantCount'] : 0,
                    $sc !== null ? $sc['dominantColor'] : null,
                    $matchId,
                    $seat,
                ]);
            }

            $this->appendEvents($matchId, $events, $seatToUserId);

            if ($tx) {
                $this->pdo->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($tx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    public function listRecentEvents(string $matchId, int $limit = 40): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT seq, actorUserId, eventType, payloadJson, createdAt
             FROM DoomlingsMatchEvent
             WHERE matchId = ?
             ORDER BY seq DESC
             LIMIT ?'
        );
        $stmt->bindValue(1, $matchId);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);

        return array_values(array_map(static fn(array $r): array => [
            'seq' => (int) $r['seq'],
            'actorUserId' => $r['actorUserId'],
            'eventType' => (string) $r['eventType'],
            'payload' => json_decode((string) $r['payloadJson'], true) ?: [],
            'createdAt' => (string) $r['createdAt'],
        ], $rows));
    }

    public function deleteMatch(string $matchId): void
    {
        $this->pdo->prepare('DELETE FROM DoomlingsMatchEvent WHERE matchId = ?')->execute([$matchId]);
        $this->pdo->prepare('DELETE FROM DoomlingsMatchPlayer WHERE matchId = ?')->execute([$matchId]);
        $this->pdo->prepare('DELETE FROM DoomlingsMatch WHERE id = ?')->execute([$matchId]);
    }

    /** @return list<array<string, mixed>> */
    public function findAsyncMatchesNeedingReminder(int $hoursThreshold = 24): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, title, activePlayerSeat, stateJson
             FROM DoomlingsMatch
             WHERE mode = 'async'
               AND status = 'active'
               AND turnStartedAt IS NOT NULL
               AND turnStartedAt < DATE_SUB(NOW(3), INTERVAL ? HOUR)
               AND (turnNotifiedAt IS NULL OR turnNotifiedAt < DATE_SUB(NOW(3), INTERVAL 24 HOUR))"
        );
        $stmt->execute([$hoursThreshold]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function markTurnReminderSent(string $matchId): void
    {
        $this->pdo->prepare('UPDATE DoomlingsMatch SET turnNotifiedAt = NOW(3) WHERE id = ?')->execute([$matchId]);
    }

    public function deleteStaleLobbies(int $daysOld = 7): int
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM DoomlingsMatch WHERE status = 'lobby' AND updatedAt < DATE_SUB(NOW(3), INTERVAL ? DAY)"
        );
        $stmt->execute([$daysOld]);
        return $stmt->rowCount();
    }

    /**
     * @param list<array<string, mixed>> $events
     * @param list<string> $seatToUserId
     */
    private function appendEvents(string $matchId, array $events, array $seatToUserId): void
    {
        if ($events === []) {
            return;
        }
        $ins = $this->pdo->prepare(
            'INSERT IGNORE INTO DoomlingsMatchEvent (id, matchId, seq, actorUserId, eventType, payloadJson, createdAt)
             VALUES (?, ?, ?, ?, ?, ?, NOW(3))'
        );
        foreach ($events as $ev) {
            $seat = $ev['actorSeat'] ?? null;
            $actorUid = is_int($seat) ? ($seatToUserId[$seat] ?? null) : null;
            $ins->execute([
                Uuid::uuid7()->toString(),
                $matchId,
                (int) $ev['seq'],
                $actorUid,
                (string) $ev['eventType'],
                json_encode($ev['payload'] ?? [], JSON_UNESCAPED_UNICODE),
            ]);
        }
    }
}
