<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;

/**
 * Datenzugriff fuer den Minecraft-Advancement-Katalog und die erledigten
 * Advancements je Spieler.
 *
 * Der Katalog haengt an der Quelle (Server + Welt); Leseabfragen aggregieren
 * ueber alle Quellen einer `serverId` (falls gesetzt).
 */
final readonly class MinecraftAdvancementRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * Ersetzt den Katalog einer Quelle. Nicht mehr enthaltene Eintraege werden
     * entfernt; ueber den FK werden zugehoerige Spieler-Fortschritte
     * kaskadierend geloescht. Bestehende Eintraege werden aktualisiert, ohne
     * ihre Fortschritte zu verlieren.
     *
     * @param list<array{
     *     key: string,
     *     parent: string|null,
     *     root: string|null,
     *     frame: string,
     *     titleKey: string|null,
     *     title: string,
     *     descriptionKey: string|null,
     *     description: string|null,
     *     icon: string|null,
     *     hidden: bool
     * }> $catalog
     */
    public function replaceCatalog(int $sourceId, array $catalog, string $now): void
    {
        if ($catalog === []) {
            $delete = $this->pdo->prepare('DELETE FROM MinecraftAdvancement WHERE sourceId = ?');
            $delete->execute([$sourceId]);
            return;
        }

        $keys = array_map(static fn (array $entry): string => $entry['key'], $catalog);
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $delete = $this->pdo->prepare(
            'DELETE FROM MinecraftAdvancement WHERE sourceId = ? AND advancementKey NOT IN (' . $placeholders . ')'
        );
        $delete->execute([$sourceId, ...$keys]);

        $upsert = $this->pdo->prepare(
            'INSERT INTO MinecraftAdvancement
                (sourceId, advancementKey, parentKey, rootKey, frame, titleKey, title,
                 descriptionKey, description, icon, hidden, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                parentKey = VALUES(parentKey),
                rootKey = VALUES(rootKey),
                frame = VALUES(frame),
                titleKey = VALUES(titleKey),
                title = VALUES(title),
                descriptionKey = VALUES(descriptionKey),
                description = VALUES(description),
                icon = VALUES(icon),
                hidden = VALUES(hidden),
                updatedAt = VALUES(updatedAt)'
        );

        foreach ($catalog as $entry) {
            $upsert->execute([
                $sourceId,
                $entry['key'],
                $entry['parent'],
                $entry['root'],
                $entry['frame'],
                $entry['titleKey'],
                $entry['title'],
                $entry['descriptionKey'],
                $entry['description'],
                $entry['icon'],
                $entry['hidden'] ? 1 : 0,
                $now,
            ]);
        }
    }

    /**
     * Legt fehlende Katalogeintraege als Platzhalter an (z. B. wenn ein
     * Fortschritt vor dem Katalog-Sync gemeldet wird).
     *
     * @param list<string> $keys
     */
    public function ensureCatalogPlaceholders(int $sourceId, array $keys, string $now): void
    {
        if ($keys === []) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO MinecraftAdvancement
                (sourceId, advancementKey, frame, title, hidden, updatedAt)
             VALUES (?, ?, \'task\', ?, 0, ?)'
        );
        foreach (array_unique($keys) as $key) {
            $stmt->execute([$sourceId, $key, $key, $now]);
        }
    }

    /**
     * Synchronisiert die erledigten Advancements eines Spielers in einer Quelle.
     *
     * @param list<array{key: string, completedAt: string}> $completed
     */
    public function replacePlayerCompletions(
        int $sourceId,
        string $playerUuid,
        array $completed,
        string $receivedAt,
    ): void {
        $delete = $this->pdo->prepare(
            'DELETE FROM MinecraftPlayerAdvancement WHERE sourceId = ? AND playerUuid = ?'
        );
        $delete->execute([$sourceId, $playerUuid]);

        if ($completed === []) {
            return;
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO MinecraftPlayerAdvancement
                (sourceId, playerUuid, advancementKey, completedAt, receivedAt)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                completedAt = VALUES(completedAt),
                receivedAt = VALUES(receivedAt)'
        );
        foreach ($completed as $item) {
            $insert->execute([$sourceId, $playerUuid, $item['key'], $item['completedAt'], $receivedAt]);
        }
    }

    /**
     * Katalog fuer einen Server (oder global), dedupliziert nach Key (neuester
     * Stand gewinnt).
     *
     * @return array<string, array{
     *     key: string,
     *     parent: string|null,
     *     root: string|null,
     *     frame: string,
     *     titleKey: string|null,
     *     title: string,
     *     descriptionKey: string|null,
     *     description: string|null,
     *     icon: string|null,
     *     hidden: bool
     * }>
     */
    public function getCatalogForScope(?string $serverId, ?string $world = null): array
    {
        $sql = 'SELECT a.advancementKey, a.parentKey, a.rootKey, a.frame, a.titleKey, a.title,
                       a.descriptionKey, a.description, a.icon, a.hidden, a.updatedAt
                FROM MinecraftAdvancement a
                INNER JOIN MinecraftSource s ON s.id = a.sourceId';
        $conditions = [];
        $params = [];
        if ($serverId !== null) {
            $conditions[] = 's.serverId = ?';
            $params[] = $serverId;
        }
        if ($world !== null) {
            $conditions[] = 's.world = ?';
            $params[] = $world;
        }
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY a.advancementKey ASC, a.updatedAt DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $catalog = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string) $row['advancementKey'];
            if (isset($catalog[$key])) {
                continue;
            }

            $catalog[$key] = [
                'key' => $key,
                'parent' => $row['parentKey'] !== null ? (string) $row['parentKey'] : null,
                'root' => $row['rootKey'] !== null ? (string) $row['rootKey'] : null,
                'frame' => (string) $row['frame'],
                'titleKey' => $row['titleKey'] !== null ? (string) $row['titleKey'] : null,
                'title' => (string) $row['title'],
                'descriptionKey' => $row['descriptionKey'] !== null ? (string) $row['descriptionKey'] : null,
                'description' => $row['description'] !== null ? (string) $row['description'] : null,
                'icon' => $row['icon'] !== null ? (string) $row['icon'] : null,
                'hidden' => (int) $row['hidden'] === 1,
            ];
        }

        return $catalog;
    }

    /**
     * @return array<string, string> Map advancementKey => fruehester completedAt
     */
    public function getCompletedForPlayer(string $playerUuid, ?string $serverId, ?string $world = null): array
    {
        $sql = 'SELECT pa.advancementKey, MIN(pa.completedAt) AS completedAt
                FROM MinecraftPlayerAdvancement pa
                INNER JOIN MinecraftSource s ON s.id = pa.sourceId
                WHERE pa.playerUuid = ?';
        $params = [$playerUuid];
        if ($serverId !== null) {
            $sql .= ' AND s.serverId = ?';
            $params[] = $serverId;
        }
        if ($world !== null) {
            $sql .= ' AND s.world = ?';
            $params[] = $world;
        }
        $sql .= ' GROUP BY pa.advancementKey';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[(string) $row['advancementKey']] = (string) $row['completedAt'];
        }

        return $result;
    }

    public function getCatalogSizeForSource(int $sourceId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM MinecraftAdvancement WHERE sourceId = ?');
        $stmt->execute([$sourceId]);

        return (int) $stmt->fetchColumn();
    }

    public function getCatalogSize(?string $serverId, ?string $world = null): int
    {
        $sql = 'SELECT COUNT(DISTINCT a.advancementKey)
                FROM MinecraftAdvancement a
                INNER JOIN MinecraftSource s ON s.id = a.sourceId';
        $conditions = [];
        $params = [];
        if ($serverId !== null) {
            $conditions[] = 's.serverId = ?';
            $params[] = $serverId;
        }
        if ($world !== null) {
            $conditions[] = 's.world = ?';
            $params[] = $world;
        }
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<array{
     *     playerUuid: string,
     *     name: string|null,
     *     completedCount: int,
     *     linkedUserId: string|null,
     *     avatarUrl: string|null,
     *     lastOnlineAt: string|null
     * }>
     */
    public function getRanking(?string $serverId, ?int $limit, ?string $world = null): array
    {
        $params = [];
        $lastOnlineFilter = '';
        if ($serverId !== null) {
            $lastOnlineFilter .= ' AND ms_src.serverId = ?';
            $params[] = $serverId;
        }
        if ($world !== null) {
            $lastOnlineFilter .= ' AND ms_src.world = ?';
            $params[] = $world;
        }

        $sql = 'SELECT pa.playerUuid, p.name, COUNT(DISTINCT pa.advancementKey) AS completedCount,
                       ga.userId AS linkedUserId, ga.avatarUrl,
                       (SELECT MAX(ms.endedAt)
                        FROM MinecraftSession ms
                        INNER JOIN MinecraftSource ms_src ON ms_src.id = ms.sourceId
                        WHERE ms.playerUuid = pa.playerUuid' . $lastOnlineFilter . ') AS lastOnlineAt
                FROM MinecraftPlayerAdvancement pa
                INNER JOIN MinecraftSource s ON s.id = pa.sourceId
                INNER JOIN MinecraftPlayer p ON p.uuid = pa.playerUuid
                LEFT JOIN GameAccount ga ON ga.game = \'minecraft\' AND ga.accountId = pa.playerUuid';
        $conditions = [];
        if ($serverId !== null) {
            $conditions[] = 's.serverId = ?';
            $params[] = $serverId;
        }
        if ($world !== null) {
            $conditions[] = 's.world = ?';
            $params[] = $world;
        }
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' GROUP BY pa.playerUuid, p.name, ga.userId, ga.avatarUrl
                  ORDER BY completedCount DESC, p.name ASC, pa.playerUuid ASC';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . max(1, $limit);
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[] = [
                'playerUuid' => (string) $row['playerUuid'],
                'name' => $row['name'] !== null ? (string) $row['name'] : null,
                'completedCount' => (int) $row['completedCount'],
                'linkedUserId' => $row['linkedUserId'] !== null ? (string) $row['linkedUserId'] : null,
                'avatarUrl' => $row['avatarUrl'] !== null ? (string) $row['avatarUrl'] : null,
                'lastOnlineAt' => $row['lastOnlineAt'] !== null ? (string) $row['lastOnlineAt'] : null,
            ];
        }

        return $result;
    }
}
