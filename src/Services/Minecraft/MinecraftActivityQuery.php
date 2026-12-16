<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use DateTimeZone;
use InvalidArgumentException;

/**
 * Validierte Query-Parameter fuer `GET /minecraft/activity`.
 *
 * Liefert tagesgenaue Spielzeit- und Session-Aggregationen (z. B. fuer eine
 * Aktivitaets-Heatmap und Verlaufsdiagramme), optional gefiltert nach Server,
 * Welt und Spieler in der gewaehlten IANA-Zeitzone.
 */
final readonly class MinecraftActivityQuery
{
    public const int DEFAULT_DAYS = 180;
    public const int MIN_DAYS = 7;
    public const int MAX_DAYS = 365;

    private const string IDENTIFIER_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';

    private function __construct(
        public ?string $serverId,
        public ?string $world,
        public ?string $playerUuid,
        public int $days,
        public string $timezone,
    ) {}

    /**
     * @param array<string, mixed> $params
     *
     * @throws InvalidArgumentException bei ungueltigen Parametern (Fehlercode als Message)
     */
    public static function fromQueryParams(array $params): self
    {
        $serverId = self::identifierParam($params, 'serverId', 'invalid_server_id');
        $world = self::identifierParam($params, 'world', 'invalid_world');

        $playerUuid = null;
        if (array_key_exists('playerUuid', $params)) {
            $raw = $params['playerUuid'];
            if (!is_string($raw)) {
                throw new InvalidArgumentException('invalid_uuid');
            }
            $trimmed = trim($raw);
            if ($trimmed !== '') {
                $normalized = MinecraftUuid::normalize($trimmed);
                if ($normalized === null) {
                    throw new InvalidArgumentException('invalid_uuid');
                }
                $playerUuid = $normalized;
            }
        }

        $days = self::DEFAULT_DAYS;
        if (array_key_exists('days', $params)) {
            $raw = $params['days'];
            if (!is_string($raw) && !is_int($raw)) {
                throw new InvalidArgumentException('invalid_days');
            }
            $trimmed = trim((string) $raw);
            if ($trimmed !== '') {
                if (preg_match('/^[0-9]+$/', $trimmed) !== 1) {
                    throw new InvalidArgumentException('invalid_days');
                }
                $days = (int) $trimmed;
                if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
                    throw new InvalidArgumentException('invalid_days');
                }
            }
        }

        $timezone = 'UTC';
        if (array_key_exists('timezone', $params)) {
            $raw = $params['timezone'];
            if (!is_string($raw)) {
                throw new InvalidArgumentException('invalid_timezone');
            }
            $trimmed = trim($raw);
            if ($trimmed !== '') {
                if (!in_array($trimmed, DateTimeZone::listIdentifiers(), true)) {
                    throw new InvalidArgumentException('invalid_timezone');
                }
                $timezone = $trimmed;
            }
        }

        return new self($serverId, $world, $playerUuid, $days, $timezone);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function identifierParam(array $params, string $key, string $error): ?string
    {
        if (!array_key_exists($key, $params)) {
            return null;
        }
        $value = $params[$key];
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException($error);
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match(self::IDENTIFIER_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException($error);
        }

        return $trimmed;
    }
}
