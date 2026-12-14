<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Struktur- und Wertpruefung eines Minecraft-Session-Ingest-Payloads.
 *
 * Die Klasse ist frei von DB-Abhaengigkeiten und damit unit-testbar. Sie
 * normalisiert UUIDs (Kleinbuchstaben mit Bindestrichen) und Zeitstempel
 * (UTC mit Millisekunden).
 */
final readonly class MinecraftSessionValidator
{
    private const string STAT_KEY_PATTERN = '~^[a-z0-9_.-]+:[a-z0-9_./-]+$~';
    private const string SERVER_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';
    private const string NAME_PATTERN = '/^[A-Za-z0-9_.\- ]{1,32}$/';

    private const int MAX_DETAILS = 20;
    private const int MAX_KEY_LENGTH = 100;

    public function __construct(
        private int $maxSessions = 200,
        private int $maxStatsPerSession = 10000,
        private int $futureToleranceSeconds = 300,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *     schemaVersion: int,
     *     serverId: string,
     *     world: string,
     *     sessions: list<array{
     *         sessionId: string,
     *         playerUuid: string,
     *         playerName: string|null,
     *         startedAt: string,
     *         endedAt: string,
     *         durationTicks: int,
     *         stats: list<array{category: string, stat: string, value: int}>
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
        $sessions = $this->validateSessions($payload['sessions'] ?? null, $details);

        if ($details !== []) {
            throw new MinecraftValidationException('validation_failed', $details);
        }

        return [
            'schemaVersion' => 1,
            'serverId' => $serverId,
            'world' => $world,
            'sessions' => $sessions,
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
     *     sessionId: string,
     *     playerUuid: string,
     *     playerName: string|null,
     *     startedAt: string,
     *     endedAt: string,
     *     durationTicks: int,
     *     stats: list<array{category: string, stat: string, value: int}>
     * }>
     */
    private function validateSessions(mixed $value, array &$details): array
    {
        if (!is_array($value)) {
            $this->addDetail($details, 'sessions', 'required');
            return [];
        }

        $count = count($value);
        if ($count < 1) {
            $this->addDetail($details, 'sessions', 'too_few_sessions');
        }
        if ($count > $this->maxSessions) {
            $this->addDetail($details, 'sessions', 'too_many_sessions');
        }

        $seenIds = [];
        $sessions = [];
        foreach ($value as $i => $session) {
            $prefix = 'sessions.' . $i;
            if (!is_array($session)) {
                $this->addDetail($details, $prefix, 'invalid_type');
                continue;
            }

            $sessionId = $this->normalizeUuid($session['sessionId'] ?? null);
            if ($sessionId === null) {
                $this->addDetail($details, $prefix . '.sessionId', 'invalid_uuid');
            } elseif (isset($seenIds[$sessionId])) {
                $this->addDetail($details, $prefix . '.sessionId', 'duplicate_uuid');
            } else {
                $seenIds[$sessionId] = true;
            }

            $playerUuid = $this->normalizeUuid($session['playerUuid'] ?? null);
            if ($playerUuid === null) {
                $this->addDetail($details, $prefix . '.playerUuid', 'invalid_uuid');
            }

            $playerName = $this->validateName($session, $prefix, $details);
            $startedAt = $this->parseTimestamp($session['startedAt'] ?? null, $prefix . '.startedAt', $details);
            $endedAt = $this->parseTimestamp($session['endedAt'] ?? null, $prefix . '.endedAt', $details);
            if ($startedAt !== null && $endedAt !== null && $endedAt < $startedAt) {
                $this->addDetail($details, $prefix . '.endedAt', 'ended_before_started');
            }

            $durationTicks = $session['durationTicks'] ?? null;
            if (!is_int($durationTicks) || $durationTicks < 0) {
                $this->addDetail($details, $prefix . '.durationTicks', 'invalid_duration');
                $durationTicks = 0;
            }

            $stats = $this->validateStats($session['stats'] ?? null, $prefix, $details);

            $sessions[] = [
                'sessionId' => $sessionId ?? '',
                'playerUuid' => $playerUuid ?? '',
                'playerName' => $playerName,
                'startedAt' => $startedAt ?? '',
                'endedAt' => $endedAt ?? '',
                'durationTicks' => $durationTicks,
                'stats' => $stats,
            ];
        }

        return $sessions;
    }

    /**
     * @param array<string, mixed> $session
     * @param list<array{field: string, error: string}> $details
     */
    private function validateName(array $session, string $prefix, array &$details): ?string
    {
        if (!array_key_exists('playerName', $session) || $session['playerName'] === null) {
            return null;
        }

        $name = $session['playerName'];
        if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
            $this->addDetail($details, $prefix . '.playerName', 'invalid_name');
            return null;
        }

        return $name;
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

    /**
     * @param list<array{field: string, error: string}> $details
     * @return list<array{category: string, stat: string, value: int}>
     */
    private function validateStats(mixed $value, string $prefix, array &$details): array
    {
        if (!is_array($value)) {
            $this->addDetail($details, $prefix . '.stats', 'required');
            return [];
        }

        $stats = [];
        $count = 0;
        foreach ($value as $category => $categoryStats) {
            if (!is_string($category) || !$this->isValidKey($category)) {
                $this->addDetail($details, $prefix . '.stats', 'invalid_stat_key');
                continue;
            }
            if (!is_array($categoryStats)) {
                $this->addDetail($details, $prefix . '.stats', 'invalid_stats');
                continue;
            }

            foreach ($categoryStats as $stat => $statValue) {
                if (!is_string($stat) || !$this->isValidKey($stat)) {
                    $this->addDetail($details, $prefix . '.stats', 'invalid_stat_key');
                    continue;
                }
                if (!is_int($statValue) || $statValue < 0) {
                    $this->addDetail($details, $prefix . '.stats', 'invalid_stat_value');
                    continue;
                }
                if ($count >= $this->maxStatsPerSession) {
                    $this->addDetail($details, $prefix . '.stats', 'too_many_stats');
                    break 2;
                }

                $stats[] = ['category' => $category, 'stat' => $stat, 'value' => $statValue];
                $count++;
            }
        }

        return $stats;
    }

    private function isValidKey(string $key): bool
    {
        return strlen($key) <= self::MAX_KEY_LENGTH
            && preg_match(self::STAT_KEY_PATTERN, $key) === 1;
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
