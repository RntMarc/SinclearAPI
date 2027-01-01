<?php

declare(strict_types=1);

namespace Sinclear\Api\Security\Policy;

use Sinclear\Api\Security\Auth\AuthenticatedUser;

final readonly class ColorHuntPolicy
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
     * Darf der Nutzer die Runde sehen?
     * - Offene Runden: alle
     * - Solo / Privat: Ersteller, Admins sowie eingeladene/beigetretene Teilnehmer
     */
    public function canViewRound(
        AuthenticatedUser $requester,
        string $mode,
        string $creatorId,
        bool $isParticipantOrInvited,
    ): bool {
        if ($requester->isAdmin || $requester->id === $creatorId) {
            return true;
        }
        if ($mode === 'open') {
            return true;
        }

        return $isParticipantOrInvited;
    }

    public function canManageRound(AuthenticatedUser $requester, string $creatorId): bool
    {
        return $requester->isAdmin || $requester->id === $creatorId;
    }

    /**
     * Anti-Spoiler-Regel: Fremde Fotos sind erst nach Rundenende sichtbar.
     * Eigene Fotos und Admin-Einsicht (z. B. Moderation) sind immer erlaubt.
     */
    public function canViewEntryPhoto(
        AuthenticatedUser $requester,
        string $entryOwnerId,
        bool $roundEnded,
        bool $canViewRound,
    ): bool {
        if ($requester->isAdmin) {
            return true;
        }
        if (!$canViewRound) {
            return false;
        }
        if ($requester->id === $entryOwnerId) {
            return true;
        }

        return $roundEnded;
    }

    public function canDeleteEntry(AuthenticatedUser $requester, string $entryOwnerId): bool
    {
        return $requester->isAdmin || $requester->id === $entryOwnerId;
    }
}
