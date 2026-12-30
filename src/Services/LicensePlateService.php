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
    public const array VALID_CATEGORIES = ['regular', 'altkennzeichen'];

    public const string DEFAULT_GPS_MODE = 'approx';
    public const string DEFAULT_GPS_VISIBILITY = 'all';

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
    ) {}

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
    ): array {
        $countryCode = strtoupper(trim($countryCode));
        if ($countryCode === '' || $this->countries->findByCode($countryCode) === null) {
            throw new InvalidArgumentException('country_not_found');
        }

        if ($category !== null && $category !== '' && !in_array($category, self::VALID_CATEGORIES, true)) {
            throw new InvalidArgumentException('invalid_category');
        }

        $searchTrimmed = $search !== null && trim($search) !== '' ? trim($search) : null;
        $items = $this->catalog->listActiveForUser(
            $countryCode,
            $userId,
            $subdivision !== null && trim($subdivision) !== '' ? trim($subdivision) : null,
            $category !== null && $category !== '' ? $category : null,
            $searchTrimmed,
        );

        if ($searchTrimmed !== null) {
            usort($items, static function (array $a, array $b) use ($searchTrimmed): int {
                $ra = self::searchRank((string) $a['code'], (string) $a['regionName'], (string) $a['subdivision'], $searchTrimmed);
                $rb = self::searchRank((string) $b['code'], (string) $b['regionName'], (string) $b['subdivision'], $searchTrimmed);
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

            return [
                'id' => (string) $row['id'],
                'countryCode' => (string) $row['countryCode'],
                'code' => (string) $row['code'],
                'regionName' => (string) $row['regionName'],
                'subdivision' => (string) $row['subdivision'],
                'category' => (string) $row['category'],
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

        return [
            'plate' => [
                'id' => (string) $plate['id'],
                'countryCode' => (string) $plate['countryCode'],
                'code' => (string) $plate['code'],
                'regionName' => (string) $plate['regionName'],
                'subdivision' => (string) $plate['subdivision'],
                'category' => (string) $plate['category'],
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

        return [
            'id' => (string) $created['id'],
            'plateId' => (string) $created['plateId'],
            'countryCode' => (string) $created['countryCode'],
            'code' => (string) $created['code'],
            'regionName' => (string) $created['regionName'],
            'subdivision' => (string) $created['subdivision'],
            'category' => (string) $created['category'],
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

            return [
                'id' => (string) $row['id'],
                'plateId' => (string) $row['plateId'],
                'countryCode' => (string) $row['countryCode'],
                'code' => (string) $row['code'],
                'regionName' => (string) $row['regionName'],
                'subdivision' => (string) $row['subdivision'],
                'category' => (string) $row['category'],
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

            $pins[] = [
                'catchId' => (string) $row['id'],
                'plateId' => (string) $row['plateId'],
                'countryCode' => (string) $row['countryCode'],
                'code' => (string) $row['code'],
                'regionName' => (string) $row['regionName'],
                'subdivision' => (string) $row['subdivision'],
                'category' => (string) $row['category'],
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

    /** @return array{gpsMode: string, gpsVisibility: string, onboardingCompleted: bool} */
    public function getSettings(string $userId): array
    {
        $existing = $this->settings->findByUser($userId);
        if ($existing !== null) {
            return $existing;
        }

        return [
            'gpsMode' => self::DEFAULT_GPS_MODE,
            'gpsVisibility' => self::DEFAULT_GPS_VISIBILITY,
            'onboardingCompleted' => false,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{gpsMode: string, gpsVisibility: string, onboardingCompleted: bool, updatedExistingCount: int}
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

        $onboardingCompleted = array_key_exists('onboardingCompleted', $input)
            ? (bool) $input['onboardingCompleted']
            : true;

        $this->settings->upsert($userId, $gpsMode, $gpsVisibility, $onboardingCompleted);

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
            'updatedExistingCount' => $updatedExisting,
        ];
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
     * sonst Bundesland-Treffer (5).
     */
    public static function searchRank(string $code, string $regionName, string $subdivision, string $query): int
    {
        $q = mb_strtoupper(trim($query));
        $c = mb_strtoupper(trim($code));
        $r = mb_strtoupper($regionName);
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
        if (str_contains($s, $q)) {
            return 5;
        }
        return 6;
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
