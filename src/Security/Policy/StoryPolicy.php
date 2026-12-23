<?php

namespace Sinclear\Api\Security\Policy;

use Sinclear\Api\Security\Auth\AuthenticatedUser;

final readonly class StoryPolicy
{
    public function canCreate(AuthenticatedUser $user): bool
    {
        return true;
    }

    public function canView(AuthenticatedUser $user): bool
    {
        return true;
    }

    public function canMarkViewed(AuthenticatedUser $user): bool
    {
        return true;
    }

    public function canDelete(AuthenticatedUser $user, string $creatorId): bool
    {
        if ($user->isAdmin) {
            return true;
        }

        return $user->id === $creatorId;
    }

    public function canViewViewers(AuthenticatedUser $user, string $creatorId): bool
    {
        if ($user->isAdmin) {
            return true;
        }

        return $user->id === $creatorId;
    }

    /**
     * Every authenticated user may react to a story except its creator.
     */
    public function canReact(AuthenticatedUser $user, string $creatorId): bool
    {
        return $user->id !== $creatorId;
    }

    /**
     * Abgelaufene Reise-Erinnerungen dürfen nur aktuelle Reiseteilnehmer oder
     * Admins abrufen. Aktive Stories und reguläre abgelaufene Stories
     * (Kulanzfrist für Direktabruf/Moderation) bleiben zugänglich.
     */
    public function canAccessStory(
        AuthenticatedUser $user,
        ?string $tripId,
        bool $isExpired,
        bool $isTripParticipant,
    ): bool {
        if ($user->isAdmin) {
            return true;
        }
        if ($isExpired && $tripId !== null) {
            return $isTripParticipant;
        }
        return true;
    }

    /**
     * Eine Story einer Reise als Erinnerung zuzuordnen darf nur der Ersteller
     * (oder ein Admin).
     */
    public function canAttachMemory(AuthenticatedUser $user, string $creatorId): bool
    {
        return $user->isAdmin || $user->id === $creatorId;
    }

    /**
     * Eine Story aus den Erinnerungen einer Reise lösen darf der Ersteller,
     * ein Reiseleiter (`leader`) dieser Reise oder ein Admin.
     */
    public function canDetachMemory(
        AuthenticatedUser $user,
        string $creatorId,
        ?string $tripRole,
    ): bool {
        return $user->isAdmin
            || $user->id === $creatorId
            || $tripRole === TravelPolicy::ROLE_LEADER;
    }
}
