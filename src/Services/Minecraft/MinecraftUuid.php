<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

/**
 * Normalisierung von Minecraft-UUIDs (Kleinbuchstaben, mit Bindestrichen).
 */
final class MinecraftUuid
{
    public static function normalize(mixed $value): ?string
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
}
