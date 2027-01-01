<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;

/**
 * Persists the Doomlings card catalog and pack metadata (including remote cache generation).
 */
final readonly class DoomlingsCardRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /** @return array<string, mixed> */
    public function getPackMeta(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, schemaVersion, packId, edition, label, cardCount, packHash,
                    cacheGeneration, cacheInvalidatedAt, assetsJson, updatedByUserId, updatedAt
             FROM DoomlingsPackMeta
             WHERE id = 1
             LIMIT 1'
        );
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($row)) {
            return [
                'schemaVersion' => 1,
                'packId' => 'doomlings-base-1st-ed',
                'edition' => 'first_edition',
                'label' => 'Doomlings Base Game (1st Edition)',
                'cardCount' => 0,
                'packHash' => '',
                'cacheGeneration' => 1,
                'cacheInvalidatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'assets' => [],
                'updatedByUserId' => null,
                'updatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
        }

        return $this->hydrateMeta($row);
    }

    /** @return list<array<string, mixed>> */
    public function listAll(): array
    {
        $stmt = $this->pdo->query(
            'SELECT cardKey, edition, cardType, subtypesJson, colorsJson, points, pointsVariable,
                    copies, collectionNumber, nameEn, nameDe, textEn, textDe, flavorEn, flavorDe,
                    finalCatastropheEn, finalCatastropheDe, imageFile, imageHash, sortOrder, updatedAt
             FROM DoomlingsCard
             ORDER BY sortOrder ASC, cardKey ASC'
        );
        if ($stmt === false) {
            return [];
        }

        return array_values(array_map($this->hydrateCard(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<string, array<string, mixed>> */
    public function mapByKey(): array
    {
        $map = [];
        foreach ($this->listAll() as $card) {
            $map[(string) $card['cardKey']] = $card;
        }
        return $map;
    }

    /** @return array<string, mixed>|null */
    public function findByKey(string $cardKey): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT cardKey, edition, cardType, subtypesJson, colorsJson, points, pointsVariable,
                    copies, collectionNumber, nameEn, nameDe, textEn, textDe, flavorEn, flavorDe,
                    finalCatastropheEn, finalCatastropheDe, imageFile, imageHash, sortOrder, updatedAt
             FROM DoomlingsCard
             WHERE cardKey = ?
             LIMIT 1'
        );
        $stmt->execute([$cardKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateCard($row) : null;
    }

    /**
     * Atomically replaces the card catalog and updates pack metadata.
     * Increments cacheGeneration whenever packHash changes or $forceIncrementCache is true.
     *
     * @param array<string, mixed> $meta
     * @param list<array<string, mixed>> $cards
     * @return array<string, mixed> Updated pack metadata
     */
    public function replaceCatalog(
        array $meta,
        array $cards,
        ?string $actorUserId = null,
        bool $forceIncrementCache = false,
    ): array {
        $existingMeta = $this->getPackMeta();
        $oldHash = (string) ($existingMeta['packHash'] ?? '');
        $newHash = (string) ($meta['packHash'] ?? '');
        $shouldBump = $forceIncrementCache || ($newHash !== '' && $newHash !== $oldHash) || $oldHash === '';
        $nextGeneration = (int) ($existingMeta['cacheGeneration'] ?? 1) + ($shouldBump ? 1 : 0);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $incomingKeys = [];
            $upsert = $this->pdo->prepare(
                'INSERT INTO DoomlingsCard (
                    cardKey, edition, cardType, subtypesJson, colorsJson, points, pointsVariable,
                    copies, collectionNumber, nameEn, nameDe, textEn, textDe, flavorEn, flavorDe,
                    finalCatastropheEn, finalCatastropheDe, imageFile, imageHash, sortOrder, updatedAt
                ) VALUES (
                    :cardKey, :edition, :cardType, :subtypesJson, :colorsJson, :points, :pointsVariable,
                    :copies, :collectionNumber, :nameEn, :nameDe, :textEn, :textDe, :flavorEn, :flavorDe,
                    :finalCatastropheEn, :finalCatastropheDe, :imageFile, :imageHash, :sortOrder, NOW(3)
                )
                ON DUPLICATE KEY UPDATE
                    edition = VALUES(edition),
                    cardType = VALUES(cardType),
                    subtypesJson = VALUES(subtypesJson),
                    colorsJson = VALUES(colorsJson),
                    points = VALUES(points),
                    pointsVariable = VALUES(pointsVariable),
                    copies = VALUES(copies),
                    collectionNumber = VALUES(collectionNumber),
                    nameEn = VALUES(nameEn),
                    nameDe = VALUES(nameDe),
                    textEn = VALUES(textEn),
                    textDe = VALUES(textDe),
                    flavorEn = VALUES(flavorEn),
                    flavorDe = VALUES(flavorDe),
                    finalCatastropheEn = VALUES(finalCatastropheEn),
                    finalCatastropheDe = VALUES(finalCatastropheDe),
                    imageFile = VALUES(imageFile),
                    imageHash = VALUES(imageHash),
                    sortOrder = VALUES(sortOrder),
                    updatedAt = NOW(3)'
            );

            foreach ($cards as $index => $card) {
                $key = (string) $card['cardKey'];
                $incomingKeys[] = $key;
                $pointsRaw = $card['points'] ?? null;
                $isVariable = $pointsRaw === 'variable';
                $pointsInt = is_int($pointsRaw) ? $pointsRaw : (is_numeric($pointsRaw) ? (int) $pointsRaw : null);
                $en = is_array($card['en'] ?? null) ? $card['en'] : [];
                $de = is_array($card['de'] ?? null) ? $card['de'] : [];
                $fc = is_array($card['finalCatastrophe'] ?? null) ? $card['finalCatastrophe'] : null;

                $upsert->execute([
                    ':cardKey' => $key,
                    ':edition' => (string) ($card['edition'] ?? $meta['edition'] ?? 'first_edition'),
                    ':cardType' => (string) $card['cardType'],
                    ':subtypesJson' => json_encode(array_values((array) ($card['subtypes'] ?? [])), JSON_UNESCAPED_UNICODE),
                    ':colorsJson' => json_encode(array_values((array) ($card['colors'] ?? [])), JSON_UNESCAPED_UNICODE),
                    ':points' => $isVariable ? null : $pointsInt,
                    ':pointsVariable' => $isVariable ? 1 : 0,
                    ':copies' => max(1, (int) ($card['copies'] ?? 1)),
                    ':collectionNumber' => isset($card['collectionNumber']) && is_numeric($card['collectionNumber'])
                        ? (int) $card['collectionNumber']
                        : null,
                    ':nameEn' => (string) ($en['name'] ?? $key),
                    ':nameDe' => (string) ($de['name'] ?? $en['name'] ?? $key),
                    ':textEn' => (string) ($en['text'] ?? ''),
                    ':textDe' => (string) ($de['text'] ?? $en['text'] ?? ''),
                    ':flavorEn' => (string) ($en['flavor'] ?? ''),
                    ':flavorDe' => (string) ($de['flavor'] ?? ''),
                    ':finalCatastropheEn' => $fc !== null ? (string) ($fc['en'] ?? '') : null,
                    ':finalCatastropheDe' => $fc !== null ? (string) ($fc['de'] ?? $fc['en'] ?? '') : null,
                    ':imageFile' => (string) ($card['image'] ?? ''),
                    ':imageHash' => (string) ($card['imageHash'] ?? ''),
                    ':sortOrder' => $index + 1,
                ]);
            }

            if ($incomingKeys !== []) {
                $placeholders = implode(',', array_fill(0, count($incomingKeys), '?'));
                $del = $this->pdo->prepare("DELETE FROM DoomlingsCard WHERE cardKey NOT IN ($placeholders)");
                $del->execute($incomingKeys);
            } else {
                $this->pdo->exec('DELETE FROM DoomlingsCard');
            }

            $metaStmt = $this->pdo->prepare(
                'INSERT INTO DoomlingsPackMeta (
                    id, schemaVersion, packId, edition, label, cardCount, packHash,
                    cacheGeneration, cacheInvalidatedAt, assetsJson, updatedByUserId, updatedAt
                ) VALUES (
                    1, :schemaVersion, :packId, :edition, :label, :cardCount, :packHash,
                    :cacheGeneration, IF(:bumped = 1, NOW(3), COALESCE(:prevInvalidatedAt, NOW(3))),
                    :assetsJson, :updatedByUserId, NOW(3)
                )
                ON DUPLICATE KEY UPDATE
                    schemaVersion = VALUES(schemaVersion),
                    packId = VALUES(packId),
                    edition = VALUES(edition),
                    label = VALUES(label),
                    cardCount = VALUES(cardCount),
                    packHash = VALUES(packHash),
                    cacheGeneration = VALUES(cacheGeneration),
                    cacheInvalidatedAt = IF(:bumped2 = 1, NOW(3), cacheInvalidatedAt),
                    assetsJson = VALUES(assetsJson),
                    updatedByUserId = VALUES(updatedByUserId),
                    updatedAt = NOW(3)'
            );
            $metaStmt->execute([
                ':schemaVersion' => (int) ($meta['schemaVersion'] ?? 1),
                ':packId' => (string) ($meta['packId'] ?? 'doomlings-base-1st-ed'),
                ':edition' => (string) ($meta['edition'] ?? 'first_edition'),
                ':label' => (string) ($meta['label'] ?? 'Doomlings Base Game (1st Edition)'),
                ':cardCount' => count($cards),
                ':packHash' => $newHash,
                ':cacheGeneration' => $nextGeneration,
                ':bumped' => $shouldBump ? 1 : 0,
                ':bumped2' => $shouldBump ? 1 : 0,
                ':prevInvalidatedAt' => null,
                ':assetsJson' => json_encode($meta['assets'] ?? [], JSON_UNESCAPED_UNICODE),
                ':updatedByUserId' => $actorUserId,
            ]);

            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->getPackMeta();
    }

    /**
     * Increments cacheGeneration so all clients invalidate and re-fetch cached Doomlings cards.
     *
     * @return array<string, mixed>
     */
    public function incrementCacheGeneration(?string $actorUserId = null): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO DoomlingsPackMeta (id, cacheGeneration, cacheInvalidatedAt, updatedByUserId, updatedAt)
             VALUES (1, 2, NOW(3), :actor, NOW(3))
             ON DUPLICATE KEY UPDATE
                cacheGeneration = cacheGeneration + 1,
                cacheInvalidatedAt = NOW(3),
                updatedByUserId = :actor2,
                updatedAt = NOW(3)'
        );
        $stmt->execute([
            ':actor' => $actorUserId,
            ':actor2' => $actorUserId,
        ]);

        return $this->getPackMeta();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateMeta(array $row): array
    {
        $assets = [];
        if (is_string($row['assetsJson'] ?? null) && $row['assetsJson'] !== '') {
            $decoded = json_decode($row['assetsJson'], true);
            if (is_array($decoded)) {
                $assets = $decoded;
            }
        }

        return [
            'schemaVersion' => (int) ($row['schemaVersion'] ?? 1),
            'packId' => (string) ($row['packId'] ?? 'doomlings-base-1st-ed'),
            'edition' => (string) ($row['edition'] ?? 'first_edition'),
            'label' => (string) ($row['label'] ?? 'Doomlings Base Game (1st Edition)'),
            'cardCount' => (int) ($row['cardCount'] ?? 0),
            'packHash' => (string) ($row['packHash'] ?? ''),
            'cacheGeneration' => (int) ($row['cacheGeneration'] ?? 1),
            'cacheInvalidatedAt' => $this->toIso((string) ($row['cacheInvalidatedAt'] ?? '')),
            'assets' => $assets,
            'updatedByUserId' => $row['updatedByUserId'] !== null ? (string) $row['updatedByUserId'] : null,
            'updatedAt' => $this->toIso((string) ($row['updatedAt'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateCard(array $row): array
    {
        $subtypes = json_decode((string) ($row['subtypesJson'] ?? '[]'), true);
        $colors = json_decode((string) ($row['colorsJson'] ?? '[]'), true);
        $isVar = (int) ($row['pointsVariable'] ?? 0) === 1;
        $points = $isVar ? 'variable' : ($row['points'] !== null ? (int) $row['points'] : null);
        $fcEn = $row['finalCatastropheEn'] ?? null;
        $fcDe = $row['finalCatastropheDe'] ?? null;

        return [
            'cardKey' => (string) $row['cardKey'],
            'edition' => (string) $row['edition'],
            'cardType' => (string) $row['cardType'],
            'subtypes' => is_array($subtypes) ? array_values($subtypes) : [],
            'colors' => is_array($colors) ? array_values($colors) : [],
            'points' => $points,
            'copies' => (int) ($row['copies'] ?? 1),
            'collectionNumber' => $row['collectionNumber'] !== null ? (int) $row['collectionNumber'] : null,
            'image' => (string) ($row['imageFile'] ?? ''),
            'imageHash' => (string) ($row['imageHash'] ?? ''),
            'en' => [
                'name' => (string) ($row['nameEn'] ?? ''),
                'text' => (string) ($row['textEn'] ?? ''),
                'flavor' => (string) ($row['flavorEn'] ?? ''),
            ],
            'de' => [
                'name' => (string) ($row['nameDe'] ?? ''),
                'text' => (string) ($row['textDe'] ?? ''),
                'flavor' => (string) ($row['flavorDe'] ?? ''),
            ],
            'finalCatastrophe' => $fcEn !== null ? [
                'en' => (string) $fcEn,
                'de' => (string) ($fcDe ?? $fcEn),
            ] : null,
        ];
    }

    private function toIso(string $mysqlDateTime): string
    {
        if ($mysqlDateTime === '') {
            return gmdate('Y-m-d\TH:i:s\Z');
        }
        $ts = strtotime($mysqlDateTime . ' UTC');
        return $ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $ts) : $mysqlDateTime;
    }
}
