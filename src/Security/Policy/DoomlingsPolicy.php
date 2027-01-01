<?php

declare(strict_types=1);

namespace Sinclear\Api\Security\Policy;

use Sinclear\Api\Security\Auth\AuthenticatedUser;

final readonly class DoomlingsPolicy
{
    public function canView(AuthenticatedUser $user): bool
    {
        return $user->id !== '';
    }

    public function canPlay(AuthenticatedUser $user): bool
    {
        return $user->id !== '';
    }

    public function canManagePack(AuthenticatedUser $user): bool
    {
        return $user->isAdmin;
    }

    public function canEditTabletopMatch(AuthenticatedUser $user, ?string $creatorId, array $participantUserIds): bool
    {
        if ($user->isAdmin) {
            return true;
        }
        if ($creatorId !== null && $creatorId === $user->id) {
            return true;
        }
        return in_array($user->id, $participantUserIds, true);
    }

    public function canDeleteTabletopMatch(AuthenticatedUser $user, ?string $creatorId): bool
    {
        return $user->isAdmin || ($creatorId !== null && $creatorId === $user->id);
    }
}
