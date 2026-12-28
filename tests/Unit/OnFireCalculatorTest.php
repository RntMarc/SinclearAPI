<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\OnFireCalculator;

final class OnFireCalculatorTest extends TestCase
{
    public function testComputeLevelFollowsThresholds(): void
    {
        $thresholds = OnFireCalculator::DEFAULT_THRESHOLDS;

        self::assertSame(0, OnFireCalculator::computeLevel(0, $thresholds));
        self::assertSame(0, OnFireCalculator::computeLevel(9, $thresholds));
        self::assertSame(1, OnFireCalculator::computeLevel(10, $thresholds));
        self::assertSame(1, OnFireCalculator::computeLevel(13, $thresholds));
        self::assertSame(2, OnFireCalculator::computeLevel(14, $thresholds));
        self::assertSame(5, OnFireCalculator::computeLevel(29, $thresholds));
        self::assertSame(9, OnFireCalculator::computeLevel(64, $thresholds));
        self::assertSame(10, OnFireCalculator::computeLevel(76, $thresholds));
        self::assertSame(10, OnFireCalculator::computeLevel(999, $thresholds));
    }

    public function testComputeNextTarget(): void
    {
        $thresholds = OnFireCalculator::DEFAULT_THRESHOLDS;

        self::assertSame(
            ['nextLevel' => 1, 'nextThreshold' => 10],
            OnFireCalculator::computeNextTarget(0, $thresholds),
        );
        self::assertSame(
            ['nextLevel' => 4, 'nextThreshold' => 23],
            OnFireCalculator::computeNextTarget(3, $thresholds),
        );
        self::assertSame(
            ['nextLevel' => null, 'nextThreshold' => null],
            OnFireCalculator::computeNextTarget(10, $thresholds),
        );
    }

    public function testEndOfNextDayGuaranteesMoreThan24HoursAtLateEvening(): void
    {
        // Monday 23:30 CET (22:30 UTC)
        $nowUtc = new DateTimeImmutable('2026-12-28T22:30:00Z');
        $expires = OnFireCalculator::computeExpiresAt($nowUtc, 'Europe/Berlin', 'end_of_next_day');

        // Tuesday 23:59:59.999 CET = 22:59:59.999 UTC
        self::assertSame('2026-12-29T22:59:59Z', $expires->format('Y-m-d\TH:i:s\Z'));
        self::assertGreaterThan(24 * 3600, $expires->getTimestamp() - $nowUtc->getTimestamp());
    }

    public function testRolling24HoursExpiry(): void
    {
        $nowUtc = new DateTimeImmutable('2026-12-28T22:30:00Z');
        $expires = OnFireCalculator::computeExpiresAt($nowUtc, 'Europe/Berlin', 'rolling_24h');

        self::assertSame('2026-12-29T22:30:00Z', $expires->format('Y-m-d\TH:i:s\Z'));
    }

    public function testResolveStatusUpdatePromotesAndExtendsWithoutDowngrading(): void
    {
        $utc = new DateTimeZone('UTC');
        $monday = new DateTimeImmutable('2026-12-28T12:00:00Z', $utc);
        $update1 = OnFireCalculator::resolveStatusUpdate(
            null,
            3,
            '2026-12-28',
            $monday,
            'Europe/Berlin',
            'end_of_next_day',
        );

        self::assertNotNull($update1);
        self::assertSame(3, $update1['activeLevel']);
        self::assertTrue($update1['levelChanged']);

        // Next day with lower points (level 1): keep level 3 until expiresAt.
        $tuesday = new DateTimeImmutable('2026-12-29T12:00:00Z', $utc);
        $current = [
            'activeLevel' => $update1['activeLevel'],
            'activeFromDay' => $update1['activeFromDay'],
            'expiresAt' => $update1['expiresAt'],
            'levelReachedAt' => $update1['levelReachedAt'],
        ];
        self::assertNull(OnFireCalculator::resolveStatusUpdate(
            $current,
            1,
            '2026-12-29',
            $tuesday,
            'Europe/Berlin',
            'end_of_next_day',
        ));

        // Same day/next day with same level (3): extend expiry, levelChanged = false.
        $sameLevel = OnFireCalculator::resolveStatusUpdate(
            $current,
            3,
            '2026-12-29',
            $tuesday,
            'Europe/Berlin',
            'end_of_next_day',
        );
        self::assertNotNull($sameLevel);
        self::assertSame(3, $sameLevel['activeLevel']);
        self::assertFalse($sameLevel['levelChanged']);
        self::assertGreaterThan($current['expiresAt'], $sameLevel['expiresAt']);

        // Higher level (6): promote and mark levelChanged = true.
        $higher = OnFireCalculator::resolveStatusUpdate(
            $current,
            6,
            '2026-12-29',
            $tuesday,
            'Europe/Berlin',
            'end_of_next_day',
        );
        self::assertNotNull($higher);
        self::assertSame(6, $higher['activeLevel']);
        self::assertTrue($higher['levelChanged']);

        // Expired status resets to the newly earned level (even lower).
        $expired = new DateTimeImmutable('2026-12-31T10:00:00Z', $utc);
        $afterExpiry = OnFireCalculator::resolveStatusUpdate(
            $current,
            2,
            '2026-12-31',
            $expired,
            'Europe/Berlin',
            'end_of_next_day',
        );
        self::assertNotNull($afterExpiry);
        self::assertSame(2, $afterExpiry['activeLevel']);
        self::assertTrue($afterExpiry['levelChanged']);
    }

    public function testValidateThresholdsRejectsInvalidInput(): void
    {
        self::assertSame(
            OnFireCalculator::DEFAULT_THRESHOLDS,
            OnFireCalculator::validateThresholds(OnFireCalculator::DEFAULT_THRESHOLDS),
        );

        foreach ([
            [1, 2, 3], // wrong length
            [10, 10, 12, 13, 14, 15, 16, 17, 18, 19], // not strictly ascending
            [0, 1, 2, 3, 4, 5, 6, 7, 8, 9], // zero
            [1, 2, 3, 4, 5, 6, 7, 8, 9, 'abc'], // non-numeric
        ] as $bad) {
            try {
                OnFireCalculator::validateThresholds($bad);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertSame('invalid_level_thresholds', $e->getMessage());
            }
        }
    }

    public function testValidateRuleUpdateAndConfigUpdate(): void
    {
        $cfg = OnFireCalculator::validateConfigUpdate([
            'enabled' => 'true',
            'minActiveMode' => 'end_of_next_day',
            'defaultTimezone' => 'Europe/Berlin',
            'eventRetentionDays' => '45',
            'levelThresholds' => [10, 14, 18, 23, 29, 36, 44, 53, 64, 76],
        ]);
        self::assertSame(1, $cfg['enabled']);
        self::assertSame(45, $cfg['eventRetentionDays']);

        $rule = OnFireCalculator::validateRuleUpdate([
            'enabled' => true,
            'points' => 2,
            'dailyMaxCount' => 4,
            'scope' => 'per_contact',
            'cooldownSeconds' => 7200,
        ]);
        self::assertSame(1, $rule['enabled']);
        self::assertSame(2, $rule['points']);
        self::assertSame(4, $rule['dailyMaxCount']);
        self::assertSame('per_contact', $rule['scope']);
        self::assertSame(7200, $rule['cooldownSeconds']);
    }
}
