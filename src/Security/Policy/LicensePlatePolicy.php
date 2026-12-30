<?php

declare(strict_types=1);

namespace Sinclear\Api\Security\Policy;

use Sinclear\Api\Repository\CloseFriendRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;

final readonly class LicensePlatePolicy
{
    public function __construct(
        private CloseFriendRepository $closeFriends,
    ) {}

    public function canView(AuthenticatedUser $requester): bool
    {
        return true;
    }

    public function canCreate(AuthenticatedUser $requester): bool
    {
        return true;
    }

    public function canDeleteCatch(AuthenticatedUser $requester, string $ownerUserId): bool
    {
        return $requester->isAdmin || $requester->id === $ownerUserId;
    }

    public function canManageCatalog(AuthenticatedUser $requester): bool
    {
        return $requester->isAdmin;
    }

    /**
     * Prueft, ob der Anfragende die GPS-Koordinaten eines Fundes sehen darf.
     * `close_friends` orientiert sich an der ausgehenden Liste des Besitzers
     * (`CloseFriend { userId = owner, friendId = requester }`).
     */
    public function canViewGps(
        AuthenticatedUser $requester,
        string $ownerUserId,
        string $gpsVisibility,
        ?array $closeFriendOwnerSet = null,
    ): bool {
        if ($requester->id === $ownerUserId) {
            return true;
        }

        return match ($gpsVisibility) {
            'all' => true,
            'close_friends' => $closeFriendOwnerSet !== null
                ? isset($closeFriendOwnerSet[$ownerUserId])
                : $this->closeFriends->isCloseFriend($ownerUserId, $requester->id),
            'private' => false,
            default => false,
        };
    }
}
