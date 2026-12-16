<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;

/**
 * Datenzugriff fuer abgeschlossene Minecraft-Spielsessionen.
 *
 * Sessions werden vom Plugin beim Verlassen/Stoppen gemeldet und enthalten
 * Delta-Zaehler der Session. Die Statistiken werden ueber
 * {@see MinecraftStatRepository} in `MinecraftStatKey` aufgeloest.
 */
final readonly class MinecraftSessionRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * Legt eine Session an, falls die sessionId noch nicht existiert.
     *
     * @return bool true, wenn die Session neu gespeichert wurde
     */
    public function insertIfNew(
        string $id,
        int $sourceId,
        string $playerUuid,
        string $startedAt,
        string $endedAt,
        int $durationTicks,
        string $receivedAt,
    ): bool {
        $stmt = $this->pdo->prepare(
            'INSERT INTO MinecraftSession
                (id, sourceId, playerUuid, startedAt, endedAt, durationTicks, receivedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = id'
        );
        $stmt->execute([$id, $sourceId, $playerUuid, $startedAt, $endedAt, $durationTicks, $receivedAt]);

        return $stmt->rowCount() === 1;
    }

    /**
     * @param list<array{statKeyId: int, value: int}> $rows
     */
    public function insertStats(string $sessionId, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO MinecraftSessionStat (sessionId, statKeyId, value)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value)'
        );
        foreach ($rows as $row) {
            $stmt->execute([$sessionId, $row['statKeyId'], $row['value']]);
        }
    }

    /**
     * @return list<array{id: string, serverId: string, world: string, startedAt: string, endedAt: string, durationTicks: int}>
     */
    public function findPlayerSessions(
        string $playerUuid,
        ?string $serverId,
        int $limit,
        ?string $world = null,
    ): array {
        $sql = 'SELECT s.id, src.serverId, src.world, s.startedAt, s.endedAt, s.durationTicks
                FROM MinecraftSession s
                INNER JOIN MinecraftSource src ON src.id = s.sourceId
                WHERE s.playerUuid = ?';
        $params = [$playerUuid];

        if ($serverId !== null) {
            $sql .= ' AND src.serverId = ?';
            $params[] = $serverId;
        }
        if ($world !== null) {
            $sql .= ' AND src.world = ?';
            $params[] = $world;
        }

        $sql .= ' ORDER BY s.endedAt DESC, s.id DESC LIMIT ' . max(1, $limit);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[] = [
                'id' => (string) $row['id'],
                'serverId' => (string) $row['serverId'],
                'world' => (string) $row['world'],
                'startedAt' => (string) $row['startedAt'],
                'endedAt' => (string) $row['endedAt'],
                'durationTicks' => (int) $row['durationTicks'],
            ];
        }

        return $result;
    }

    /**
     * @return list<array{
     *     id: string,
     *     serverId: string,
     *     world: string,
     *     startedAt: string,
     *     endedAt: string,
     *     durationTicks: int,
     *     playerUuid: string,
     *     playerName: string|null,
     *     linkedUserId: string|null,
     *     avatarUrl: string|null
     * }>
     */
    public function findRecentSessions(?string $serverId, int $limit, ?string $world = null): array
    {
        $sql = 'SELECT s.id, src.serverId, src.world, s.startedAt, s.endedAt, s.durationTicks,
                       s.playerUuid, p.name AS playerName, ga.userId AS linkedUserId, ga.avatarUrl
                FROM MinecraftSession s
                INNER JOIN MinecraftSource src ON src.id = s.sourceId
                INNER JOIN MinecraftPlayer p ON p.uuid = s.playerUuid
                LEFT JOIN GameAccount ga ON ga.game = \'minecraft\' AND ga.accountId = s.playerUuid';
        $conditions = [];
        $params = [];

        if ($serverId !== null) {
            $conditions[] = 'src.serverId = ?';
            $params[] = $serverId;
        }
        if ($world !== null) {
            $conditions[] = 'src.world = ?';
            $params[] = $world;
        }
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY s.endedAt DESC, s.id DESC LIMIT ' . max(1, $limit);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[] = [
                'id' => (string) $row['id'],
                'serverId' => (string) $row['serverId'],
                'world' => (string) $row['world'],
                'startedAt' => (string) $row['startedAt'],
                'endedAt' => (string) $row['endedAt'],
                'durationTicks' => (int) $row['durationTicks'],
                'playerUuid' => (string) $row['playerUuid'],
                'playerName' => $row['playerName'] !== null ? (string) $row['playerName'] : null,
                'linkedUserId' => $row['linkedUserId'] !== null ? (string) $row['linkedUserId'] : null,
                'avatarUrl' => $row['avatarUrl'] !== null ? (string) $row['avatarUrl'] : null,
            ];
        }

        return $result;
    }

    /**
     * @param list<string> $sessionIds
     * @return array<string, array<string, array<string, int>>> Map sessionId => category => stat => value
     */
    public function getStatsBySessionIds(array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($sessionIds), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT ss.sessionId, k.category, k.stat, ss.value
             FROM MinecraftSessionStat ss
             INNER JOIN MinecraftStatKey k ON k.id = ss.statKeyId
             WHERE ss.sessionId IN (' . $placeholders . ')
             ORDER BY ss.sessionId ASC, k.category ASC, k.stat ASC'
        );
        $stmt->execute($sessionIds);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['sessionId']][(string) $row['category']][(string) $row['stat']] = (int) $row['value'];
        }

        return $result;
    }

    /**
     * Schlanke Abfrage fuer Aktivitaets-Heatmaps und Spielzeit-Verlaeufe ab
     * `$sinceUtc` (ohne Session-Einzelzaehler).
     *
     * @return list<array{endedAt: string, durationTicks: int, playerUuid: string}>
     */
    public function findSessionsForActivity(
        ?string $serverId,
        ?string $world,
        ?string $playerUuid,
        string $sinceUtc,
    ): array {
        $sql = 'SELECT s.endedAt, s.durationTicks, s.playerUuid
                FROM MinecraftSession s
                INNER JOIN MinecraftSource src ON src.id = s.sourceId
                WHERE s.endedAt >= ?';
        $params = [$sinceUtc];

        if ($serverId !== null) {
            $sql .= ' AND src.serverId = ?';
            $params[] = $serverId;
        }
        if ($world !== null) {
            $sql .= ' AND src.world = ?';
            $params[] = $world;
        }
        if ($playerUuid !== null) {
            $sql .= ' AND s.playerUuid = ?';
            $params[] = $playerUuid;
        }

        $sql .= ' ORDER BY s.endedAt ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[] = [
                'endedAt' => (string) $row['endedAt'],
                'durationTicks' => (int) $row['durationTicks'],
                'playerUuid' => (string) $row['playerUuid'],
            ];
        }

        return $result;
    }
}
