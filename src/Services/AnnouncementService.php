<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sinclear\Api\Repository\AnnouncementRepository;
use Sinclear\Api\Services\Announcement\AnnouncementInput;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Ankuendigungen der Administration fuer das Dashboard.
 *
 * Nur Admins schreiben; alle eingeloggten Nutzer lesen die aktuell gueltigen
 * Meldungen. Die Sichtbarkeit (aktiv + Zeitfenster) filtert bereits die
 * Datenbank, damit abgelaufene Meldungen von selbst verschwinden.
 */
final readonly class AnnouncementService
{
    public function __construct(
        private AnnouncementRepository $repo,
    ) {}

    /** @return list<array<string, mixed>> */
    public function listVisible(): array
    {
        $now = DateTimeValue::toDatabase(new DateTimeImmutable('now', new DateTimeZone('UTC')));

        return array_map($this->format(...), $this->repo->listVisible($now));
    }

    /** @return list<array<string, mixed>> */
    public function listAllForAdmin(): array
    {
        return array_map($this->format(...), $this->repo->listAll());
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input, ?string $createdBy = null): array
    {
        $data = AnnouncementInput::normalize($input);
        AnnouncementInput::assertValidityWindow($data['validFrom'], $data['validUntil']);
        $data['createdBy'] = $createdBy;

        $id = $this->repo->create($data);

        // Inaktive Meldungen werden nie zugestellt. notifiedAt wird deshalb
        // sofort gesetzt, damit eine spaetere Aktivierung keine unerwartete
        // Notification ausloest. Aktive Meldungen bleiben offen und werden
        // vom Cron-Task zugestellt.
        if (empty($data['isActive'])) {
            $this->repo->markNotified($id);
        }

        $announcement = $this->repo->findById($id);
        if ($announcement === null) {
            throw new \RuntimeException('announcement_persist_failed');
        }

        return $this->format($announcement);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $existing = $this->repo->findById($id);
        if ($existing === null) {
            throw new InvalidArgumentException('announcement_not_found');
        }

        $data = AnnouncementInput::normalize($input, true);
        if ($data === []) {
            throw new InvalidArgumentException('no_fields_to_update');
        }

        // Ein entferntes Ziel darf kein Label zuruecklassen.
        if (array_key_exists('linkUrl', $data)
            && $data['linkUrl'] === null
            && !array_key_exists('linkLabel', $data)
        ) {
            $data['linkLabel'] = null;
        }

        $validFrom = array_key_exists('validFrom', $data)
            ? $data['validFrom']
            : self::dbValue($existing['validFrom'] ?? null);
        $validUntil = array_key_exists('validUntil', $data)
            ? $data['validUntil']
            : self::dbValue($existing['validUntil'] ?? null);
        AnnouncementInput::assertValidityWindow($validFrom, $validUntil);

        $this->repo->update($id, $data);

        // Wird eine noch nicht zugestellte Meldung deaktiviert, wird sie
        // dauerhaft als zugestellt markiert. Eine spaetere Reaktivierung loest
        // bewusst keine Notification aus.
        if (array_key_exists('isActive', $data) && !$data['isActive']) {
            $this->repo->markNotified($id);
        }

        $updated = $this->repo->findById($id);
        if ($updated === null) {
            throw new \RuntimeException('announcement_persist_failed');
        }

        return $this->format($updated);
    }

    public function delete(string $id): bool
    {
        return $this->repo->delete($id);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function format(array $row): array
    {
        $validFrom = self::formatTimestamp($row['validFrom'] ?? null);
        $validUntil = self::formatTimestamp($row['validUntil'] ?? null);

        return [
            'id' => $row['id'],
            'title' => $row['title'],
            'text' => $row['text'],
            'severity' => $row['severity'],
            'linkUrl' => $row['linkUrl'] ?? null,
            'linkLabel' => $row['linkLabel'] ?? null,
            'isActive' => (bool) ($row['isActive'] ?? false),
            'validFrom' => $validFrom,
            'validUntil' => $validUntil,
            'state' => self::state($row, $validFrom, $validUntil),
            'createdAt' => self::formatTimestamp($row['createdAt'] ?? null),
            'updatedAt' => self::formatTimestamp($row['updatedAt'] ?? null),
            'notifiedAt' => self::formatTimestamp($row['notifiedAt'] ?? null),
        ];
    }

    private static function state(array $row, ?string $validFrom, ?string $validUntil): string
    {
        if (!($row['isActive'] ?? false)) {
            return 'inactive';
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($validFrom !== null && DateTimeValue::parseInstant($validFrom) > $now) {
            return 'scheduled';
        }
        if ($validUntil !== null && DateTimeValue::parseInstant($validUntil) <= $now) {
            return 'expired';
        }

        return 'active';
    }

    private static function dbValue(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function formatTimestamp(mixed $value): ?string
    {
        $instant = DateTimeValue::fromDatabase(is_string($value) ? $value : null);
        if ($instant === null) {
            return null;
        }

        return DateTimeValue::formatInstant($instant, new DateTimeZone('UTC'));
    }
}
