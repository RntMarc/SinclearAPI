<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\LicensePlatePolicy;
use Sinclear\Api\Services\LicensePlateService;
use Sinclear\Api\Services\ModerationRequestService;
use Sinclear\Api\Repository\CloseFriendRepository;

final class LicensePlateLogicTest extends TestCase
{
    public function testNormalizeGpsNoneDropsCoordinates(): void
    {
        $result = LicensePlateService::normalizeGps('none', 52.520008, 13.404954);
        self::assertSame(['latitude' => null, 'longitude' => null, 'precision' => 'none'], $result);
    }

    public function testNormalizeGpsMissingCoordinatesFallsBackToNone(): void
    {
        $result = LicensePlateService::normalizeGps('approx', null, 13.404954);
        self::assertSame(['latitude' => null, 'longitude' => null, 'precision' => 'none'], $result);
    }

    public function testNormalizeGpsApproxRoundsToTwoDecimals(): void
    {
        $result = LicensePlateService::normalizeGps('approx', 52.52437, 13.41053);
        self::assertSame(['latitude' => 52.52, 'longitude' => 13.41, 'precision' => 'approx'], $result);
    }

    public function testNormalizeGpsExactPreservesSixDecimals(): void
    {
        $result = LicensePlateService::normalizeGps('exact', 52.5243718, 13.4105312);
        self::assertSame(['latitude' => 52.524372, 'longitude' => 13.410531, 'precision' => 'exact'], $result);
    }

    public function testNormalizeGpsRejectsOutOfRangeCoordinates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_coordinates');
        LicensePlateService::normalizeGps('exact', 91.0, 10.0);
    }

    public function testPolicyGpsVisibilityAndDeleteRights(): void
    {
        $closeFriends = (new \ReflectionClass(CloseFriendRepository::class))->newInstanceWithoutConstructor();
        $policy = new LicensePlatePolicy($closeFriends);

        $owner = new AuthenticatedUser(id: 'u-owner', email: 'o@example.com', isAdmin: false, jti: 'j-1');
        $friend = new AuthenticatedUser(id: 'u-friend', email: 'f@example.com', isAdmin: false, jti: 'j-2');
        $stranger = new AuthenticatedUser(id: 'u-stranger', email: 's@example.com', isAdmin: false, jti: 'j-3');
        $admin = new AuthenticatedUser(id: 'u-admin', email: 'a@example.com', isAdmin: true, jti: 'j-4');

        self::assertTrue($policy->canViewGps($owner, 'u-owner', 'private', []));
        self::assertFalse($policy->canViewGps($stranger, 'u-owner', 'private', []));
        self::assertTrue($policy->canViewGps($stranger, 'u-owner', 'all', []));
        self::assertTrue($policy->canViewGps($friend, 'u-owner', 'close_friends', ['u-owner' => true]));
        self::assertFalse($policy->canViewGps($stranger, 'u-owner', 'close_friends', []));

        self::assertTrue($policy->canDeleteCatch($owner, 'u-owner'));
        self::assertTrue($policy->canDeleteCatch($admin, 'u-owner'));
        self::assertFalse($policy->canDeleteCatch($stranger, 'u-owner'));
    }

    public function testModerationIncludesLicensePlateEntry(): void
    {
        self::assertContains('license_plate_entry', ModerationRequestService::VALID_OBJECT_TYPES);
    }

    public function testSearchRankPrioritizesExactCodeOverRegionNames(): void
    {
        self::assertSame(0, LicensePlateService::searchRank('B', 'Berlin', 'Berlin', 'b'));
        self::assertSame(1, LicensePlateService::searchRank('BA', 'Stadt Bamberg', 'Bayern', 'b'));
        self::assertSame(2, LicensePlateService::searchRank('AB', 'Stadt Aschaffenburg', 'Bayern', 'b'));
        self::assertSame(3, LicensePlateService::searchRank('K', 'Brandenburg', 'Brandenburg', 'bra'));
        self::assertSame(4, LicensePlateService::searchRank('K', 'Stadt Köln', 'Nordrhein-Westfalen', 'köln'));
        self::assertSame(6, LicensePlateService::searchRank('K', 'Stadt Köln', 'Nordrhein-Westfalen', 'westfalen'));
        self::assertLessThan(
            LicensePlateService::searchRank('BA', 'Stadt Bamberg', 'Bayern', 'B'),
            LicensePlateService::searchRank('B', 'Berlin', 'Berlin', 'B'),
        );
        self::assertSame(5, LicensePlateService::searchRank('MON', 'Städteregion Aachen', 'Nordrhein-Westfalen', 'monschau', 'Monschau'));
    }

    public function testExtractGermanCodeCandidatesFromOcr(): void
    {
        self::assertSame(['B'], array_slice(LicensePlateService::extractGermanCodeCandidates('B AB 1234'), 0, 1));
        self::assertSame(['MON'], array_slice(LicensePlateService::extractGermanCodeCandidates('MON-XY42'), 0, 1));
        self::assertContains('BA', LicensePlateService::extractGermanCodeCandidates('BAB1234'));
        self::assertContains('B', LicensePlateService::extractGermanCodeCandidates('BAB1234'));
        self::assertSame([], LicensePlateService::extractGermanCodeCandidates('   '));
        self::assertContains('special', LicensePlateService::VALID_CATEGORIES);
    }

    public function testRarityForVehicleCountThresholds(): void
    {
        self::assertSame('unknown', LicensePlateService::rarityForVehicleCount(null));
        self::assertSame('very_rare', LicensePlateService::rarityForVehicleCount(23788));
        self::assertSame('rare', LicensePlateService::rarityForVehicleCount(60000));
        self::assertSame('uncommon', LicensePlateService::rarityForVehicleCount(120000));
        self::assertSame('common', LicensePlateService::rarityForVehicleCount(200000));
        self::assertSame('very_common', LicensePlateService::rarityForVehicleCount(350000));
        self::assertContains('district_first', LicensePlateService::VALID_DISPLAY_MODES);
        self::assertContains('origin_first', LicensePlateService::VALID_DISPLAY_MODES);
        self::assertContains('daily_digest', LicensePlateService::VALID_NOTIFICATION_MODES);
    }
}
