<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class BowlingRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * @param array{
     *     createdByUserId: string,
     *     playedDate: string,
     *     startTime: string|null,
     *     endTime: string|null,
     *     timezone: string,
     *     placeId: string|null,
     *     locationName: string|null,
     *     mode: string,
     *     photoBase64: string|null,
     *     photoMime: string|null,
     *     rounds: list<array{
     *         roundNumber: int,
     *         entries: list<array{
     *             position: int,
     *             userId: string|null,
     *             guestName: string|null,
     *             entryMode: string,
     *             framesJson: string|null,
     *             totalScore: int,
     *             handicap: int,
     *             strikes: int|null,
     *             spares: int|null,
     *             fouls: int|null,
     *             gutters: int|null,
     *             splits: int|null
     *         }>
     *     }>
     * } $data
     */
    public function createMatch(array $data): string
    {
        $matchId = Uuid::uuid7()->toString();
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO BowlingMatch
                    (id, createdByUserId, playedDate, startTime, endTime, timezone,
                     placeId, locationName, mode, photoBase64, photoMime, createdAt, updatedAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))'
            );
            $stmt->execute([
                $matchId,
                $data['createdByUserId'],
                $data['playedDate'],
                $data['startTime'],
                $data['endTime'],
                $data['timezone'],
                $data['placeId'],
                $data['locationName'],
                $data['mode'],
                $data['photoBase64'],
                $data['photoMime'],
            ]);

            $this->insertRounds($matchId, $data['rounds']);

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $matchId;
    }

    /**
     * @param array{
     *     playedDate: string,
     *     startTime: string|null,
     *     endTime: string|null,
     *     timezone: string,
     *     placeId: string|null,
     *     locationName: string|null,
     *     mode: string,
     *     updatePhoto: bool,
     *     photoBase64: string|null,
     *     photoMime: string|null,
     *     rounds: list<array{
     *         roundNumber: int,
     *         entries: list<array{
     *             position: int,
     *             userId: string|null,
     *             guestName: string|null,
     *             entryMode: string,
     *             framesJson: string|null,
     *             totalScore: int,
     *             handicap: int,
     *             strikes: int|null,
     *             spares: int|null,
     *             fouls: int|null,
     *             gutters: int|null,
     *             splits: int|null
     *         }>
     *     }>
     * } $data
     */
    public function updateMatch(string $matchId, array $data): void
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            if ($data['updatePhoto']) {
                $stmt = $this->pdo->prepare(
                    'UPDATE BowlingMatch
                     SET playedDate = ?, startTime = ?, endTime = ?, timezone = ?,
                         placeId = ?, locationName = ?, mode = ?,
                         photoBase64 = ?, photoMime = ?, updatedAt = NOW(3)
                     WHERE id = ?'
                );
                $stmt->execute([
                    $data['playedDate'],
                    $data['startTime'],
                    $data['endTime'],
                    $data['timezone'],
                    $data['placeId'],
                    $data['locationName'],
                    $data['mode'],
                    $data['photoBase64'],
                    $data['photoMime'],
                    $matchId,
                ]);
            } else {
                $stmt = $this->pdo->prepare(
                    'UPDATE BowlingMatch
                     SET playedDate = ?, startTime = ?, endTime = ?, timezone = ?,
                         placeId = ?, locationName = ?, mode = ?, updatedAt = NOW(3)
                     WHERE id = ?'
                );
                $stmt->execute([
                    $data['playedDate'],
                    $data['startTime'],
                    $data['endTime'],
                    $data['timezone'],
                    $data['placeId'],
                    $data['locationName'],
                    $data['mode'],
                    $matchId,
                ]);
            }

            // Runden & Einträge explizit entfernen (CASCADE als Sicherheitsnetz)
            $delEntries = $this->pdo->prepare(
                'DELETE e FROM BowlingPlayerEntry e
                 INNER JOIN BowlingRound r ON r.id = e.roundId
                 WHERE r.matchId = ?'
            );
            $delEntries->execute([$matchId]);

            $delRounds = $this->pdo->prepare('DELETE FROM BowlingRound WHERE matchId = ?');
            $delRounds->execute([$matchId]);

            $this->insertRounds($matchId, $data['rounds']);

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function deleteMatch(string $matchId): bool
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $delEntries = $this->pdo->prepare(
                'DELETE e FROM BowlingPlayerEntry e
                 INNER JOIN BowlingRound r ON r.id = e.roundId
                 WHERE r.matchId = ?'
            );
            $delEntries->execute([$matchId]);

            $delRounds = $this->pdo->prepare('DELETE FROM BowlingRound WHERE matchId = ?');
            $delRounds->execute([$matchId]);

            $delMatch = $this->pdo->prepare('DELETE FROM BowlingMatch WHERE id = ?');
            $delMatch->execute([$matchId]);
            $deleted = $delMatch->rowCount() > 0;

            if ($startedTx) {
                $this->pdo->commit();
            }
            return $deleted;
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    public function findMatchHeader(string $matchId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                m.id, m.createdByUserId, m.playedDate, m.startTime, m.endTime, m.timezone,
                m.placeId, m.locationName, m.mode,
                (m.photoBase64 IS NOT NULL AND m.photoBase64 <> \'\') AS hasPhoto,
                m.photoMime, m.createdAt, m.updatedAt,
                p.name AS placeName
             FROM BowlingMatch m
             LEFT JOIN DiscoverPlace p ON p.id = m.placeId
             WHERE m.id = ?
             LIMIT 1'
        );
        $stmt->execute([$matchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /** @return array{photoBase64: string, photoMime: string}|null */
    public function findPhotoByMatchId(string $matchId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT photoBase64, photoMime
             FROM BowlingMatch
             WHERE id = ? AND photoBase64 IS NOT NULL AND photoBase64 <> \'\'
             LIMIT 1'
        );
        $stmt->execute([$matchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'photoBase64' => (string) $row['photoBase64'],
            'photoMime' => (string) ($row['photoMime'] ?? 'image/jpeg'),
        ];
    }

    /** @return list<string> */
    public function findParticipantUserIds(string $matchId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT e.userId
             FROM BowlingPlayerEntry e
             INNER JOIN BowlingRound r ON r.id = e.roundId
             WHERE r.matchId = ? AND e.userId IS NOT NULL'
        );
        $stmt->execute([$matchId]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_map('strval', $rows));
    }

    /** @return array<string, mixed>|null */
    public function findMatchById(string $matchId): ?array
    {
        $header = $this->findMatchHeader($matchId);
        if ($header === null) {
            return null;
        }

        $roundsByMatch = $this->loadRoundsForMatches([$matchId]);

        return $this->hydrateMatch($header, $roundsByMatch[$matchId] ?? []);
    }

    /**
     * @param array{
     *     mode?: string|null,
     *     userId?: string|null,
     *     placeId?: string|null,
     *     from?: string|null,
     *     to?: string|null,
     *     sort?: string,
     *     limit?: int,
     *     offset?: int
     * } $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listMatches(array $filters): array
    {
        [$whereSql, $params] = $this->buildMatchFilter($filters);

        $countStmt = $this->pdo->prepare('SELECT COUNT(DISTINCT m.id) FROM BowlingMatch m ' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        if ($total === 0) {
            return ['items' => [], 'total' => 0];
        }

        $sort = $filters['sort'] ?? 'date_desc';
        $orderSql = match ($sort) {
            'date_asc' => 'm.playedDate ASC, COALESCE(m.startTime, \'00:00:00\') ASC, m.createdAt ASC',
            'high_score' => 'maxScore DESC, m.playedDate DESC, m.createdAt DESC',
            'rounds' => 'roundCount DESC, m.playedDate DESC, m.createdAt DESC',
            default => 'm.playedDate DESC, COALESCE(m.startTime, \'23:59:59\') DESC, m.createdAt DESC',
        };

        $limit = max(1, min(100, (int) ($filters['limit'] ?? 30)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $sql = 'SELECT
                    m.id, m.createdByUserId, m.playedDate, m.startTime, m.endTime, m.timezone,
                    m.placeId, m.locationName, m.mode,
                    (m.photoBase64 IS NOT NULL AND m.photoBase64 <> \'\') AS hasPhoto,
                    m.photoMime, m.createdAt, m.updatedAt,
                    p.name AS placeName,
                    (SELECT COUNT(*) FROM BowlingRound r WHERE r.matchId = m.id) AS roundCount,
                    (SELECT COALESCE(MAX(e.totalScore), 0)
                     FROM BowlingPlayerEntry e
                     INNER JOIN BowlingRound r2 ON r2.id = e.roundId
                     WHERE r2.matchId = m.id) AS maxScore
                FROM BowlingMatch m
                LEFT JOIN DiscoverPlace p ON p.id = m.placeId
                ' . $whereSql . '
                GROUP BY m.id
                ORDER BY ' . $orderSql . '
                LIMIT ? OFFSET ?';

        $stmt = $this->pdo->prepare($sql);
        $bindParams = array_values($params);
        foreach ($bindParams as $idx => $val) {
            $stmt->bindValue($idx + 1, $val);
        }
        $stmt->bindValue(count($bindParams) + 1, $limit, PDO::PARAM_INT);
        $stmt->bindValue(count($bindParams) + 2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $matchIds = array_map(static fn (array $r): string => (string) $r['id'], $rows);
        $roundsByMatch = $this->loadRoundsForMatches($matchIds);

        $items = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $items[] = $this->hydrateMatch($row, $roundsByMatch[$id] ?? []);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Lädt alle Runden-Einträge (inkl. Match-Metadaten) für Rangliste,
     * Einzelstatistiken und Vergleich — gefiltert nach Modus/Ort/Zeitraum.
     *
     * @param array{
     *     mode?: string|null,
     *     placeId?: string|null,
     *     from?: string|null,
     *     to?: string|null,
     *     userId?: string|null
     * } $filters
     * @return list<array<string, mixed>>
     */
    public function fetchMatchEntriesForAnalytics(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['mode'])) {
            $where[] = 'm.mode = ?';
            $params[] = $filters['mode'];
        }
        if (!empty($filters['placeId'])) {
            $where[] = 'm.placeId = ?';
            $params[] = $filters['placeId'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'm.playedDate >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'm.playedDate <= ?';
            $params[] = $filters['to'];
        }
        if (!empty($filters['userId'])) {
            $where[] = 'EXISTS (
                SELECT 1 FROM BowlingPlayerEntry e2
                INNER JOIN BowlingRound r2 ON r2.id = e2.roundId
                WHERE r2.matchId = m.id AND e2.userId = ?
            )';
            $params[] = $filters['userId'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $sql = 'SELECT
                    m.id AS matchId, m.playedDate, m.startTime, m.mode, m.placeId,
                    COALESCE(p.name, m.locationName) AS placeLabel,
                    r.id AS roundId, r.roundNumber,
                    e.id AS entryId, e.position, e.userId, e.guestName, e.entryMode,
                    e.totalScore, e.handicap, e.strikes, e.spares, e.fouls, e.gutters, e.splits,
                    e.framesJson,
                    u.displayName, u.image AS avatarUrl
                FROM BowlingMatch m
                INNER JOIN BowlingRound r ON r.matchId = m.id
                INNER JOIN BowlingPlayerEntry e ON e.roundId = r.id
                LEFT JOIN DiscoverPlace p ON p.id = m.placeId
                LEFT JOIN User u ON u.id = e.userId
                ' . $whereSql . '
                ORDER BY m.playedDate ASC, COALESCE(m.startTime, \'00:00:00\') ASC, m.createdAt ASC, r.roundNumber ASC, e.position ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param list<array{
     *     roundNumber: int,
     *     entries: list<array{
     *         position: int,
     *         userId: string|null,
     *         guestName: string|null,
     *         entryMode: string,
     *         framesJson: string|null,
     *         totalScore: int,
     *         handicap: int,
     *         strikes: int|null,
     *         spares: int|null,
     *         fouls: int|null,
     *         gutters: int|null,
     *         splits: int|null
     *     }>
     * }> $rounds
     */
    private function insertRounds(string $matchId, array $rounds): void
    {
        $roundStmt = $this->pdo->prepare(
            'INSERT INTO BowlingRound (id, matchId, roundNumber) VALUES (?, ?, ?)'
        );
        $entryStmt = $this->pdo->prepare(
            'INSERT INTO BowlingPlayerEntry
                (id, roundId, position, userId, guestName, entryMode, framesJson,
                 totalScore, handicap, strikes, spares, fouls, gutters, splits)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($rounds as $round) {
            $roundId = Uuid::uuid7()->toString();
            $roundStmt->execute([$roundId, $matchId, $round['roundNumber']]);

            foreach ($round['entries'] as $entry) {
                $entryStmt->execute([
                    Uuid::uuid7()->toString(),
                    $roundId,
                    $entry['position'],
                    $entry['userId'],
                    $entry['guestName'],
                    $entry['entryMode'],
                    $entry['framesJson'],
                    $entry['totalScore'],
                    $entry['handicap'],
                    $entry['strikes'],
                    $entry['spares'],
                    $entry['fouls'],
                    $entry['gutters'],
                    $entry['splits'],
                ]);
            }
        }
    }

    /**
     * @param list<string> $matchIds
     * @return array<string, list<array<string, mixed>>>
     */
    private function loadRoundsForMatches(array $matchIds): array
    {
        if ($matchIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($matchIds), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT
                r.id AS roundId, r.matchId, r.roundNumber,
                e.id AS entryId, e.position, e.userId, e.guestName, e.entryMode,
                e.framesJson, e.totalScore, e.handicap,
                e.strikes, e.spares, e.fouls, e.gutters, e.splits,
                u.displayName, u.image AS avatarUrl
             FROM BowlingRound r
             LEFT JOIN BowlingPlayerEntry e ON e.roundId = r.id
             LEFT JOIN User u ON u.id = e.userId
             WHERE r.matchId IN (' . $placeholders . ')
             ORDER BY r.roundNumber ASC, e.position ASC'
        );
        $stmt->execute($matchIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];
        foreach ($rows as $row) {
            $matchId = (string) $row['matchId'];
            $roundId = (string) $row['roundId'];

            if (!isset($grouped[$matchId][$roundId])) {
                $grouped[$matchId][$roundId] = [
                    'id' => $roundId,
                    'roundNumber' => (int) $row['roundNumber'],
                    'entries' => [],
                ];
            }

            if ($row['entryId'] !== null) {
                $frames = null;
                if (is_string($row['framesJson']) && $row['framesJson'] !== '') {
                    $decoded = json_decode($row['framesJson'], true);
                    $frames = is_array($decoded) ? $decoded : null;
                }

                $grouped[$matchId][$roundId]['entries'][] = [
                    'id' => (string) $row['entryId'],
                    'position' => (int) $row['position'],
                    'userId' => $row['userId'] !== null ? (string) $row['userId'] : null,
                    'displayName' => $row['displayName'] !== null ? (string) $row['displayName'] : null,
                    'avatarUrl' => $row['avatarUrl'] !== null ? (string) $row['avatarUrl'] : null,
                    'guestName' => $row['guestName'] !== null ? (string) $row['guestName'] : null,
                    'isGuest' => $row['userId'] === null,
                    'entryMode' => (string) $row['entryMode'],
                    'frames' => $frames,
                    'totalScore' => (int) $row['totalScore'],
                    'handicap' => (int) $row['handicap'],
                    'strikes' => $row['strikes'] !== null ? (int) $row['strikes'] : null,
                    'spares' => $row['spares'] !== null ? (int) $row['spares'] : null,
                    'fouls' => $row['fouls'] !== null ? (int) $row['fouls'] : null,
                    'gutters' => $row['gutters'] !== null ? (int) $row['gutters'] : null,
                    'splits' => $row['splits'] !== null ? (int) $row['splits'] : null,
                ];
            }
        }

        $result = [];
        foreach ($grouped as $matchId => $roundsMap) {
            $result[$matchId] = array_values($roundsMap);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $rounds
     * @return array<string, mixed>
     */
    private function hydrateMatch(array $row, array $rounds): array
    {
        return [
            'id' => (string) $row['id'],
            'createdByUserId' => $row['createdByUserId'] !== null ? (string) $row['createdByUserId'] : null,
            'playedDate' => (string) $row['playedDate'],
            'startTime' => $this->normalizeTime($row['startTime'] ?? null),
            'endTime' => $this->normalizeTime($row['endTime'] ?? null),
            'timezone' => (string) $row['timezone'],
            'placeId' => $row['placeId'] !== null ? (string) $row['placeId'] : null,
            'placeName' => $row['placeName'] !== null ? (string) $row['placeName'] : null,
            'locationName' => $row['locationName'] !== null ? (string) $row['locationName'] : null,
            'mode' => (string) $row['mode'],
            'hasPhoto' => (bool) ($row['hasPhoto'] ?? false),
            'photoMime' => $row['photoMime'] !== null ? (string) $row['photoMime'] : null,
            'rounds' => $rounds,
            'createdAt' => $this->toIsoUtc((string) $row['createdAt']),
            'updatedAt' => $this->toIsoUtc((string) $row['updatedAt']),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<string>}
     */
    private function buildMatchFilter(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['mode'])) {
            $where[] = 'm.mode = ?';
            $params[] = (string) $filters['mode'];
        }
        if (!empty($filters['placeId'])) {
            $where[] = 'm.placeId = ?';
            $params[] = (string) $filters['placeId'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'm.playedDate >= ?';
            $params[] = (string) $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'm.playedDate <= ?';
            $params[] = (string) $filters['to'];
        }
        if (!empty($filters['userId'])) {
            $where[] = 'EXISTS (
                SELECT 1 FROM BowlingPlayerEntry e
                INNER JOIN BowlingRound r ON r.id = e.roundId
                WHERE r.matchId = m.id AND e.userId = ?
            )';
            $params[] = (string) $filters['userId'];
        }

        return [
            $where === [] ? '' : 'WHERE ' . implode(' AND ', $where),
            $params,
        ];
    }

    private function normalizeTime(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return substr($value, 0, 5);
    }

    private function toIsoUtc(string $value): string
    {
        try {
            $dt = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
            return $dt->format('Y-m-d\TH:i:s.v\Z');
        } catch (\Throwable) {
            return $value;
        }
    }
}
