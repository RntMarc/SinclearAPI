<?php

declare(strict_types=1);

namespace Sinclear\Api\Security\Policy;

use Sinclear\Api\Security\Auth\AuthenticatedUser;

final readonly class BowlingPolicy
{
    public function canView(AuthenticatedUser $requester): bool
    {
        return true;
    }

    public function canCreate(AuthenticatedUser $requester): bool
    {
        return true;
    }

    /**
     * Ersteller, alle im Match eingetragenen Beyond-Mitspieler und Admins dürfen bearbeiten.
     *
     * @param list<string> $participantUserIds
     */
    public function canEdit(AuthenticatedUser $requester, ?string $createdByUserId, array $participantUserIds): bool
    {
        if ($requester->isAdmin) {
            return true;
        }
        if ($createdByUserId !== null && $requester->id === $createdByUserId) {
            return true;
        }

        return in_array($requester->id, $participantUserIds, true);
    }

    /**
     * Nur der Ersteller oder ein Admin darf ein Match löschen.
     */
    public function canDelete(AuthenticatedUser $requester, ?string $createdByUserId): bool
    {
        if ($requester->isAdmin) {
            return true;
        }

        return $createdByUserId !== null && $requester->id === $createdByUserId;
    }
}
