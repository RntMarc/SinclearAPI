<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;

final readonly class LicensePlateCountryRepository
{
    private const string COLUMNS = 'code, name, isActive, sortOrder, createdAt, updatedAt';

    public function __construct(
        private PDO $pdo,
    ) {}

    /** @return list<array<string, mixed>> */
    public function listActiveWithCounts(string $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                c.code,
                c.name,
                c.isActive,
                c.sortOrder,
                c.createdAt,
                c.updatedAt,
                COUNT(DISTINCT p.id) AS totalPlates,
                COUNT(DISTINCT my.plateId) AS myCaughtCount,
                COUNT(DISTINCT anyc.plateId) AS communityCaughtCount
             FROM LicensePlateCountry c
             LEFT JOIN LicensePlateCatalog p
               ON p.countryCode = c.code AND p.isActive = 1
             LEFT JOIN LicensePlateCatch my
               ON my.plateId = p.id AND my.userId = ?
             LEFT JOIN LicensePlateCatch anyc
               ON anyc.plateId = p.id
             WHERE c.isActive = 1
             GROUP BY c.code, c.name, c.isActive, c.sortOrder, c.createdAt, c.updatedAt
             ORDER BY c.sortOrder ASC, c.name ASC'
        );
        $stmt->execute([$userId]);

        return array_values(array_map($this->hydrateWithCounts(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<array<string, mixed>> */
    public function listAllForAdmin(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                c.code,
                c.name,
                c.isActive,
                c.sortOrder,
                c.createdAt,
                c.updatedAt,
                COUNT(DISTINCT p.id) AS totalPlates,
                COUNT(DISTINCT cat.id) AS totalCatches
             FROM LicensePlateCountry c
             LEFT JOIN LicensePlateCatalog p ON p.countryCode = c.code
             LEFT JOIN LicensePlateCatch cat ON cat.plateId = p.id
             GROUP BY c.code, c.name, c.isActive, c.sortOrder, c.createdAt, c.updatedAt
             ORDER BY c.sortOrder ASC, c.name ASC'
        );
        $stmt->execute();

        return array_values(array_map(function (array $row): array {
            $row['isActive'] = (bool) ($row['isActive'] ?? false);
            $row['sortOrder'] = (int) ($row['sortOrder'] ?? 0);
            $row['totalPlates'] = (int) ($row['totalPlates'] ?? 0);
            $row['totalCatches'] = (int) ($row['totalCatches'] ?? 0);
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM LicensePlateCountry WHERE code = ? LIMIT 1'
        );
        $stmt->execute([strtoupper($code)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /** @param array{code: string, name: string, isActive: bool, sortOrder: int} $data */
    public function create(array $data): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO LicensePlateCountry (code, name, isActive, sortOrder, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, NOW(3), NOW(3))'
        );
        $stmt->execute([
            strtoupper($data['code']),
            $data['name'],
            $data['isActive'] ? 1 : 0,
            $data['sortOrder'],
        ]);
    }

    /** @param array<string, mixed> $data */
    public function update(string $code, array $data): void
    {
        $allowed = [
            'name' => 'name',
            'isActive' => 'isActive',
            'sortOrder' => 'sortOrder',
        ];
        $sets = [];
        $values = [];
        foreach ($allowed as $field => $column) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $sets[] = $column . ' = ?';
            $values[] = $field === 'isActive' ? ($data[$field] ? 1 : 0) : $data[$field];
        }
        if ($sets === []) {
            return;
        }
        $sets[] = 'updatedAt = NOW(3)';
        $values[] = strtoupper($code);

        $stmt = $this->pdo->prepare(
            'UPDATE LicensePlateCountry SET ' . implode(', ', $sets) . ' WHERE code = ?'
        );
        $stmt->execute($values);
    }

    public function delete(string $code): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM LicensePlateCountry WHERE code = ?');
        $stmt->execute([strtoupper($code)]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['isActive'] = (bool) ($row['isActive'] ?? false);
        $row['sortOrder'] = (int) ($row['sortOrder'] ?? 0);
        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateWithCounts(array $row): array
    {
        $row = $this->hydrate($row);
        $row['totalPlates'] = (int) ($row['totalPlates'] ?? 0);
        $row['myCaughtCount'] = (int) ($row['myCaughtCount'] ?? 0);
        $row['communityCaughtCount'] = (int) ($row['communityCaughtCount'] ?? 0);
        return $row;
    }
}
