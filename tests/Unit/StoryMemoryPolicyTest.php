<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\StoryPolicy;
use Sinclear\Api\Security\Policy\TravelPolicy;

final class StoryMemoryPolicyTest extends TestCase
{
    public function testExpiredMemoryAccessIsRestrictedToParticipantsAndAdmins(): void
    {
        $policy = new StoryPolicy();
        $user = new AuthenticatedUser('u1', 'user@example.com', false, 'jti-1');
        $admin = new AuthenticatedUser('a1', 'admin@example.com', true, 'jti-2');

        // Aktive Story mit tripId bleibt für alle sichtbar
        self::assertTrue($policy->canAccessStory($user, 'trip-1', false, false));

        // Abgelaufene reguläre Story (ohne tripId) bleibt erreichbar
        self::assertTrue($policy->canAccessStory($user, null, true, false));

        // Abgelaufene Reise-Erinnerung: Nicht-Teilnehmer blockiert, Teilnehmer & Admin erlaubt
        self::assertFalse($policy->canAccessStory($user, 'trip-1', true, false));
        self::assertTrue($policy->canAccessStory($user, 'trip-1', true, true));
        self::assertTrue($policy->canAccessStory($admin, 'trip-1', true, false));
    }

    public function testAttachAndDetachMemoryPermissions(): void
    {
        $policy = new StoryPolicy();
        $creator = new AuthenticatedUser('u1', 'u1@example.com', false, 'jti-1');
        $other = new AuthenticatedUser('u2', 'u2@example.com', false, 'jti-2');
        $admin = new AuthenticatedUser('a1', 'admin@example.com', true, 'jti-3');

        self::assertTrue($policy->canAttachMemory($creator, 'u1'));
        self::assertFalse($policy->canAttachMemory($other, 'u1'));
        self::assertTrue($policy->canAttachMemory($admin, 'u1'));

        self::assertTrue($policy->canDetachMemory($creator, 'u1', null));
        self::assertTrue($policy->canDetachMemory($other, 'u1', TravelPolicy::ROLE_LEADER));
        self::assertFalse($policy->canDetachMemory($other, 'u1', TravelPolicy::ROLE_PARTICIPANT));
        self::assertFalse($policy->canDetachMemory($other, 'u1', null));
        self::assertTrue($policy->canDetachMemory($admin, 'u1', null));
    }
}
