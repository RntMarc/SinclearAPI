<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class LicensePlateCatalogRepository
{
    private const string COLUMNS = 'id, countryCode, code, regionName, originName, subdivision, category, registeredVehicles, registeredVehiclesYear, isActive, createdAt, updatedAt';

    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function listActiveForUser(
        string $countryCode,
        string $userId,
        ?string $subdivision = null,
        ?string $category = null,
        ?string $search = null,
        ?string $rarity = null,
    ): array {
        $where = ['p.countryCode = ?', 'p.isActive = 1'];
        $params = [$userId, strtoupper($countryCode)];

        if ($subdivision !== null && $subdivision !== '') {
            $where[] = 'p.subdivision = ?';
            $params[] = $subdivision;
        }
        if ($category !== null && $category !== '') {
            $where[] = 'p.category = ?';
            $params[] = $category;
        }
        if ($rarity !== null && $rarity !== '') {
            $where[] = match ($rarity) {
                'very_rare' => 'p.registeredVehicles IS NOT NULL AND p.registeredVehicles < 60000',
                'rare' => 'p.registeredVehicles >= 60000 AND p.registeredVehicles < 120000',
                'uncommon' => 'p.registeredVehicles >= 120000 AND p.registeredVehicles < 200000',
                'common' => 'p.registeredVehicles >= 200000 AND p.registeredVehicles < 350000',
                'very_common' => 'p.registeredVehicles >= 350000',
                'unknown' => 'p.registeredVehicles IS NULL',
                default => '1 = 1',
            };
        }
        if ($search !== null && $search !== '') {
            $like = '%' . $search . '%';
            $likeUpper = '%' . mb_strtoupper($search) . '%';
            $where[] = '(UPPER(p.code) LIKE ? OR p.regionName LIKE ? OR p.originName LIKE ? OR p.subdivision LIKE ?)';
            $params[] = $likeUpper;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql = 'SELECT
                    p.id,
                    p.countryCode,
                    p.code,
                    p.regionName,
                    p.originName,
                    p.subdivision,
                    p.category,
                    p.registeredVehicles,
                    p.registeredVehiclesYear,
                    my.id AS myCatchId,
                    my.caughtAt AS myCaughtAt,
                    my.timezone AS myTimezone,
                    (SELECT COUNT(*) FROM LicensePlateCatch c WHERE c.plateId = p.id) AS communityFinderCount
                FROM LicensePlateCatalog p
                LEFT JOIN LicensePlateCatch my
                  ON my.plateId = p.id AND my.userId = ?
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY p.code ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return array_values(array_map(static function (array $row): array {
            $row['communityFinderCount'] = (int) ($row['communityFinderCount'] ?? 0);
            $row['registeredVehicles'] = $row['registeredVehicles'] !== null ? (int) $row['registeredVehicles'] : null;
            $row['registeredVehiclesYear'] = $row['registeredVehiclesYear'] !== null ? (int) $row['registeredVehiclesYear'] : null;
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<string> */
    public function listSubdivisions(string $countryCode): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT subdivision
             FROM LicensePlateCatalog
             WHERE countryCode = ? AND isActive = 1
             ORDER BY subdivision ASC'
        );
        $stmt->execute([strtoupper($countryCode)]);
        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return array<string, mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::COLUMNS . ' FROM LicensePlateCatalog WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    /** @return array<string, mixed>|null */
    public function findActiveById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.countryCode, p.code, p.regionName, p.originName, p.subdivision, p.category,
                    p.registeredVehicles, p.registeredVehiclesYear, p.isActive, p.createdAt, p.updatedAt
             FROM LicensePlateCatalog p
             INNER JOIN LicensePlateCountry c ON c.code = p.countryCode AND c.isActive = 1
             WHERE p.id = ? AND p.isActive = 1
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrate($row) : null;
    }

    public function codeExists(string $countryCode, string $code, ?string $exceptId = null): bool
    {
        if ($exceptId === null) {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM LicensePlateCatalog WHERE countryCode = ? AND code = ? LIMIT 1'
            );
            $stmt->execute([strtoupper($countryCode), mb_strtoupper($code)]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM LicensePlateCatalog WHERE countryCode = ? AND code = ? AND id <> ? LIMIT 1'
            );
            $stmt->execute([strtoupper($countryCode), mb_strtoupper($code), $exceptId]);
        }

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listForAdmin(
        ?string $countryCode,
        ?string $subdivision,
        ?string $category,
        ?string $search,
        int $limit,
        int $offset,
    ): array {
        $where = [];
        $params = [];

        if ($countryCode !== null && $countryCode !== '') {
            $where[] = 'p.countryCode = ?';
            $params[] = strtoupper($countryCode);
        }
        if ($subdivision !== null && $subdivision !== '') {
            $where[] = 'p.subdivision = ?';
            $params[] = $subdivision;
        }
        if ($category !== null && $category !== '') {
            $where[] = 'p.category = ?';
            $params[] = $category;
        }
        if ($search !== null && $search !== '') {
            $like = '%' . $search . '%';
            $likeUpper = '%' . mb_strtoupper($search) . '%';
            $where[] = '(UPPER(p.code) LIKE ? OR p.regionName LIKE ? OR p.originName LIKE ? OR p.subdivision LIKE ?)';
            $params[] = $likeUpper;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM LicensePlateCatalog p ' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT
                p.id, p.countryCode, p.code, p.regionName, p.originName, p.subdivision, p.category,
                p.registeredVehicles, p.registeredVehiclesYear,
                p.isActive, p.createdAt, p.updatedAt,
                (SELECT COUNT(*) FROM LicensePlateCatch c WHERE c.plateId = p.id) AS catchCount
             FROM LicensePlateCatalog p ' . $whereSql . '
             ORDER BY p.countryCode ASC, p.code ASC
             LIMIT ? OFFSET ?'
        );
        $stmt->execute([...$params, $limit, $offset]);

        return [
            'data' => array_values(array_map(function (array $row): array {
                $row = $this->hydrate($row);
                $row['catchCount'] = (int) ($row['catchCount'] ?? 0);
                return $row;
            }, $stmt->fetchAll(PDO::FETCH_ASSOC))),
            'total' => $total,
        ];
    }

    /** @param array{countryCode: string, code: string, regionName: string, originName?: string|null, subdivision: string, category: string, isActive: bool} $data */
    public function create(array $data): string
    {
        $id = Uuid::uuid7()->toString();
        $stmt = $this->pdo->prepare(
            'INSERT INTO LicensePlateCatalog
                (id, countryCode, code, regionName, originName, subdivision, category, isActive, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))'
        );
        $stmt->execute([
            $id,
            strtoupper($data['countryCode']),
            mb_strtoupper($data['code']),
            $data['regionName'],
            $data['originName'] ?? null,
            $data['subdivision'],
            $data['category'],
            $data['isActive'] ? 1 : 0,
        ]);

        return $id;
    }

    /** @param array<string, mixed> $data */
    public function update(string $id, array $data): void
    {
        $allowed = [
            'countryCode' => 'countryCode',
            'code' => 'code',
            'regionName' => 'regionName',
            'originName' => 'originName',
            'subdivision' => 'subdivision',
            'category' => 'category',
            'registeredVehicles' => 'registeredVehicles',
            'registeredVehiclesYear' => 'registeredVehiclesYear',
            'isActive' => 'isActive',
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
            } elseif ($field === 'countryCode') {
                $value = strtoupper((string) $value);
            } elseif ($field === 'code') {
                $value = mb_strtoupper((string) $value);
            }
            $values[] = $value;
        }
        if ($sets === []) {
            return;
        }
        $sets[] = 'updatedAt = NOW(3)';
        $values[] = $id;

        $stmt = $this->pdo->prepare(
            'UPDATE LicensePlateCatalog SET ' . implode(', ', $sets) . ' WHERE id = ?'
        );
        $stmt->execute($values);
    }

    public function delete(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM LicensePlateCatalog WHERE id = ?');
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
        if (array_key_exists('registeredVehicles', $row)) {
            $row['registeredVehicles'] = $row['registeredVehicles'] !== null ? (int) $row['registeredVehicles'] : null;
        }
        if (array_key_exists('registeredVehiclesYear', $row)) {
            $row['registeredVehiclesYear'] = $row['registeredVehiclesYear'] !== null ? (int) $row['registeredVehiclesYear'] : null;
        }
        return $row;
    }
}
