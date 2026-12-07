<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

/**
 * Persistenz der Admin-Ankuendigungen.
 */
final readonly class AnnouncementRepository
{
    private const string COLUMNS = 'id, title, text, severity, linkUrl, linkLabel, isActive, validFrom, validUntil, createdBy, createdAt, updatedAt, notifiedAt';

    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * Aktuell sichtbare Ankuendigungen: aktiv, innerhalb des Zeitfensters.
     * Kritische Meldungen zuerst, danach die neuesten.
     *
     * @return list<array<string, mixed>>
     */
    public function listVisible(string $nowDb, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Announcement
             WHERE isActive = 1
               AND (validFrom IS NULL OR validFrom <= ?)
               AND (validUntil IS NULL OR validUntil > ?)
             ORDER BY FIELD(severity, \'critical\', \'warning\', \'info\'), createdAt DESC
             LIMIT ' . max(1, $limit)
        );
        $stmt->execute([$nowDb, $nowDb]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<array<string, mixed>> */
    public function listAll(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Announcement ORDER BY createdAt DESC'
        );
        $stmt->execute();

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Faellige Ankuendigungen, die noch nicht per Notification zugestellt
     * wurden: aktiv, innerhalb des Gueltigkeitsfensters und notifiedAt NULL.
     *
     * @return list<array<string, mixed>>
     */
    public function findPendingNotification(string $nowDb, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Announcement
             WHERE isActive = 1
               AND notifiedAt IS NULL
               AND (validFrom IS NULL OR validFrom <= ?)
               AND (validUntil IS NULL OR validUntil > ?)
             ORDER BY createdAt ASC
             LIMIT ' . max(1, $limit)
        );
        $stmt->execute([$nowDb, $nowDb]);

        return array_values(array_map($this->hydrate(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function markNotified(string $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE Announcement SET notifiedAt = NOW(3) WHERE id = ? AND notifiedAt IS NULL'
        );
        $stmt->execute([$id]);
    }

    /** @return array<string, mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM Announcement WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): string
    {
        $id = Uuid::uuid7()->toString();

        $stmt = $this->pdo->prepare(
            'INSERT INTO Announcement
                (id, title, text, severity, linkUrl, linkLabel, isActive, validFrom, validUntil, createdBy, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))'
        );
        $stmt->execute([
            $id,
            $data['title'],
            $data['text'],
            $data['severity'],
            $data['linkUrl'] ?? null,
            $data['linkLabel'] ?? null,
            !empty($data['isActive']) ? 1 : 0,
            $data['validFrom'] ?? null,
            $data['validUntil'] ?? null,
            $data['createdBy'] ?? null,
        ]);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(string $id, array $data): void
    {
        $allowed = [
            'title' => 'title',
            'text' => 'text',
            'severity' => 'severity',
            'linkUrl' => 'linkUrl',
            'linkLabel' => 'linkLabel',
            'isActive' => 'isActive',
            'validFrom' => 'validFrom',
            'validUntil' => 'validUntil',
        ];

        $sets = [];
        $values = [];
        foreach ($allowed as $field => $column) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $sets[] = $column . ' = ?';
            $value = $data[$field];
            if ($field === 'isActive') {
                $value = $value ? 1 : 0;
            }
            $values[] = $value;
        }

        if ($sets === []) {
            return;
        }

        $sets[] = 'updatedAt = NOW(3)';
        $values[] = $id;

        $stmt = $this->pdo->prepare(
            'UPDATE Announcement SET ' . implode(', ', $sets) . ' WHERE id = ?'
        );
        $stmt->execute($values);
    }

    public function delete(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM Announcement WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['isActive'] = (bool) ($row['isActive'] ?? false);

        return $row;
    }
}
