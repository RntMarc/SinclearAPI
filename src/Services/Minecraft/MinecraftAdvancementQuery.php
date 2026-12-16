<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use InvalidArgumentException;

/**
 * Validierte Query-Parameter der Minecraft-Advancement-Lese-Endpoints.
 */
final readonly class MinecraftAdvancementQuery
{
    public const int MAX_LIMIT = 500;

    private const string SERVER_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';

    private function __construct(
        public ?string $serverId,
        public ?string $world,
        public ?int $limit,
    ) {}

    /**
     * @param array<string, mixed> $params
     *
     * @throws InvalidArgumentException bei ungueltigen Parametern (Fehlercode als Message)
     */
    public static function fromQueryParams(array $params): self
    {
        $serverId = null;
        if (array_key_exists('serverId', $params)) {
            $value = $params['serverId'];
            if (!is_string($value) && !is_int($value)) {
                throw new InvalidArgumentException('invalid_server_id');
            }
            $value = trim((string) $value);
            if ($value !== '') {
                if (preg_match(self::SERVER_PATTERN, $value) !== 1) {
                    throw new InvalidArgumentException('invalid_server_id');
                }
                $serverId = $value;
            }
        }

        $world = null;
        if (array_key_exists('world', $params)) {
            $value = $params['world'];
            if (!is_string($value) && !is_int($value)) {
                throw new InvalidArgumentException('invalid_world');
            }
            $value = trim((string) $value);
            if ($value !== '') {
                if (preg_match(self::SERVER_PATTERN, $value) !== 1) {
                    throw new InvalidArgumentException('invalid_world');
                }
                $world = $value;
            }
        }

        $limit = null;
        if (array_key_exists('limit', $params)) {
            $value = $params['limit'];
            if (!is_string($value) && !is_int($value)) {
                throw new InvalidArgumentException('invalid_limit');
            }
            $value = trim((string) $value);
            if ($value !== '') {
                if (preg_match('/^[0-9]+$/', $value) !== 1) {
                    throw new InvalidArgumentException('invalid_limit');
                }
                $limit = (int) $value;
                if ($limit < 1 || $limit > self::MAX_LIMIT) {
                    throw new InvalidArgumentException('invalid_limit');
                }
            }
        }

        return new self($serverId, $world, $limit);
    }
}
