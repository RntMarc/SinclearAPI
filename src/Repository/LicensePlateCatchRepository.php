<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class LicensePlateCatchRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * Legt einen neuen Fund inkl. ausgelagertem Base64-Foto atomar an.
     *
     * @param array{
     *     userId: string,
     *     plateId: string,
     *     caughtAt: string,
     *     timezone: string,
     *     latitude: float|null,
     *     longitude: float|null,
     *     gpsPrecision: string,
     *     photo: array{image: string, mimeType: string, width: int, height: int, sizeBytes: int, contentHash: string}
     * } $data
     */
    public function createWithPhoto(array $data): string
    {
        $id = Uuid::uuid7()->toString();
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO LicensePlateCatch
                    (id, userId, plateId, caughtAt, timezone, latitude, longitude, gpsPrecision, createdAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3))'
            );
            $stmt->execute([
                $id,
                $data['userId'],
                $data['plateId'],
                $data['caughtAt'],
                $data['timezone'],
                $data['latitude'],
                $data['longitude'],
                $data['gpsPrecision'],
            ]);

            $photoStmt = $this->pdo->prepare(
                'INSERT INTO LicensePlateCatchPhoto
                    (catchId, content, mimeType, width, height, sizeBytes, contentHash, createdAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW(3))'
            );
            $photoStmt->execute([
                $id,
                $data['photo']['image'],
                $data['photo']['mimeType'],
                $data['photo']['width'],
                $data['photo']['height'],
                $data['photo']['sizeBytes'],
                $data['photo']['contentHash'],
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

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function findById(string $catchId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                c.id, c.userId, c.plateId, c.caughtAt, c.timezone,
                c.latitude, c.longitude, c.gpsPrecision, c.createdAt,
                p.countryCode, p.code, p.regionName, p.originName, p.subdivision, p.category,
                p.registeredVehicles, p.registeredVehiclesYear,
                u.displayName, u.image AS userImage,
                s.gpsVisibility
             FROM LicensePlateCatch c
             INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
             INNER JOIN User u ON u.id = c.userId
             LEFT JOIN LicensePlateUserSetting s ON s.userId = c.userId
             WHERE c.id = ?
             LIMIT 1'
        );
        $stmt->execute([$catchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrateCatch($row) : null;
    }

    /** @return array<string, mixed>|null */
    public function findByUserAndPlate(string $userId, string $plateId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, userId, plateId, caughtAt, timezone, latitude, longitude, gpsPrecision, createdAt
             FROM LicensePlateCatch
             WHERE userId = ? AND plateId = ?
             LIMIT 1'
        );
        $stmt->execute([$userId, $plateId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrateCatch($row) : null;
    }

    /** @return array<string, mixed>|null */
    public function findPhotoByCatchId(string $catchId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT catchId, content, mimeType, width, height, sizeBytes, contentHash, createdAt
             FROM LicensePlateCatchPhoto
             WHERE catchId = ?
             LIMIT 1'
        );
        $stmt->execute([$catchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        $row['width'] = (int) $row['width'];
        $row['height'] = (int) $row['height'];
        $row['sizeBytes'] = (int) $row['sizeBytes'];
        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function listByUser(string $userId, ?string $countryCode = null): array
    {
        $where = ['c.userId = ?', 'p.isActive = 1', 'co.isActive = 1'];
        $params = [$userId];

        if ($countryCode !== null && $countryCode !== '') {
            $where[] = 'p.countryCode = ?';
            $params[] = strtoupper($countryCode);
        }

        $stmt = $this->pdo->prepare(
            'SELECT
                c.id, c.userId, c.plateId, c.caughtAt, c.timezone,
                c.latitude, c.longitude, c.gpsPrecision, c.createdAt,
                p.countryCode, p.code, p.regionName, p.originName, p.subdivision, p.category,
                p.registeredVehicles, p.registeredVehiclesYear
             FROM LicensePlateCatch c
             INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
             INNER JOIN LicensePlateCountry co ON co.code = p.countryCode
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY c.caughtAt DESC, c.id DESC'
        );
        $stmt->execute($params);

        return array_values(array_map($this->hydrateCatch(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<array<string, mixed>> */
    public function listFindersForPlate(string $plateId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                c.id, c.userId, c.plateId, c.caughtAt, c.timezone,
                c.latitude, c.longitude, c.gpsPrecision, c.createdAt,
                u.displayName, u.image AS userImage,
                s.gpsVisibility
             FROM LicensePlateCatch c
             INNER JOIN User u ON u.id = c.userId
             LEFT JOIN LicensePlateUserSetting s ON s.userId = c.userId
             WHERE c.plateId = ?
             ORDER BY c.caughtAt ASC, c.createdAt ASC, c.id ASC'
        );
        $stmt->execute([$plateId]);

        return array_values(array_map($this->hydrateCatch(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Liefert alle Funde mit Koordinaten fuer die Karten-Ansicht.
     * Die Sichtbarkeitsfilterung erfolgt im Service ueber die Policy.
     *
     * @return list<array<string, mixed>>
     */
    public function listWithCoordinates(string $countryCode, ?string $onlyUserId = null): array
    {
        $where = [
            'p.countryCode = ?',
            'p.isActive = 1',
            'c.latitude IS NOT NULL',
            'c.longitude IS NOT NULL',
            "c.gpsPrecision <> 'none'",
        ];
        $params = [strtoupper($countryCode)];

        if ($onlyUserId !== null) {
            $where[] = 'c.userId = ?';
            $params[] = $onlyUserId;
        }

        $stmt = $this->pdo->prepare(
            'SELECT
                c.id, c.userId, c.plateId, c.caughtAt, c.timezone,
                c.latitude, c.longitude, c.gpsPrecision, c.createdAt,
                p.countryCode, p.code, p.regionName, p.originName, p.subdivision, p.category,
                p.registeredVehicles, p.registeredVehiclesYear,
                u.displayName, u.image AS userImage,
                s.gpsVisibility
             FROM LicensePlateCatch c
             INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
             INNER JOIN User u ON u.id = c.userId
             LEFT JOIN LicensePlateUserSetting s ON s.userId = c.userId
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY c.caughtAt DESC'
        );
        $stmt->execute($params);

        return array_values(array_map($this->hydrateCatch(...), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function countForUser(string $userId, ?string $countryCode = null): int
    {
        $where = ['c.userId = ?', 'p.isActive = 1'];
        $params = [$userId];

        if ($countryCode !== null && $countryCode !== '') {
            $where[] = 'p.countryCode = ?';
            $params[] = strtoupper($countryCode);
        }

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*)
             FROM LicensePlateCatch c
             INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
             INNER JOIN LicensePlateCountry co ON co.code = p.countryCode AND co.isActive = 1
             WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function listLeaderboard(?string $countryCode, int $limit, int $offset): array
    {
        $where = ['p.isActive = 1', 'co.isActive = 1'];
        $params = [];

        if ($countryCode !== null && $countryCode !== '') {
            $where[] = 'p.countryCode = ?';
            $params[] = strtoupper($countryCode);
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT c.userId)
             FROM LicensePlateCatch c
             INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
             INNER JOIN LicensePlateCountry co ON co.code = p.countryCode
             INNER JOIN User u ON u.id = c.userId
             WHERE ' . $whereSql
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT
                c.userId,
                u.displayName,
                u.image AS userImage,
                COUNT(*) AS score,
                MAX(c.createdAt) AS reachedAt
             FROM LicensePlateCatch c
             INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
             INNER JOIN LicensePlateCountry co ON co.code = p.countryCode
             INNER JOIN User u ON u.id = c.userId
             WHERE ' . $whereSql . '
             GROUP BY c.userId, u.displayName, u.image
             ORDER BY score DESC, reachedAt ASC, c.userId ASC
             LIMIT ? OFFSET ?'
        );
        $stmt->execute([...$params, $limit, $offset]);

        return [
            'data' => array_values(array_map(static function (array $row): array {
                $row['score'] = (int) $row['score'];
                return $row;
            }, $stmt->fetchAll(PDO::FETCH_ASSOC))),
            'total' => $total,
        ];
    }

    /** @return array{score: int, reachedAt: string, rank: int}|null */
    public function findUserRanking(?string $countryCode, string $userId): ?array
    {
        $where = ['p.isActive = 1', 'co.isActive = 1'];
        $params = [];

        if ($countryCode !== null && $countryCode !== '') {
            $where[] = 'p.countryCode = ?';
            $params[] = strtoupper($countryCode);
        }

        $whereSql = implode(' AND ', $where);

        $meStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS score, MAX(c.createdAt) AS reachedAt
             FROM LicensePlateCatch c
             INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
             INNER JOIN LicensePlateCountry co ON co.code = p.countryCode
             WHERE ' . $whereSql . ' AND c.userId = ?'
        );
        $meStmt->execute([...$params, $userId]);
        $me = $meStmt->fetch(PDO::FETCH_ASSOC);

        if ($me === false || (int) $me['score'] <= 0 || $me['reachedAt'] === null) {
            return null;
        }

        $score = (int) $me['score'];
        $reachedAt = (string) $me['reachedAt'];

        $aheadStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM (
                SELECT c.userId, COUNT(*) AS score, MAX(c.createdAt) AS reachedAt
                FROM LicensePlateCatch c
                INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
                INNER JOIN LicensePlateCountry co ON co.code = p.countryCode
                INNER JOIN User u ON u.id = c.userId
                WHERE ' . $whereSql . '
                GROUP BY c.userId
                HAVING score > ? OR (score = ? AND (reachedAt < ? OR (reachedAt = ? AND c.userId < ?)))
            ) ahead'
        );
        $aheadStmt->execute([...$params, $score, $score, $reachedAt, $reachedAt, $userId]);

        return [
            'score' => $score,
            'reachedAt' => $reachedAt,
            'rank' => (int) $aheadStmt->fetchColumn() + 1,
        ];
    }

    public function delete(string $catchId): bool
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $this->pdo->prepare('DELETE FROM LicensePlateCatchPhoto WHERE catchId = ?')->execute([$catchId]);
            $stmt = $this->pdo->prepare('DELETE FROM LicensePlateCatch WHERE id = ?');
            $stmt->execute([$catchId]);
            $deleted = $stmt->rowCount() > 0;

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

    /**
     * Loescht alle GPS-Koordinaten eines Nutzers (applyToExisting = 'none').
     */
    public function stripCoordinatesForUser(string $userId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE LicensePlateCatch
             SET latitude = NULL, longitude = NULL, gpsPrecision = 'none'
             WHERE userId = ? AND (latitude IS NOT NULL OR longitude IS NOT NULL OR gpsPrecision <> 'none')"
        );
        $stmt->execute([$userId]);
        return $stmt->rowCount();
    }

    /**
     * Vergröbert bestehende exakte Koordinaten eines Nutzers auf ~1 km (2 Dezimalstellen).
     */
    public function coarsenCoordinatesForUser(string $userId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE LicensePlateCatch
             SET latitude = ROUND(latitude, 2),
                 longitude = ROUND(longitude, 2),
                 gpsPrecision = 'approx'
             WHERE userId = ? AND gpsPrecision = 'exact' AND latitude IS NOT NULL AND longitude IS NOT NULL"
        );
        $stmt->execute([$userId]);
        return $stmt->rowCount();
    }

    /**
     * Liefert alle Funde in einem UTC-Zeitfenster [fromUtc, toUtc) fuer den Tages-Digest.
     *
     * @return list<array<string, mixed>>
     */
    public function listCreatedBetween(string $fromUtc, string $toUtc): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT
                c.id, c.userId, c.plateId, c.createdAt,
                p.countryCode, p.code, p.regionName, p.originName, p.subdivision,
                u.displayName
             FROM LicensePlateCatch c
             INNER JOIN LicensePlateCatalog p ON p.id = c.plateId
             INNER JOIN User u ON u.id = c.userId
             WHERE c.createdAt >= ? AND c.createdAt < ?
             ORDER BY c.createdAt ASC, c.id ASC'
        );
        $stmt->execute([$fromUtc, $toUtc]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateCatch(array $row): array
    {
        if (array_key_exists('latitude', $row) && $row['latitude'] !== null) {
            $row['latitude'] = (float) $row['latitude'];
        }
        if (array_key_exists('longitude', $row) && $row['longitude'] !== null) {
            $row['longitude'] = (float) $row['longitude'];
        }
        if (array_key_exists('registeredVehicles', $row)) {
            $row['registeredVehicles'] = $row['registeredVehicles'] !== null ? (int) $row['registeredVehicles'] : null;
        }
        if (array_key_exists('registeredVehiclesYear', $row)) {
            $row['registeredVehiclesYear'] = $row['registeredVehiclesYear'] !== null ? (int) $row['registeredVehiclesYear'] : null;
        }
        if (array_key_exists('gpsVisibility', $row) && ($row['gpsVisibility'] === null || $row['gpsVisibility'] === '')) {
            $row['gpsVisibility'] = 'all';
        }
        return $row;
    }
}
