<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Struktur- und Wertpruefung eines Minecraft-Advancement-Ingest-Payloads.
 *
 * Der optionale Katalog ersetzt den bisherigen Katalog der Quelle; die
 * Spielerliste synchronisiert die erledigten Advancements (inklusive
 * Abschlusszeitpunkt). Frei von DB-Abhaengigkeiten und damit unit-testbar.
 */
final readonly class MinecraftAdvancementValidator
{
    private const string KEY_PATTERN = '~^[a-z0-9_.-]+:[a-z0-9_./-]+$~';
    private const string SERVER_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';
    private const string NAME_PATTERN = '/^[A-Za-z0-9_.\- ]{1,32}$/';
    private const string HASH_PATTERN = '/^[0-9a-f]{64}$/';

    private const int MAX_DETAILS = 20;
    private const int MAX_KEY_LENGTH = 150;
    private const int MAX_TITLE_LENGTH = 255;
    private const int MAX_DESCRIPTION_LENGTH = 2000;

    public function __construct(
        private int $maxCatalogEntries = 2000,
        private int $maxPlayers = 200,
        private int $maxCompletedPerPlayer = 2000,
        private int $futureToleranceSeconds = 300,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *     schemaVersion: int,
     *     serverId: string,
     *     world: string,
     *     collectedAt: string,
     *     catalogHash: string|null,
     *     catalog: list<array{
     *         key: string,
     *         parent: string|null,
     *         root: string|null,
     *         frame: string,
     *         titleKey: string|null,
     *         title: string,
     *         descriptionKey: string|null,
     *         description: string|null,
     *         icon: string|null,
     *         hidden: bool
     *     }>|null,
     *     players: list<array{
     *         uuid: string,
     *         name: string|null,
     *         dataVersion: int|null,
     *         completed: list<array{key: string, completedAt: string}>
     *     }>
     * }
     *
     * @throws MinecraftValidationException
     */
    public function validate(array $payload): array
    {
        if (($payload['schemaVersion'] ?? null) !== 1) {
            throw new MinecraftValidationException('unsupported_schema_version');
        }

        $details = [];
        $serverId = $this->validateIdentifier($payload['serverId'] ?? null, 'serverId', 'invalid_server_id', $details);
        $world = $this->validateIdentifier($payload['world'] ?? null, 'world', 'invalid_world', $details);
        $collectedAt = $this->parseTimestamp($payload['collectedAt'] ?? null, 'collectedAt', $details);

        $catalogHash = null;
        if (array_key_exists('catalogHash', $payload) && $payload['catalogHash'] !== null) {
            if (is_string($payload['catalogHash'])) {
                $candidate = strtolower(trim($payload['catalogHash']));
                if (preg_match(self::HASH_PATTERN, $candidate) === 1) {
                    $catalogHash = $candidate;
                } else {
                    $this->addDetail($details, 'catalogHash', 'invalid_hash');
                }
            } else {
                $this->addDetail($details, 'catalogHash', 'invalid_hash');
            }
        }

        $catalog = null;
        if (array_key_exists('catalog', $payload) && $payload['catalog'] !== null) {
            $catalog = $this->validateCatalog($payload['catalog'], $details);
        }

        $players = [];
        if (array_key_exists('players', $payload) && $payload['players'] !== null) {
            $players = $this->validatePlayers($payload['players'], $details);
        }

        if (($catalog === null || $catalog === []) && $players === []) {
            $this->addDetail($details, 'players', 'required');
        }

        if ($details !== []) {
            throw new MinecraftValidationException('validation_failed', $details);
        }

        return [
            'schemaVersion' => 1,
            'serverId' => $serverId,
            'world' => $world,
            'collectedAt' => $collectedAt ?? '',
            'catalogHash' => $catalogHash,
            'catalog' => $catalog,
            'players' => $players,
        ];
    }

    /**
     * @param list<array{field: string, error: string}> $details
     */
    private function validateIdentifier(mixed $value, string $field, string $error, array &$details): string
    {
        if (is_string($value) && preg_match(self::SERVER_PATTERN, $value) === 1) {
            return $value;
        }

        $this->addDetail($details, $field, $error);
        return '';
    }

    /**
     * @param list<array{field: string, error: string}> $details
     * @return list<array{
     *     key: string,
     *     parent: string|null,
     *     root: string|null,
     *     frame: string,
     *     titleKey: string|null,
     *     title: string,
     *     descriptionKey: string|null,
     *     description: string|null,
     *     icon: string|null,
     *     hidden: bool
     * }>
     */
    private function validateCatalog(mixed $value, array &$details): array
    {
        if (!is_array($value)) {
            $this->addDetail($details, 'catalog', 'invalid_type');
            return [];
        }
        if (count($value) > $this->maxCatalogEntries) {
            $this->addDetail($details, 'catalog', 'too_many_entries');
        }

        $seen = [];
        $catalog = [];
        foreach ($value as $i => $entry) {
            $prefix = 'catalog.' . $i;
            if (!is_array($entry)) {
                $this->addDetail($details, $prefix, 'invalid_type');
                continue;
            }

            $key = $this->validateAdvancementKey($entry['key'] ?? null, $prefix . '.key', $details);
            if ($key !== null) {
                if (isset($seen[$key])) {
                    $this->addDetail($details, $prefix . '.key', 'duplicate_key');
                }
                $seen[$key] = true;
            }

            $parent = $this->optionalKey($entry, 'parent', $prefix, $details);
            $root = $this->optionalKey($entry, 'root', $prefix, $details);
            $icon = $this->optionalString($entry, 'icon', $prefix, 150, $details);

            $frame = $entry['frame'] ?? 'task';
            if (!is_string($frame) || !in_array($frame, ['task', 'goal', 'challenge'], true)) {
                $this->addDetail($details, $prefix . '.frame', 'invalid_frame');
                $frame = 'task';
            }

            $title = $this->requiredString($entry, 'title', $prefix, self::MAX_TITLE_LENGTH, $details);
            $description = $this->optionalString($entry, 'description', $prefix, self::MAX_DESCRIPTION_LENGTH, $details);
            $titleKey = $this->optionalString($entry, 'titleKey', $prefix, 255, $details);
            $descriptionKey = $this->optionalString($entry, 'descriptionKey', $prefix, 255, $details);

            $hidden = false;
            if (array_key_exists('hidden', $entry) && $entry['hidden'] !== null) {
                if (!is_bool($entry['hidden'])) {
                    $this->addDetail($details, $prefix . '.hidden', 'invalid_type');
                } else {
                    $hidden = $entry['hidden'];
                }
            }

            $catalog[] = [
                'key' => $key ?? '',
                'parent' => $parent,
                'root' => $root,
                'frame' => $frame,
                'titleKey' => $titleKey,
                'title' => $title,
                'descriptionKey' => $descriptionKey,
                'description' => $description,
                'icon' => $icon,
                'hidden' => $hidden,
            ];
        }

        return $catalog;
    }

    /**
     * @param list<array{field: string, error: string}> $details
     * @return list<array{
     *     uuid: string,
     *     name: string|null,
     *     dataVersion: int|null,
     *     completed: list<array{key: string, completedAt: string}>
     * }>
     */
    private function validatePlayers(mixed $value, array &$details): array
    {
        if (!is_array($value)) {
            $this->addDetail($details, 'players', 'invalid_type');
            return [];
        }
        if (count($value) > $this->maxPlayers) {
            $this->addDetail($details, 'players', 'too_many_players');
        }

        $seenUuids = [];
        $players = [];
        foreach ($value as $i => $player) {
            $prefix = 'players.' . $i;
            if (!is_array($player)) {
                $this->addDetail($details, $prefix, 'invalid_type');
                continue;
            }

            $uuid = $this->normalizeUuid($player['uuid'] ?? null);
            if ($uuid === null) {
                $this->addDetail($details, $prefix . '.uuid', 'invalid_uuid');
            } elseif (isset($seenUuids[$uuid])) {
                $this->addDetail($details, $prefix . '.uuid', 'duplicate_uuid');
            } else {
                $seenUuids[$uuid] = true;
            }

            $name = null;
            if (array_key_exists('name', $player) && $player['name'] !== null) {
                if (!is_string($player['name']) || preg_match(self::NAME_PATTERN, $player['name']) !== 1) {
                    $this->addDetail($details, $prefix . '.name', 'invalid_name');
                } else {
                    $name = $player['name'];
                }
            }

            $dataVersion = null;
            if (array_key_exists('dataVersion', $player) && $player['dataVersion'] !== null) {
                if (!is_int($player['dataVersion'])) {
                    $this->addDetail($details, $prefix . '.dataVersion', 'invalid_type');
                } else {
                    $dataVersion = $player['dataVersion'];
                }
            }

            $completed = $this->validateCompleted($player['completed'] ?? [], $prefix, $details);

            $players[] = [
                'uuid' => $uuid ?? '',
                'name' => $name,
                'dataVersion' => $dataVersion,
                'completed' => $completed,
            ];
        }

        return $players;
    }

    /**
     * @param list<array{field: string, error: string}> $details
     * @return list<array{key: string, completedAt: string}>
     */
    private function validateCompleted(mixed $value, string $prefix, array &$details): array
    {
        if (!is_array($value)) {
            $this->addDetail($details, $prefix . '.completed', 'invalid_type');
            return [];
        }
        if (count($value) > $this->maxCompletedPerPlayer) {
            $this->addDetail($details, $prefix . '.completed', 'too_many_entries');
        }

        $seen = [];
        $completed = [];
        foreach ($value as $i => $item) {
            $itemPrefix = $prefix . '.completed.' . $i;
            if (!is_array($item)) {
                $this->addDetail($details, $itemPrefix, 'invalid_type');
                continue;
            }

            $key = $this->validateAdvancementKey($item['key'] ?? null, $itemPrefix . '.key', $details);
            if ($key !== null) {
                if (isset($seen[$key])) {
                    $this->addDetail($details, $itemPrefix . '.key', 'duplicate_key');
                }
                $seen[$key] = true;
            }
            $completedAt = $this->parseTimestamp($item['completedAt'] ?? null, $itemPrefix . '.completedAt', $details);

            $completed[] = [
                'key' => $key ?? '',
                'completedAt' => $completedAt ?? '',
            ];
        }

        return $completed;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<array{field: string, error: string}> $details
     */
    private function optionalKey(array $entry, string $field, string $prefix, array &$details): ?string
    {
        if (!array_key_exists($field, $entry) || $entry[$field] === null) {
            return null;
        }
        return $this->validateAdvancementKey($entry[$field], $prefix . '.' . $field, $details);
    }

    /**
     * @param list<array{field: string, error: string}> $details
     */
    private function validateAdvancementKey(mixed $value, string $field, array &$details): ?string
    {
        if (!is_string($value) || strlen($value) > self::MAX_KEY_LENGTH
            || preg_match(self::KEY_PATTERN, $value) !== 1
        ) {
            $this->addDetail($details, $field, 'invalid_key');
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<array{field: string, error: string}> $details
     */
    private function requiredString(array $entry, string $field, string $prefix, int $maxLength, array &$details): string
    {
        $value = $entry[$field] ?? null;
        if (!is_string($value) || $value === '' || strlen($value) > $maxLength) {
            $this->addDetail($details, $prefix . '.' . $field, 'invalid_text');
            return '';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<array{field: string, error: string}> $details
     */
    private function optionalString(
        array $entry,
        string $field,
        string $prefix,
        int $maxLength,
        array &$details,
    ): ?string {
        if (!array_key_exists($field, $entry) || $entry[$field] === null) {
            return null;
        }
        $value = $entry[$field];
        if (!is_string($value) || strlen($value) > $maxLength) {
            $this->addDetail($details, $prefix . '.' . $field, 'invalid_text');
            return null;
        }

        return $value;
    }

    /**
     * @param list<array{field: string, error: string}> $details
     */
    private function parseTimestamp(mixed $value, string $field, array &$details): ?string
    {
        if (!is_string($value)) {
            $this->addDetail($details, $field, 'invalid_timestamp');
            return null;
        }

        try {
            $instant = DateTimeValue::parseInstant($value);
        } catch (InvalidArgumentException) {
            $this->addDetail($details, $field, 'invalid_timestamp');
            return null;
        }

        $limit = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify('+' . $this->futureToleranceSeconds . ' seconds');
        if ($instant > $limit) {
            $this->addDetail($details, $field, 'future_timestamp');
            return null;
        }

        return $instant->format('Y-m-d H:i:s.v');
    }

    private function normalizeUuid(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $uuid = strtolower(trim($value));
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) === 1) {
            return $uuid;
        }
        if (preg_match('/^[0-9a-f]{32}$/', $uuid) === 1) {
            return substr($uuid, 0, 8) . '-' . substr($uuid, 8, 4) . '-' . substr($uuid, 12, 4)
                . '-' . substr($uuid, 16, 4) . '-' . substr($uuid, 20, 12);
        }

        return null;
    }

    /**
     * @param list<array{field: string, error: string}> $details
     */
    private function addDetail(array &$details, string $field, string $error): void
    {
        if (count($details) < self::MAX_DETAILS) {
            $details[] = ['field' => $field, 'error' => $error];
        }
    }
}
