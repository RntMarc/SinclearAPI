<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use InvalidArgumentException;
use Sinclear\Api\Repository\LicensePlateCatalogRepository;
use Sinclear\Api\Repository\LicensePlateCountryRepository;

final readonly class LicensePlateAdminService
{
    public function __construct(
        private LicensePlateCountryRepository $countries,
        private LicensePlateCatalogRepository $catalog,
        private LicensePlateService $licensePlateService,
    ) {}

    /** @return list<array<string, mixed>> */
    public function listCountries(): array
    {
        return $this->countries->listAllForAdmin();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createCountry(array $input): array
    {
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        if (!preg_match('/^[A-Z]{2}$/D', $code)) {
            throw new InvalidArgumentException('invalid_country_code');
        }
        if ($this->countries->findByCode($code) !== null) {
            throw new InvalidArgumentException('country_code_taken');
        }

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('invalid_country_name');
        }

        $sortOrder = self::parseInt($input['sortOrder'] ?? 0, 'invalid_sort_order');
        $isActive = self::parseBool($input['isActive'] ?? true, 'invalid_is_active');

        $this->countries->create([
            'code' => $code,
            'name' => $name,
            'isActive' => $isActive,
            'sortOrder' => $sortOrder,
        ]);

        return $this->countries->findByCode($code)
            ?? throw new \RuntimeException('license_plate_country_persist_failed');
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateCountry(string $code, array $input): array
    {
        $code = strtoupper(trim($code));
        if ($this->countries->findByCode($code) === null) {
            throw new InvalidArgumentException('country_not_found');
        }

        $data = [];
        if (array_key_exists('name', $input)) {
            $name = trim((string) $input['name']);
            if ($name === '' || mb_strlen($name) > 100) {
                throw new InvalidArgumentException('invalid_country_name');
            }
            $data['name'] = $name;
        }
        if (array_key_exists('sortOrder', $input)) {
            $data['sortOrder'] = self::parseInt($input['sortOrder'], 'invalid_sort_order');
        }
        if (array_key_exists('isActive', $input)) {
            $data['isActive'] = self::parseBool($input['isActive'], 'invalid_is_active');
        }
        if ($data === []) {
            throw new InvalidArgumentException('no_fields_to_update');
        }

        $this->countries->update($code, $data);

        return $this->countries->findByCode($code)
            ?? throw new \RuntimeException('license_plate_country_persist_failed');
    }

    public function deleteCountry(string $code): bool
    {
        return $this->countries->delete(strtoupper(trim($code)));
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{page: int, limit: int, total: int, totalPages: int}}
     */
    public function listCatalog(
        ?string $countryCode,
        ?string $subdivision,
        ?string $category,
        ?string $search,
        int $page,
        int $limit,
    ): array {
        $page = max(1, $page);
        $limit = max(1, min(200, $limit));
        $offset = ($page - 1) * $limit;

        $result = $this->catalog->listForAdmin(
            $countryCode !== null && trim($countryCode) !== '' ? trim($countryCode) : null,
            $subdivision !== null && trim($subdivision) !== '' ? trim($subdivision) : null,
            $category !== null && trim($category) !== '' ? trim($category) : null,
            $search !== null && trim($search) !== '' ? trim($search) : null,
            $limit,
            $offset,
        );

        $total = $result['total'];
        return [
            'data' => $result['data'],
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => $total > 0 ? (int) ceil($total / $limit) : 0,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createPlate(array $input): array
    {
        $countryCode = strtoupper(trim((string) ($input['countryCode'] ?? '')));
        if ($countryCode === '' || $this->countries->findByCode($countryCode) === null) {
            throw new InvalidArgumentException('country_not_found');
        }

        $code = mb_strtoupper(trim((string) ($input['code'] ?? '')));
        if ($code === '' || mb_strlen($code) > 16) {
            throw new InvalidArgumentException('invalid_plate_code');
        }
        if ($this->catalog->codeExists($countryCode, $code)) {
            throw new InvalidArgumentException('plate_code_taken');
        }

        $regionName = trim((string) ($input['regionName'] ?? ''));
        if ($regionName === '' || mb_strlen($regionName) > 191) {
            throw new InvalidArgumentException('invalid_region_name');
        }

        $originRaw = $input['originName'] ?? null;
        $originName = is_string($originRaw) && trim($originRaw) !== '' ? trim($originRaw) : null;
        if ($originName !== null && mb_strlen($originName) > 191) {
            throw new InvalidArgumentException('invalid_origin_name');
        }

        $subdivision = trim((string) ($input['subdivision'] ?? ''));
        if ($subdivision === '' || mb_strlen($subdivision) > 100) {
            throw new InvalidArgumentException('invalid_subdivision');
        }

        $category = trim((string) ($input['category'] ?? 'regular'));
        if (!in_array($category, LicensePlateService::VALID_CATEGORIES, true)) {
            throw new InvalidArgumentException('invalid_category');
        }

        $isActive = self::parseBool($input['isActive'] ?? true, 'invalid_is_active');

        $id = $this->catalog->create([
            'countryCode' => $countryCode,
            'code' => $code,
            'regionName' => $regionName,
            'originName' => $originName,
            'subdivision' => $subdivision,
            'category' => $category,
            'isActive' => $isActive,
        ]);

        return $this->catalog->findById($id)
            ?? throw new \RuntimeException('license_plate_persist_failed');
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updatePlate(string $id, array $input): array
    {
        $existing = $this->catalog->findById($id);
        if ($existing === null) {
            throw new InvalidArgumentException('plate_not_found');
        }

        $data = [];
        $countryCode = (string) $existing['countryCode'];
        if (array_key_exists('countryCode', $input)) {
            $countryCode = strtoupper(trim((string) $input['countryCode']));
            if ($countryCode === '' || $this->countries->findByCode($countryCode) === null) {
                throw new InvalidArgumentException('country_not_found');
            }
            $data['countryCode'] = $countryCode;
        }
        $code = (string) $existing['code'];
        if (array_key_exists('code', $input)) {
            $code = mb_strtoupper(trim((string) $input['code']));
            if ($code === '' || mb_strlen($code) > 16) {
                throw new InvalidArgumentException('invalid_plate_code');
            }
            $data['code'] = $code;
        }
        if ((array_key_exists('countryCode', $input) || array_key_exists('code', $input))
            && $this->catalog->codeExists($countryCode, $code, $id)) {
            throw new InvalidArgumentException('plate_code_taken');
        }
        if (array_key_exists('regionName', $input)) {
            $regionName = trim((string) $input['regionName']);
            if ($regionName === '' || mb_strlen($regionName) > 191) {
                throw new InvalidArgumentException('invalid_region_name');
            }
            $data['regionName'] = $regionName;
        }
        if (array_key_exists('originName', $input)) {
            $originRaw = $input['originName'];
            $originName = is_string($originRaw) && trim($originRaw) !== '' ? trim($originRaw) : null;
            if ($originName !== null && mb_strlen($originName) > 191) {
                throw new InvalidArgumentException('invalid_origin_name');
            }
            $data['originName'] = $originName;
        }
        if (array_key_exists('subdivision', $input)) {
            $subdivision = trim((string) $input['subdivision']);
            if ($subdivision === '' || mb_strlen($subdivision) > 100) {
                throw new InvalidArgumentException('invalid_subdivision');
            }
            $data['subdivision'] = $subdivision;
        }
        if (array_key_exists('category', $input)) {
            $category = trim((string) $input['category']);
            if (!in_array($category, LicensePlateService::VALID_CATEGORIES, true)) {
                throw new InvalidArgumentException('invalid_category');
            }
            $data['category'] = $category;
        }
        if (array_key_exists('isActive', $input)) {
            $data['isActive'] = self::parseBool($input['isActive'], 'invalid_is_active');
        }
        if ($data === []) {
            throw new InvalidArgumentException('no_fields_to_update');
        }

        $this->catalog->update($id, $data);

        return $this->catalog->findById($id)
            ?? throw new \RuntimeException('license_plate_persist_failed');
    }

    public function deletePlate(string $id): bool
    {
        return $this->catalog->delete($id);
    }

    public function deleteCatch(string $catchId): bool
    {
        return $this->licensePlateService->deleteCatchAsAdmin($catchId);
    }

    private static function parseInt(mixed $value, string $error): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/D', trim($value)) === 1) {
            return (int) trim($value);
        }
        throw new InvalidArgumentException($error);
    }

    private static function parseBool(mixed $value, string $error): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true', 'yes', 'on' => true,
                '0', 'false', 'no', 'off' => false,
                default => throw new InvalidArgumentException($error),
            };
        }
        throw new InvalidArgumentException($error);
    }
}
