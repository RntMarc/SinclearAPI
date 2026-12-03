<?php

declare(strict_types=1);

namespace Sinclear\Api\Security\Policy;

use Sinclear\Api\Security\Auth\AuthenticatedUser;

/**
 * Ankuendigungen sind fuer alle eingeloggten Nutzer lesbar; verwaltet werden
 * sie ausschliesslich im Admin-Bereich.
 */
final readonly class AnnouncementPolicy
{
    public function canView(AuthenticatedUser $requester): bool
    {
        return true;
    }

    public function canManage(AuthenticatedUser $requester): bool
    {
        return $requester->isAdmin;
    }
}
