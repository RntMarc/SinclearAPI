<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sinclear\Api\Repository\ArcadeGameRepository;
use Sinclear\Api\Repository\ArcadeScoreRepository;
use Sinclear\Api\Repository\CloseFriendRepository;
use Sinclear\Api\Repository\LicensePlateCatalogRepository;
use Sinclear\Api\Repository\LicensePlateCatchRepository;
use Sinclear\Api\Repository\LicensePlateCountryRepository;
use Sinclear\Api\Repository\LicensePlateUserSettingRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\LicensePlatePolicy;
use Sinclear\Api\Support\DateTimeValue;

final readonly class LicensePlateService
{
    public const string GAME_SLUG = 'kennzeichensammler';
    public const int MAX_PHOTO_BYTES = 30 * 1024;
    public const int MAX_PHOTO_DIMENSION = 480;
    public const array VALID_GPS_MODES = ['none', 'approx', 'exact'];
    public const array VALID_GPS_VISIBILITIES = ['private', 'close_friends', 'all'];
    public const array VALID_CATEGORIES = ['regular', 'altkennzeichen', 'special'];
    public const array VALID_RARITIES = ['very_rare', 'rare', 'uncommon', 'common', 'very_common', 'unknown'];
    public const array VALID_DISPLAY_MODES = ['district_first', 'origin_first'];
    public const array VALID_NOTIFICATION_MODES = ['disabled', 'instant', 'daily_digest'];
    public const array VALID_DEFAULT_TABS = ['overview', 'collection', 'map', 'leaderboard'];
    public const array VALID_DEFAULT_COLLECTION_VIEWS = ['all', 'subdivisions', 'community'];

    public const string DEFAULT_GPS_MODE = 'approx';
    public const string DEFAULT_GPS_VISIBILITY = 'all';
    public const string DEFAULT_DISPLAY_MODE = 'district_first';
    public const string DEFAULT_NOTIFICATION_MODE = 'disabled';
    public const string DEFAULT_TAB = 'overview';
    public const string DEFAULT_COLLECTION_VIEW = 'all';

    public function __construct(
        private LicensePlateCountryRepository $countries,
        private LicensePlateCatalogRepository $catalog,
        private LicensePlateCatchRepository $catches,
        private LicensePlateUserSettingRepository $settings,
        private CloseFriendRepository $closeFriends,
        private ArcadeGameRepository $arcadeGames,
        private ArcadeScoreRepository $arcadeScores,
        private ImageService $imageService,
        private LicensePlatePolicy $policy,
        private UserRepository $users,
        private ?OnFireService $onFireService = null,
        private string $plateRecognizerApiKey = '',
        private string $plateRecognizerBaseUrl = 'https://api.platerecognizer.com/v1/plate-reader/',
        private ?NotificationService $notificationService = null,
    ) {}

    /**
     * Klassifiziert ein Kennzeichen anhand des KBA-Fahrzeugbestands (FZ 1.1) seines Zulassungsbezirks.
     */
    public static function rarityForVehicleCount(?int $count): string
    {
        if ($count === null) {
            return 'unknown';
        }
        if ($count < 60000) {
            return 'very_rare';
        }
        if ($count < 120000) {
            return 'rare';
        }
        if ($count < 200000) {
            return 'uncommon';
        }
        if ($count < 350000) {
            return 'common';
        }
        return 'very_common';
    }

    public function isOcrAvailable(): bool
    {
        return trim($this->plateRecognizerApiKey) !== '';
    }

    /** @return list<array<string, mixed>> */
    public function listCountries(string $userId): array
    {
        return array_map(static fn (array $row): array => [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'totalPlates' => (int) $row['totalPlates'],
            'myCaughtCount' => (int) $row['myCaughtCount'],
            'communityCaughtCount' => (int) $row['communityCaughtCount'],
        ], $this->countries->listActiveWithCounts($userId));
    }

    /**
     * @return array{data: list<array<string, mixed>>, subdivisions: list<string>}
     */
    public function listCatalog(
        string $userId,
        string $countryCode,
        ?string $subdivision,
        ?string $category,
        ?string $search,
        ?string $rarity = null,
    ): array {
        $countryCode = strtoupper(trim($countryCode));
        if ($countryCode === '' || $this->countries->findByCode($countryCode) === null) {
            throw new InvalidArgumentException('country_not_found');
        }

        if ($category !== null && $category !== '' && !in_array($category, self::VALID_CATEGORIES, true)) {
            throw new InvalidArgumentException('invalid_category');
        }

        $rarityTrimmed = $rarity !== null && trim($rarity) !== '' ? trim($rarity) : null;
        if ($rarityTrimmed !== null && !in_array($rarityTrimmed, self::VALID_RARITIES, true)) {
            throw new InvalidArgumentException('invalid_rarity');
        }

        $searchTrimmed = $search !== null && trim($search) !== '' ? trim($search) : null;
        $items = $this->catalog->listActiveForUser(
            $countryCode,
            $userId,
            $subdivision !== null && trim($subdivision) !== '' ? trim($subdivision) : null,
            $category !== null && $category !== '' ? $category : null,
            $searchTrimmed,
            $rarityTrimmed,
        );

        if ($searchTrimmed !== null) {
            usort($items, static function (array $a, array $b) use ($searchTrimmed): int {
                $ra = self::searchRank(
                    (string) $a['code'],
                    (string) $a['regionName'],
                    (string) $a['subdivision'],
                    $searchTrimmed,
                    isset($a['originName']) && is_string($a['originName']) ? $a['originName'] : null,
                );
                $rb = self::searchRank(
                    (string) $b['code'],
                    (string) $b['regionName'],
                    (string) $b['subdivision'],
                    $searchTrimmed,
                    isset($b['originName']) && is_string($b['originName']) ? $b['originName'] : null,
                );
                if ($ra !== $rb) {
                    return $ra <=> $rb;
                }
                $lenDiff = mb_strlen((string) $a['code']) <=> mb_strlen((string) $b['code']);
                if ($lenDiff !== 0) {
                    return $lenDiff;
                }
                return strcmp((string) $a['code'], (string) $b['code']);
            });
        }

        $data = array_map(static function (array $row): array {
            $myCatchId = isset($row['myCatchId']) && is_string($row['myCatchId']) && $row['myCatchId'] !== ''
                ? $row['myCatchId']
                : null;
            $myCaughtAt = null;
            if ($myCatchId !== null) {
                $myCaughtAt = self::formatCaughtAt(
                    isset($row['myCaughtAt']) ? (string) $row['myCaughtAt'] : null,
                    isset($row['myTimezone']) ? (string) $row['myTimezone'] : null,
                );
            }

            $vehicles = isset($row['registeredVehicles']) ? (int) $row['registeredVehicles'] : null;
            $vehiclesYear = isset($row['registeredVehiclesYear']) ? (int) $row['registeredVehiclesYear'] : null;

            return [
                'id' => (string) $row['id'],
                'countryCode' => (string) $row['countryCode'],
                'code' => (string) $row['code'],
                'regionName' => (string) $row['regionName'],
                'originName' => isset($row['originName']) && is_string($row['originName']) && $row['originName'] !== ''
                    ? $row['originName']
                    : null,
                'subdivision' => (string) $row['subdivision'],
                'category' => (string) $row['category'],
                'registeredVehicles' => $vehicles,
                'registeredVehiclesYear' => $vehiclesYear,
                'rarity' => self::rarityForVehicleCount($vehicles),
                'myCatchId' => $myCatchId,
                'myCaughtAt' => $myCaughtAt,
                'communityFinderCount' => (int) $row['communityFinderCount'],
            ];
        }, $items);

        return [
            'data' => $data,
            'subdivisions' => $this->catalog->listSubdivisions($countryCode),
        ];
    }

    /** @return array<string, mixed> */
    public function getPlateDetail(string $plateId, AuthenticatedUser $requester): array
    {
        $plate = $this->catalog->findActiveById($plateId);
        if ($plate === null) {
            throw new InvalidArgumentException('plate_not_found');
        }

        $findersRaw = $this->catches->listFindersForPlate($plateId);
        $ownerSet = $this->closeFriends->listOwnerSetForFriend($requester->id);

        $myCatch = null;
        $finders = [];
        foreach ($findersRaw as $row) {
            $formatted = $this->formatFinder($row, $requester, $ownerSet);
            $finders[] = $formatted;
            if ((string) $row['userId'] === $requester->id) {
                $myCatch = $formatted;
            }
        }

        $vehicles = isset($plate['registeredVehicles']) ? (int) $plate['registeredVehicles'] : null;
        $vehiclesYear = isset($plate['registeredVehiclesYear']) ? (int) $plate['registeredVehiclesYear'] : null;

        return [
            'plate' => [
                'id' => (string) $plate['id'],
                'countryCode' => (string) $plate['countryCode'],
                'code' => (string) $plate['code'],
                'regionName' => (string) $plate['regionName'],
                'originName' => isset($plate['originName']) && is_string($plate['originName']) && $plate['originName'] !== ''
                    ? $plate['originName']
                    : null,
                'subdivision' => (string) $plate['subdivision'],
                'category' => (string) $plate['category'],
                'registeredVehicles' => $vehicles,
                'registeredVehiclesYear' => $vehiclesYear,
                'rarity' => self::rarityForVehicleCount($vehicles),
            ],
            'myCatch' => $myCatch,
            'finders' => $finders,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function listMyCatches(string $userId, ?string $countryCode = null): array
    {
        $rows = $this->catches->listByUser($userId, $countryCode);

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'plateId' => (string) $row['plateId'],
            'countryCode' => (string) $row['countryCode'],
            'code' => (string) $row['code'],
            'regionName' => (string) $row['regionName'],
            'subdivision' => (string) $row['subdivision'],
            'category' => (string) $row['category'],
            'caughtAt' => self::formatCaughtAt((string) $row['caughtAt'], (string) $row['timezone']),
            'timezone' => (string) $row['timezone'],
            'latitude' => $row['latitude'] ?? null,
            'longitude' => $row['longitude'] ?? null,
            'gpsPrecision' => (string) $row['gpsPrecision'],
        ], $rows);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createCatch(AuthenticatedUser $user, array $input): array
    {
        $plateId = trim((string) ($input['plateId'] ?? ''));
        if ($plateId === '') {
            throw new InvalidArgumentException('plate_required');
        }

        $plate = $this->catalog->findActiveById($plateId);
        if ($plate === null) {
            throw new InvalidArgumentException('plate_not_found');
        }

        if ($this->catches->findByUserAndPlate($user->id, $plateId) !== null) {
            throw new InvalidArgumentException('plate_already_caught');
        }

        $imageRaw = $input['image'] ?? '';
        if (!is_string($imageRaw) || trim($imageRaw) === '') {
            throw new InvalidArgumentException('invalid_image');
        }

        // Data-URI-Praefix tolerieren
        $imageBase64 = self::stripDataUri($imageRaw);
        $photoMeta = $this->imageService->validateWithMetadata(
            $imageBase64,
            self::MAX_PHOTO_BYTES,
            self::MAX_PHOTO_DIMENSION,
            null,
            false,
        );

        $timezone = DateTimeValue::assertTimeZone(
            is_string($input['timezone'] ?? null) ? $input['timezone'] : DateTimeValue::DEFAULT_TIMEZONE,
        )->getName();

        $caughtAtRaw = $input['caughtAt'] ?? null;
        if (is_string($caughtAtRaw) && trim($caughtAtRaw) !== '') {
            $caughtAtUtc = DateTimeValue::parseInstant($caughtAtRaw);
        } else {
            $caughtAtUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }

        $userSetting = $this->getSettings($user->id);
        $gps = self::normalizeGps(
            $userSetting['gpsMode'],
            $input['latitude'] ?? null,
            $input['longitude'] ?? null,
        );

        try {
            $catchId = $this->catches->createWithPhoto([
                'userId' => $user->id,
                'plateId' => $plateId,
                'caughtAt' => $caughtAtUtc->format('Y-m-d H:i:s.v'),
                'timezone' => $timezone,
                'latitude' => $gps['latitude'],
                'longitude' => $gps['longitude'],
                'gpsPrecision' => $gps['precision'],
                'photo' => $photoMeta,
            ]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new InvalidArgumentException('plate_already_caught');
            }
            throw $e;
        }

        $this->syncArcadeScore($user->id);
        $this->onFireService?->record($user->id, 'license_plate_found', $plateId);

        $created = $this->catches->findById($catchId);
        if ($created === null) {
            throw new \RuntimeException('license_plate_catch_persist_failed');
        }

        $this->notifyInstantCatch($user, $created);

        $vehicles = isset($created['registeredVehicles']) ? (int) $created['registeredVehicles'] : null;
        $vehiclesYear = isset($created['registeredVehiclesYear']) ? (int) $created['registeredVehiclesYear'] : null;

        return [
            'id' => (string) $created['id'],
            'plateId' => (string) $created['plateId'],
            'countryCode' => (string) $created['countryCode'],
            'code' => (string) $created['code'],
            'regionName' => (string) $created['regionName'],
            'originName' => isset($created['originName']) && is_string($created['originName']) && $created['originName'] !== ''
                ? $created['originName']
                : null,
            'subdivision' => (string) $created['subdivision'],
            'category' => (string) $created['category'],
            'registeredVehicles' => $vehicles,
            'registeredVehiclesYear' => $vehiclesYear,
            'rarity' => self::rarityForVehicleCount($vehicles),
            'caughtAt' => self::formatCaughtAt((string) $created['caughtAt'], (string) $created['timezone']),
            'timezone' => (string) $created['timezone'],
            'latitude' => $created['latitude'] ?? null,
            'longitude' => $created['longitude'] ?? null,
            'gpsPrecision' => (string) $created['gpsPrecision'],
            'photoSizeBytes' => $photoMeta['sizeBytes'],
            'photoWidth' => $photoMeta['width'],
            'photoHeight' => $photoMeta['height'],
        ];
    }

    public function deleteCatch(string $catchId, AuthenticatedUser $requester): bool
    {
        $existing = $this->catches->findById($catchId);
        if ($existing === null) {
            return false;
        }

        $ownerId = (string) $existing['userId'];
        if (!$this->policy->canDeleteCatch($requester, $ownerId)) {
            throw new InvalidArgumentException('forbidden');
        }

        $deleted = $this->catches->delete($catchId);
        if ($deleted) {
            $this->syncArcadeScore($ownerId);
        }

        return $deleted;
    }

    public function deleteCatchAsAdmin(string $catchId): bool
    {
        $existing = $this->catches->findById($catchId);
        if ($existing === null) {
            return false;
        }

        $ownerId = (string) $existing['userId'];
        $deleted = $this->catches->delete($catchId);
        if ($deleted) {
            $this->syncArcadeScore($ownerId);
        }

        return $deleted;
    }

    /** @return array<string, mixed>|null */
    public function getCatchPhoto(string $catchId): ?array
    {
        $photo = $this->catches->findPhotoByCatchId($catchId);
        if ($photo === null) {
            return null;
        }

        return [
            'image' => (string) $photo['content'],
            'mimeType' => (string) $photo['mimeType'],
            'width' => (int) $photo['width'],
            'height' => (int) $photo['height'],
            'sizeBytes' => (int) $photo['sizeBytes'],
            'contentHash' => (string) $photo['contentHash'],
        ];
    }

    /**
     * Liefert Profil, Rang, Länderfortschritt und Funde (ohne Fotos) eines Spielers
     * für die Profil- und Vergleichsansicht. GPS-Koordinaten werden nicht offengelegt;
     * `hasCoordinates` spiegelt nur wider, ob der Fund unter Einhaltung der
     * Sichtbarkeit einen Karten-Pin besitzt.
     *
     * @return array<string, mixed>
     */
    public function getUserProfile(
        AuthenticatedUser $requester,
        string $targetUserId,
        ?string $countryCode = 'DE',
    ): array {
        $targetUserId = trim($targetUserId);
        if ($targetUserId === '') {
            throw new InvalidArgumentException('invalid_user_id');
        }

        $targetUser = $this->users->findById($targetUserId);
        if ($targetUser === null) {
            throw new InvalidArgumentException('user_not_found');
        }

        $normalizedCountry = $countryCode !== null ? strtoupper(trim($countryCode)) : 'DE';
        $filterCountry = ($normalizedCountry === '' || $normalizedCountry === 'ALL') ? null : $normalizedCountry;
        if ($filterCountry !== null && $this->countries->findByCode($filterCountry) === null) {
            throw new InvalidArgumentException('country_not_found');
        }

        $countries = array_map(static fn (array $row): array => [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'totalPlates' => (int) $row['totalPlates'],
            'caughtCount' => (int) $row['myCaughtCount'],
        ], $this->countries->listActiveWithCounts($targetUserId));

        $countryRanking = $filterCountry !== null
            ? $this->catches->findUserRanking($filterCountry, $targetUserId)
            : null;
        $globalRanking = $this->catches->findUserRanking(null, $targetUserId);

        $isMe = $requester->id === $targetUserId;
        $targetSettings = $this->getSettings($targetUserId);
        $canSeeTargetGps = $isMe || $this->policy->canViewGps(
            $requester,
            $targetUserId,
            $targetSettings['gpsVisibility'],
        );

        $rows = $this->catches->listByUser($targetUserId, $filterCountry);
        $catches = array_map(static function (array $row) use ($canSeeTargetGps): array {
            $hasCoords = $canSeeTargetGps
                && $row['latitude'] !== null
                && $row['longitude'] !== null
                && (string) $row['gpsPrecision'] !== 'none';

            $vehicles = isset($row['registeredVehicles']) ? (int) $row['registeredVehicles'] : null;
            $vehiclesYear = isset($row['registeredVehiclesYear']) ? (int) $row['registeredVehiclesYear'] : null;

            return [
                'id' => (string) $row['id'],
                'plateId' => (string) $row['plateId'],
                'countryCode' => (string) $row['countryCode'],
                'code' => (string) $row['code'],
                'regionName' => (string) $row['regionName'],
                'originName' => isset($row['originName']) && is_string($row['originName']) && $row['originName'] !== ''
                    ? $row['originName']
                    : null,
                'subdivision' => (string) $row['subdivision'],
                'category' => (string) $row['category'],
                'registeredVehicles' => $vehicles,
                'registeredVehiclesYear' => $vehiclesYear,
                'rarity' => self::rarityForVehicleCount($vehicles),
                'caughtAt' => self::formatCaughtAt((string) $row['caughtAt'], (string) $row['timezone']),
                'timezone' => (string) $row['timezone'],
                'hasCoordinates' => $hasCoords,
            ];
        }, $rows);

        return [
            'user' => [
                'id' => (string) $targetUser['id'],
                'displayName' => (string) ($targetUser['displayName'] ?? ''),
                'image' => $targetUser['image'] ?? null,
            ],
            'country' => $filterCountry ?? 'all',
            'isMe' => $isMe,
            'canViewMap' => $canSeeTargetGps,
            'rank' => $countryRanking !== null ? [
                'rank' => $countryRanking['rank'],
                'score' => $countryRanking['score'],
                'reachedAt' => self::formatUtc($countryRanking['reachedAt']),
            ] : null,
            'globalRank' => $globalRanking !== null ? [
                'rank' => $globalRanking['rank'],
                'score' => $globalRanking['score'],
                'reachedAt' => self::formatUtc($globalRanking['reachedAt']),
            ] : null,
            'countries' => $countries,
            'catches' => $catches,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function getMapPins(
        AuthenticatedUser $requester,
        string $countryCode,
        string $scope,
        ?string $targetUserId = null,
    ): array {
        $countryCode = strtoupper(trim($countryCode));
        if ($countryCode === '' || $this->countries->findByCode($countryCode) === null) {
            throw new InvalidArgumentException('country_not_found');
        }

        $normalizedScope = match ($scope) {
            'community' => 'community',
            'user' => 'user',
            default => 'me',
        };

        $onlyUserId = match ($normalizedScope) {
            'me' => $requester->id,
            'user' => trim((string) ($targetUserId ?? '')),
            default => null,
        };
        if ($normalizedScope === 'user' && $onlyUserId === '') {
            throw new InvalidArgumentException('invalid_user_id');
        }

        $rows = $this->catches->listWithCoordinates($countryCode, $onlyUserId);
        $needsVisibilityCheck = $normalizedScope === 'community'
            || ($normalizedScope === 'user' && $onlyUserId !== $requester->id);
        $ownerSet = $needsVisibilityCheck
            ? $this->closeFriends->listOwnerSetForFriend($requester->id)
            : null;

        $pins = [];
        foreach ($rows as $row) {
            $ownerId = (string) $row['userId'];
            $visibility = (string) ($row['gpsVisibility'] ?? self::DEFAULT_GPS_VISIBILITY);
            if ($needsVisibilityCheck && !$this->policy->canViewGps($requester, $ownerId, $visibility, $ownerSet)) {
                continue;
            }
            if ($row['latitude'] === null || $row['longitude'] === null) {
                continue;
            }

            $vehicles = isset($row['registeredVehicles']) ? (int) $row['registeredVehicles'] : null;
            $vehiclesYear = isset($row['registeredVehiclesYear']) ? (int) $row['registeredVehiclesYear'] : null;

            $pins[] = [
                'catchId' => (string) $row['id'],
                'plateId' => (string) $row['plateId'],
                'countryCode' => (string) $row['countryCode'],
                'code' => (string) $row['code'],
                'regionName' => (string) $row['regionName'],
                'originName' => isset($row['originName']) && is_string($row['originName']) && $row['originName'] !== ''
                    ? $row['originName']
                    : null,
                'subdivision' => (string) $row['subdivision'],
                'category' => (string) $row['category'],
                'registeredVehicles' => $vehicles,
                'registeredVehiclesYear' => $vehiclesYear,
                'rarity' => self::rarityForVehicleCount($vehicles),
                'user' => [
                    'id' => $ownerId,
                    'displayName' => (string) ($row['displayName'] ?? ''),
                    'image' => $row['userImage'] ?? null,
                ],
                'caughtAt' => self::formatCaughtAt((string) $row['caughtAt'], (string) $row['timezone']),
                'timezone' => (string) $row['timezone'],
                'latitude' => (float) $row['latitude'],
                'longitude' => (float) $row['longitude'],
                'gpsPrecision' => (string) $row['gpsPrecision'],
                'isOwn' => $ownerId === $requester->id,
            ];
        }

        return $pins;
    }

    /**
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array{page: int, limit: int, total: int, totalPages: int, country: string},
     *     me: array<string, mixed>|null
     * }
     */
    public function leaderboard(string $country, int $page, int $limit, string $currentUserId): array
    {
        $normalizedCountry = strtoupper(trim($country));
        $filterCountry = ($normalizedCountry === '' || $normalizedCountry === 'ALL') ? null : $normalizedCountry;
        if ($filterCountry !== null && $this->countries->findByCode($filterCountry) === null) {
            throw new InvalidArgumentException('country_not_found');
        }

        $offset = ($page - 1) * $limit;
        $result = $this->catches->listLeaderboard($filterCountry, $limit, $offset);

        $data = [];
        foreach ($result['data'] as $index => $row) {
            $data[] = [
                'rank' => $offset + $index + 1,
                'userId' => (string) $row['userId'],
                'name' => (string) ($row['displayName'] ?? ''),
                'image' => $row['userImage'] ?? null,
                'score' => (int) $row['score'],
                'reachedAt' => self::formatUtc($row['reachedAt'] ?? null),
            ];
        }

        $meRanking = $this->catches->findUserRanking($filterCountry, $currentUserId);
        $me = null;
        if ($meRanking !== null) {
            $me = [
                'rank' => $meRanking['rank'],
                'userId' => $currentUserId,
                'score' => $meRanking['score'],
                'reachedAt' => self::formatUtc($meRanking['reachedAt']),
            ];
        }

        $total = $result['total'];
        return [
            'data' => $data,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => $total > 0 ? (int) ceil($total / $limit) : 0,
                'country' => $filterCountry ?? 'all',
            ],
            'me' => $me,
        ];
    }

    /**
     * @return array{
     *     gpsMode: string,
     *     gpsVisibility: string,
     *     onboardingCompleted: bool,
     *     displayMode: string,
     *     notificationMode: string,
     *     defaultTab: string,
     *     defaultCollectionView: string,
     *     notificationOnboardingCompleted: bool,
     *     ocrAvailable: bool
     * }
     */
    public function getSettings(string $userId): array
    {
        $existing = $this->settings->findByUser($userId);
        if ($existing !== null) {
            return [...$existing, 'ocrAvailable' => $this->isOcrAvailable()];
        }

        return [
            'gpsMode' => self::DEFAULT_GPS_MODE,
            'gpsVisibility' => self::DEFAULT_GPS_VISIBILITY,
            'onboardingCompleted' => false,
            'displayMode' => self::DEFAULT_DISPLAY_MODE,
            'notificationMode' => self::DEFAULT_NOTIFICATION_MODE,
            'defaultTab' => self::DEFAULT_TAB,
            'defaultCollectionView' => self::DEFAULT_COLLECTION_VIEW,
            'notificationOnboardingCompleted' => false,
            'ocrAvailable' => $this->isOcrAvailable(),
        ];
    }

    /**
     * Ruft die konfigurierte Plate Recognizer Snapshot API auf (nur on-demand)
     * und ordnet erkannte Ortskürzel dem aktiven Katalog zu.
     *
     * @param array<string, mixed> $input
     * @return array{rawPlate: string|null, candidates: list<array<string, mixed>>}
     */
    public function recognizePlate(AuthenticatedUser $user, array $input): array
    {
        if (!$this->isOcrAvailable()) {
            throw new InvalidArgumentException('ocr_disabled');
        }

        $countryCode = strtoupper(trim((string) ($input['country'] ?? 'DE')));
        if ($countryCode === '' || $this->countries->findByCode($countryCode) === null) {
            throw new InvalidArgumentException('country_not_found');
        }

        $imageRaw = $input['image'] ?? '';
        if (!is_string($imageRaw) || trim($imageRaw) === '') {
            throw new InvalidArgumentException('invalid_image');
        }
        $imageBase64 = self::stripDataUri($imageRaw);
        $photoMeta = $this->imageService->validateWithMetadata(
            $imageBase64,
            100 * 1024,
            1024,
            null,
            false,
        );

        $binary = base64_decode($photoMeta['image'], true);
        if ($binary === false || $binary === '') {
            throw new InvalidArgumentException('invalid_image_encoding');
        }

        $payload = [
            'upload' => base64_encode($binary),
            'regions' => strtolower($countryCode),
        ];

        $ch = curl_init($this->plateRecognizerBaseUrl);
        if ($ch === false) {
            throw new \RuntimeException('ocr_request_failed');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Authorization: Token ' . trim($this->plateRecognizerApiKey),
            ],
            CURLOPT_POSTFIELDS => $payload,
        ]);
        $rawBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($rawBody) || $status < 200 || $status >= 300) {
            throw new \RuntimeException('ocr_provider_error');
        }

        $decoded = json_decode($rawBody, true);
        $results = is_array($decoded) && is_array($decoded['results'] ?? null) ? $decoded['results'] : [];
        if ($results === []) {
            return ['rawPlate' => null, 'candidates' => []];
        }

        $catalogItems = $this->catalog->listActiveForUser($countryCode, $user->id);
        $byCode = [];
        foreach ($catalogItems as $item) {
            $byCode[mb_strtoupper((string) $item['code'])] = $item;
        }

        $primaryRaw = is_string($results[0]['plate'] ?? null) ? mb_strtoupper((string) $results[0]['plate']) : null;
        $seen = [];
        $candidates = [];

        foreach ($results as $res) {
            $rawCandidates = [];
            if (is_string($res['plate'] ?? null)) {
                $rawCandidates[] = ['plate' => $res['plate'], 'score' => (float) ($res['score'] ?? 0.5)];
            }
            if (is_array($res['candidates'] ?? null)) {
                foreach ($res['candidates'] as $cand) {
                    if (is_string($cand['plate'] ?? null)) {
                        $rawCandidates[] = ['plate' => $cand['plate'], 'score' => (float) ($cand['score'] ?? 0.3)];
                    }
                }
            }

            foreach ($rawCandidates as $cand) {
                foreach (self::extractGermanCodeCandidates($cand['plate']) as $prefix) {
                    if (isset($seen[$prefix]) || !isset($byCode[$prefix])) {
                        continue;
                    }
                    $seen[$prefix] = true;
                    $item = $byCode[$prefix];
                    $candidates[] = [
                        'plateId' => (string) $item['id'],
                        'code' => (string) $item['code'],
                        'regionName' => (string) $item['regionName'],
                        'originName' => isset($item['originName']) && is_string($item['originName']) && $item['originName'] !== ''
                            ? $item['originName']
                            : null,
                        'subdivision' => (string) $item['subdivision'],
                        'score' => round($cand['score'], 3),
                        'alreadyCaught' => isset($item['myCatchId']) && is_string($item['myCatchId']) && $item['myCatchId'] !== '',
                    ];
                }
            }
        }

        usort($candidates, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: (mb_strlen($b['code']) <=> mb_strlen($a['code'])));

        return [
            'rawPlate' => $primaryRaw,
            'candidates' => array_slice($candidates, 0, 5),
        ];
    }

    /**
     * Extrahiert mögliche deutsche Ortskürzel (1–3 Buchstaben) aus einer
     * OCR-Kennzeichenerkennung (z. B. `"B AB 1234"`, `"MON-XY42"`, `"BAB1234"`).
     *
     * @return list<string>
     */
    public static function extractGermanCodeCandidates(string $rawPlate): array
    {
        $clean = mb_strtoupper(trim($rawPlate));
        $clean = preg_replace('/[^A-ZÄÖÜ0-9\-\s]/u', '', $clean) ?? '';
        if ($clean === '') {
            return [];
        }

        $out = [];
        if (preg_match('/^([A-ZÄÖÜ]{1,3})[\-\s]+/u', $clean, $m) === 1) {
            $out[] = $m[1];
        }

        $lettersOnly = preg_replace('/[^A-ZÄÖÜ].*$/u', '', str_replace([' ', '-'], '', $clean)) ?? '';
        $len = min(3, mb_strlen($lettersOnly));
        for ($i = $len; $i >= 1; $i--) {
            $sub = mb_substr($lettersOnly, 0, $i);
            if ($sub !== '' && !in_array($sub, $out, true)) {
                $out[] = $sub;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *     gpsMode: string,
     *     gpsVisibility: string,
     *     onboardingCompleted: bool,
     *     displayMode: string,
     *     notificationMode: string,
     *     defaultTab: string,
     *     defaultCollectionView: string,
     *     notificationOnboardingCompleted: bool,
     *     updatedExistingCount: int
     * }
     */
    public function updateSettings(string $userId, array $input): array
    {
        $current = $this->getSettings($userId);

        $gpsMode = array_key_exists('gpsMode', $input)
            ? trim((string) $input['gpsMode'])
            : $current['gpsMode'];
        if (!in_array($gpsMode, self::VALID_GPS_MODES, true)) {
            throw new InvalidArgumentException('invalid_gps_mode');
        }

        $gpsVisibility = array_key_exists('gpsVisibility', $input)
            ? trim((string) $input['gpsVisibility'])
            : $current['gpsVisibility'];
        if (!in_array($gpsVisibility, self::VALID_GPS_VISIBILITIES, true)) {
            throw new InvalidArgumentException('invalid_gps_visibility');
        }

        $displayMode = array_key_exists('displayMode', $input)
            ? trim((string) $input['displayMode'])
            : $current['displayMode'];
        if (!in_array($displayMode, self::VALID_DISPLAY_MODES, true)) {
            throw new InvalidArgumentException('invalid_display_mode');
        }

        $notificationMode = array_key_exists('notificationMode', $input)
            ? trim((string) $input['notificationMode'])
            : $current['notificationMode'];
        if (!in_array($notificationMode, self::VALID_NOTIFICATION_MODES, true)) {
            throw new InvalidArgumentException('invalid_notification_mode');
        }

        $defaultTab = array_key_exists('defaultTab', $input)
            ? trim((string) $input['defaultTab'])
            : $current['defaultTab'];
        if (!in_array($defaultTab, self::VALID_DEFAULT_TABS, true)) {
            throw new InvalidArgumentException('invalid_default_tab');
        }

        $defaultCollectionView = array_key_exists('defaultCollectionView', $input)
            ? trim((string) $input['defaultCollectionView'])
            : $current['defaultCollectionView'];
        if (!in_array($defaultCollectionView, self::VALID_DEFAULT_COLLECTION_VIEWS, true)) {
            throw new InvalidArgumentException('invalid_default_collection_view');
        }

        $onboardingCompleted = array_key_exists('onboardingCompleted', $input)
            ? (bool) $input['onboardingCompleted']
            : true;

        $notificationOnboardingCompleted = array_key_exists('notificationOnboardingCompleted', $input)
            ? (bool) $input['notificationOnboardingCompleted']
            : (array_key_exists('notificationMode', $input) ? true : $current['notificationOnboardingCompleted']);

        $this->settings->upsert(
            $userId,
            $gpsMode,
            $gpsVisibility,
            $onboardingCompleted,
            $displayMode,
            $notificationMode,
            $defaultTab,
            $defaultCollectionView,
            $notificationOnboardingCompleted,
        );

        $applyToExisting = isset($input['applyToExisting']) && is_string($input['applyToExisting'])
            ? trim($input['applyToExisting'])
            : 'keep';

        $updatedExisting = match ($applyToExisting) {
            'none' => $this->catches->stripCoordinatesForUser($userId),
            'approx' => $this->catches->coarsenCoordinatesForUser($userId),
            'keep', '' => 0,
            default => throw new InvalidArgumentException('invalid_apply_to_existing'),
        };

        return [
            'gpsMode' => $gpsMode,
            'gpsVisibility' => $gpsVisibility,
            'onboardingCompleted' => $onboardingCompleted,
            'displayMode' => $displayMode,
            'notificationMode' => $notificationMode,
            'defaultTab' => $defaultTab,
            'defaultCollectionView' => $defaultCollectionView,
            'notificationOnboardingCompleted' => $notificationOnboardingCompleted,
            'updatedExistingCount' => $updatedExisting,
        ];
    }

    /**
     * Benachrichtigt alle anderen Spieler mit `notificationMode = 'instant'` ueber einen neuen Fund.
     *
     * @param array<string, mixed> $catch
     */
    private function notifyInstantCatch(AuthenticatedUser $finder, array $catch): void
    {
        if ($this->notificationService === null) {
            return;
        }

        $recipients = $this->settings->findUserIdsByNotificationMode('instant');
        if ($recipients === []) {
            return;
        }

        $finderName = trim((string) ($catch['displayName'] ?? ''));
        if ($finderName === '') {
            $finderName = 'Jemand';
        }
        $code = (string) $catch['code'];
        $regionName = (string) $catch['regionName'];
        $originName = isset($catch['originName']) && is_string($catch['originName']) && $catch['originName'] !== ''
            ? $catch['originName']
            : null;
        $label = $originName !== null ? $originName . ' (' . $regionName . ')' : $regionName;

        $data = [
            ['relation' => 'plate', 'object' => 'LicensePlate', 'identifier' => (string) $catch['plateId']],
            ['relation' => 'finder', 'object' => 'User', 'identifier' => $finder->id],
            ['relation' => 'catch', 'object' => 'LicensePlateCatch', 'identifier' => (string) $catch['id']],
        ];

        foreach ($recipients as $recipientId) {
            if ($recipientId === $finder->id) {
                continue;
            }
            try {
                // Opt-in ueber LicensePlateUserSetting.notificationMode (Default: disabled)
                $this->notificationService->create(
                    userId: $recipientId,
                    type: 'license_plate_found',
                    title: $finderName . ' hat ' . $code . ' gesichtet',
                    body: $code . ' – ' . $label,
                    data: $data,
                    respectPreferences: false,
                    dedupeKey: 'license_plate_catch:' . $catch['id'],
                );
            } catch (\Throwable) {
                // Benachrichtigungsfehler duerfen den Fund selbst nicht abbrechen.
            }
        }
    }

    /**
     * Normalisiert GPS-Koordinaten serverseitig gemaess dem konfigurierten `gpsMode`.
     *
     * @return array{latitude: float|null, longitude: float|null, precision: string}
     */
    public static function normalizeGps(string $gpsMode, mixed $rawLat, mixed $rawLng): array
    {
        if ($gpsMode === 'none') {
            return ['latitude' => null, 'longitude' => null, 'precision' => 'none'];
        }

        if ($rawLat === null || $rawLng === null || $rawLat === '' || $rawLng === '') {
            return ['latitude' => null, 'longitude' => null, 'precision' => 'none'];
        }

        if (!is_numeric($rawLat) || !is_numeric($rawLng)) {
            throw new InvalidArgumentException('invalid_coordinates');
        }

        $lat = (float) $rawLat;
        $lng = (float) $rawLng;
        if (!is_finite($lat) || !is_finite($lng) || $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            throw new InvalidArgumentException('invalid_coordinates');
        }

        if ($gpsMode === 'approx') {
            return [
                'latitude' => round($lat, 2),
                'longitude' => round($lng, 2),
                'precision' => 'approx',
            ];
        }

        return [
            'latitude' => round($lat, 6),
            'longitude' => round($lng, 6),
            'precision' => 'exact',
        ];
    }

    public function syncArcadeScore(string $userId): void
    {
        $game = $this->arcadeGames->findBySlug(self::GAME_SLUG);
        if ($game === null) {
            return;
        }

        $total = $this->catches->countForUser($userId);
        $this->arcadeScores->replaceUserGameScore($userId, (string) $game['id'], $total);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, true> $ownerSet
     * @return array<string, mixed>
     */
    private function formatFinder(array $row, AuthenticatedUser $requester, array $ownerSet): array
    {
        $ownerId = (string) $row['userId'];
        $visibility = (string) ($row['gpsVisibility'] ?? self::DEFAULT_GPS_VISIBILITY);
        $canSeeGps = $row['latitude'] !== null
            && $row['longitude'] !== null
            && $row['gpsPrecision'] !== 'none'
            && $this->policy->canViewGps($requester, $ownerId, $visibility, $ownerSet);

        return [
            'catchId' => (string) $row['id'],
            'user' => [
                'id' => $ownerId,
                'displayName' => (string) ($row['displayName'] ?? ''),
                'image' => $row['userImage'] ?? null,
            ],
            'caughtAt' => self::formatCaughtAt((string) $row['caughtAt'], (string) $row['timezone']),
            'timezone' => (string) $row['timezone'],
            'latitude' => $canSeeGps ? (float) $row['latitude'] : null,
            'longitude' => $canSeeGps ? (float) $row['longitude'] : null,
            'gpsPrecision' => $canSeeGps ? (string) $row['gpsPrecision'] : 'none',
            'isOwn' => $ownerId === $requester->id,
        ];
    }

    /**
     * Bewertet einen Suchtreffer: exaktes Kennzeichen immer zuerst (0),
     * dann Präfix im Kennzeichen (1), Teilstring im Kennzeichen (2),
     * Präfix im Regionsnamen (3), Teilstring im Regionsnamen (4),
     * Treffer im historischen Namen (originName, 5), sonst Bundesland-Treffer (6).
     */
    public static function searchRank(
        string $code,
        string $regionName,
        string $subdivision,
        string $query,
        ?string $originName = null,
    ): int {
        $q = mb_strtoupper(trim($query));
        $c = mb_strtoupper(trim($code));
        $r = mb_strtoupper($regionName);
        $o = $originName !== null ? mb_strtoupper($originName) : '';
        $s = mb_strtoupper($subdivision);

        if ($c === $q) {
            return 0;
        }
        if (str_starts_with($c, $q)) {
            return 1;
        }
        if (str_contains($c, $q)) {
            return 2;
        }
        if (str_starts_with($r, $q)) {
            return 3;
        }
        if (str_contains($r, $q)) {
            return 4;
        }
        if ($o !== '' && str_contains($o, $q)) {
            return 5;
        }
        if (str_contains($s, $q)) {
            return 6;
        }
        return 7;
    }

    private static function stripDataUri(string $value): string
    {
        $value = trim($value);
        if (str_starts_with($value, 'data:')) {
            $comma = strpos($value, ',');
            if ($comma !== false) {
                return substr($value, $comma + 1);
            }
        }
        return $value;
    }

    private static function formatCaughtAt(?string $dbUtc, ?string $timezone): ?string
    {
        if ($dbUtc === null || $dbUtc === '') {
            return null;
        }
        $instant = DateTimeValue::fromDatabase($dbUtc);
        if ($instant === null) {
            return null;
        }
        $tz = DateTimeValue::assertTimeZone(DateTimeValue::normalizeTimeZone($timezone));
        return DateTimeValue::formatInstant($instant, $tz);
    }

    private static function formatUtc(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $instant = DateTimeValue::fromDatabase($value);
        if ($instant === null) {
            return null;
        }
        return DateTimeValue::formatInstant($instant, new DateTimeZone('UTC'));
    }
}
