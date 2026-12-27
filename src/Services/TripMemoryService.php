<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use DateTimeImmutable;
use DateTimeZone;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Repository\TravelRelationRepository;
use Sinclear\Api\Repository\TravelTripRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\StoryPolicy;
use Sinclear\Api\Security\Policy\TravelPolicy;
use Sinclear\Api\Support\DateTimeValue;
use ZipArchive;

/**
 * Geschäftslogik für Reise-Erinnerungen (Story-Zuordnung zu aktiven Reisen,
 * Zeitfenster-Prüfung ± 1 Tag in der Reise-Zeitzone sowie ZIP-Export).
 */
final readonly class TripMemoryService
{
    public function __construct(
        private TravelTripRepository $tripRepo,
        private TravelRelationRepository $relationRepo,
        private StoryRepository $storyRepo,
        private TravelPolicy $travelPolicy,
        private StoryPolicy $storyPolicy,
        private ?StoryOverlayService $overlayService = null,
    ) {}

    /**
     * Prüft, ob ein UTC-Zeitpunkt innerhalb des Fensters `[start - 1 Tag, end + 1 Tag]`
     * einer aktiven Reise liegt. Bei ganztägigen Reisen werden zivile Tage in
     * der Reise-Zeitzone (inkl. Sommer-/Winterzeit) verwendet.
     *
     * @param array<string, mixed> $trip
     */
    public static function isTripInWindow(array $trip, DateTimeImmutable $atUtc): bool
    {
        if (($trip['state'] ?? '') !== 'active') {
            return false;
        }

        $atUtc = $atUtc->setTimezone(new DateTimeZone('UTC'));
        $allDay = (int) ($trip['allDay'] ?? 1) === 1;

        if ($allDay) {
            $startDateRaw = isset($trip['startDate']) ? (string) $trip['startDate'] : '';
            $endDateRaw = isset($trip['endDate']) ? (string) $trip['endDate'] : '';
            if ($startDateRaw === '' || $endDateRaw === '') {
                return false;
            }

            $timezone = DateTimeValue::normalizeTimeZone(
                isset($trip['timezone']) ? (string) $trip['timezone'] : null,
            );
            $startDate = DateTimeValue::parseDate($startDateRaw)->modify('-1 day');
            $endDate = DateTimeValue::parseDate($endDateRaw)->modify('+1 day');

            $windowStart = DateTimeValue::fromDatabase(
                DateTimeValue::civilDayStartUtc(DateTimeValue::formatDate($startDate), $timezone),
            );
            $windowEndExclusive = DateTimeValue::fromDatabase(
                DateTimeValue::civilDayEndUtcExclusive(DateTimeValue::formatDate($endDate), $timezone),
            );

            if ($windowStart === null || $windowEndExclusive === null) {
                return false;
            }

            return $atUtc >= $windowStart && $atUtc < $windowEndExclusive;
        }

        $startAt = DateTimeValue::fromDatabase(isset($trip['startAt']) ? (string) $trip['startAt'] : null);
        $endAt = DateTimeValue::fromDatabase(isset($trip['endAt']) ? (string) $trip['endAt'] : null);
        if ($startAt === null || $endAt === null) {
            return false;
        }

        $windowStart = $startAt->modify('-1 day');
        $windowEnd = $endAt->modify('+1 day');

        return $atUtc >= $windowStart && $atUtc <= $windowEnd;
    }

    /**
     * Liefert alle aktiven Reisen des Nutzers, in deren Zeitfenster (± 1 Tag)
     * der angegebene Zeitpunkt fällt.
     *
     * @return list<array<string, mixed>>
     */
    public function listOngoingTripsForUser(AuthenticatedUser $user, ?DateTimeImmutable $atUtc = null): array
    {
        $target = ($atUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'));

        $trips = $this->tripRepo->findActiveByParticipant($user->id);
        $matching = [];

        foreach ($trips as $trip) {
            if (!self::isTripInWindow($trip, $target)) {
                continue;
            }
            $normalized = DateTimeValue::normalizeTimingForOutput($trip);
            $matching[] = [
                'id' => $normalized['id'],
                'name' => $normalized['name'],
                'allDay' => $normalized['allDay'],
                'timezone' => $normalized['timezone'],
                ...($normalized['allDay']
                    ? [
                        'startDate' => $normalized['startDate'] ?? null,
                        'endDate' => $normalized['endDate'] ?? null,
                    ]
                    : [
                        'startAt' => $normalized['startAt'] ?? null,
                        'endAt' => $normalized['endAt'] ?? null,
                    ]),
            ];
        }

        return $matching;
    }

    /**
     * Prüft, ob der Nutzer eine Story zu einer bestimmten Reise zuordnen darf,
     * und liefert die validierte Reise zurück.
     *
     * @return array<string, mixed>
     */
    public function assertCanAttachToTrip(
        AuthenticatedUser $user,
        string $tripId,
        DateTimeImmutable $storyCreatedAtUtc,
    ): array {
        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            throw new \RuntimeException('trip_not_found');
        }

        if (!$this->relationRepo->isParticipant($user->id, $tripId)) {
            throw new \RuntimeException('forbidden');
        }

        if (!self::isTripInWindow($trip, $storyCreatedAtUtc)) {
            throw new \RuntimeException('trip_not_ongoing');
        }

        return $trip;
    }

    /**
     * Liefert alle gespeicherten Erinnerungen einer Reise für Teilnehmer/Admins.
     *
     * @return array{trip: array<string, mixed>, data: list<array<string, mixed>>}
     */
    public function listMemoriesForTrip(string $tripId, AuthenticatedUser $user): array
    {
        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            throw new \RuntimeException('Trip not found');
        }

        $role = $this->relationRepo->getRole($user->id, $tripId);
        $isParticipant = $role !== null;
        if (!$this->travelPolicy->canViewTrip($user, $isParticipant)) {
            throw new \RuntimeException('Not a participant');
        }

        $timezoneName = DateTimeValue::normalizeTimeZone(
            isset($trip['timezone']) ? (string) $trip['timezone'] : null,
        );
        $timezone = DateTimeValue::assertTimeZone($timezoneName);

        $rows = $this->storyRepo->findByTrip($tripId);
        $overlaysByStory = $this->overlayService?->forStories(
            array_values(array_map(static fn (array $r): string => (string) $r['id'], $rows)),
        ) ?? [];
        $items = [];

        foreach ($rows as $row) {
            $createdAtUtc = DateTimeValue::fromDatabase((string) $row['createdAt']);
            $displayDay = $createdAtUtc !== null
                ? $createdAtUtc->setTimezone($timezone)->format('Y-m-d')
                : substr((string) $row['createdAt'], 0, 10);

            $items[] = [
                'id' => $row['id'],
                'tripId' => $row['tripId'],
                'userId' => $row['userId'],
                'user' => [
                    'id' => $row['userId'],
                    'displayName' => $row['userDisplayName'] ?? null,
                    'avatar' => $row['userImage'] ?? null,
                ],
                'image' => $row['image'],
                'caption' => $row['caption'],
                'overlays' => $overlaysByStory[(string) $row['id']] ?? [],
                'createdAt' => self::stripFractionalSeconds((string) $row['createdAt']),
                'expiresAt' => self::stripFractionalSeconds((string) $row['expiresAt']),
                'isExpired' => (bool) ($row['isExpired'] ?? false),
                'displayDay' => $displayDay,
                'canDetach' => $this->storyPolicy->canDetachMemory($user, (string) $row['userId'], $role),
            ];
        }

        return [
            'trip' => [
                'id' => $trip['id'],
                'name' => $trip['name'],
                'timezone' => $timezoneName,
            ],
            'data' => $items,
        ];
    }

    /**
     * Erzeugt eine temporäre ZIP-Datei mit allen (oder den ausgewählten)
     * Erinnerungen einer Reise plus `metadata.json`.
     *
     * Bilder werden einzeln aus der DB geladen, damit der RAM-Verbrauch auch
     * bei vielen Erinnerungen auf Shared Hosting niedrig bleibt.
     *
     * @param list<string>|null $storyIds
     * @return array{path: string, filename: string}
     */
    public function createZipExport(string $tripId, AuthenticatedUser $user, ?array $storyIds = null): array
    {
        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            throw new \RuntimeException('Trip not found');
        }

        $isParticipant = $this->relationRepo->isParticipant($user->id, $tripId);
        if (!$this->travelPolicy->canViewTrip($user, $isParticipant)) {
            throw new \RuntimeException('Not a participant');
        }

        $metaRows = $this->storyRepo->findExportMetaByTrip($tripId, $storyIds);
        if ($metaRows === []) {
            throw new \RuntimeException('No memories selected');
        }

        $timezoneName = DateTimeValue::normalizeTimeZone(
            isset($trip['timezone']) ? (string) $trip['timezone'] : null,
        );
        $timezone = DateTimeValue::assertTimeZone($timezoneName);

        $tmpPath = tempnam(sys_get_temp_dir(), 'sinclear_memories_');
        if ($tmpPath === false) {
            throw new \RuntimeException('Zip creation failed');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);
            throw new \RuntimeException('Zip creation failed');
        }

        $manifestItems = [];

        try {
            foreach ($metaRows as $row) {
                $base64 = $this->storyRepo->findImageForTrip($row['id'], $tripId);
                if ($base64 === null || $base64 === '') {
                    continue;
                }

                $binary = base64_decode($base64, true);
                if ($binary === false || $binary === '') {
                    continue;
                }

                $createdAtUtc = DateTimeValue::fromDatabase($row['createdAt']);
                $ext = self::detectImageExtension($binary);
                $entryName = self::buildEntryFilename(
                    $createdAtUtc,
                    $timezone,
                    $row['displayName'] ?? null,
                    $row['id'],
                    $ext,
                );

                // Bereits dekodierte Bilddaten ohne erneute Kompression ablegen.
                $zip->addFromString($entryName, $binary);
                if (method_exists($zip, 'setCompressionName')) {
                    $zip->setCompressionName($entryName, ZipArchive::CM_STORE);
                }

                $displayDay = $createdAtUtc !== null
                    ? $createdAtUtc->setTimezone($timezone)->format('Y-m-d')
                    : substr($row['createdAt'], 0, 10);

                $manifestItems[] = [
                    'filename' => $entryName,
                    'id' => $row['id'],
                    'author' => $row['displayName'] ?? null,
                    'userId' => $row['userId'],
                    'caption' => $row['caption'],
                    'createdAt' => self::stripFractionalSeconds($row['createdAt']),
                    'displayDay' => $displayDay,
                ];
            }

            if ($manifestItems === []) {
                $zip->close();
                @unlink($tmpPath);
                throw new \RuntimeException('No memories selected');
            }

            $manifest = [
                'tripId' => $trip['id'],
                'tripName' => $trip['name'],
                'timezone' => $timezoneName,
                'exportedAt' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
                'count' => count($manifestItems),
                'items' => $manifestItems,
            ];

            $zip->addFromString(
                'metadata.json',
                (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            );
            $zip->close();
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($tmpPath);
            throw $e;
        }

        $zipFilename = 'erinnerungen-' . self::slugify((string) $trip['name'], 'reise') . '.zip';

        return [
            'path' => $tmpPath,
            'filename' => $zipFilename,
        ];
    }

    public static function buildEntryFilename(
        ?DateTimeImmutable $createdAtUtc,
        DateTimeZone $timezone,
        ?string $authorName,
        string $storyId,
        string $extension,
    ): string {
        $timestamp = $createdAtUtc !== null
            ? $createdAtUtc->setTimezone($timezone)->format('Y-m-d_H-i')
            : '0000-00-00_00-00';
        $authorSlug = self::slugify($authorName ?? '', 'user');
        $shortId = strtolower(substr(preg_replace('/[^a-zA-Z0-9]/', '', $storyId) ?? '', 0, 8));
        if ($shortId === '') {
            $shortId = 'item';
        }
        $safeExt = ltrim(strtolower($extension), '.');
        if (!in_array($safeExt, ['jpg', 'png', 'webp'], true)) {
            $safeExt = 'jpg';
        }

        return sprintf('%s_%s_%s.%s', $timestamp, $authorSlug, $shortId, $safeExt);
    }

    public static function detectImageExtension(string $binary): string
    {
        if (str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }
        if (strlen($binary) >= 12 && substr($binary, 0, 4) === 'RIFF' && substr($binary, 8, 4) === 'WEBP') {
            return 'webp';
        }
        if (str_starts_with($binary, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        return 'jpg';
    }

    public static function slugify(string $value, string $fallback = 'item'): string
    {
        $map = [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
            'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue',
        ];
        $normalized = strtr(trim($value), $map);
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $normalized) ?? '');
        $slug = trim($slug, '-');
        if ($slug === '') {
            return $fallback;
        }
        return substr($slug, 0, 40);
    }

    private static function stripFractionalSeconds(string $datetime): string
    {
        $dot = strpos($datetime, '.');
        return $dot !== false ? substr($datetime, 0, $dot) : $datetime;
    }
}
