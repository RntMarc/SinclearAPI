<?php

declare(strict_types=1);

namespace Sinclear\Api\Security\Policy;

/**
 * Autorisierung fuer die Minecraft-Chat-Bridge-Endpoints.
 *
 * Die Endpoints arbeiten nicht mit einem Beyond-User-JWT, sondern mit dem
 * Shared Secret `MINECRAFT_CHAT_KEY`, das bereits in der
 * {@see \Sinclear\Api\Middleware\MinecraftChatMiddleware} geprueft wird. Diese
 * Policy ist die Defense-in-Depth-Schicht im Controller.
 */
final readonly class MinecraftChatPolicy
{
    public function canAccess(bool $authenticated): bool
    {
        return $authenticated;
    }
}
