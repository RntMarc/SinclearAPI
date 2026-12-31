<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\BowlingPolicy;
use Sinclear\Api\Services\Bowling\BowlingScoreCalculator;

final class BowlingScoreCalculatorTest extends TestCase
{
    private BowlingScoreCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new BowlingScoreCalculator();
    }

    public function testPerfectGame(): void
    {
        $frames = array_fill(0, 9, ['rolls' => ['X'], 'splits' => []]);
        $frames[] = ['rolls' => ['X', 'X', 'X'], 'splits' => []];

        $result = $this->calculator->calculateFrames($frames);

        self::assertSame(300, $result['totalScore']);
        self::assertSame(12, $result['strikes']);
        self::assertSame(0, $result['spares']);
        self::assertSame(30, $result['frames'][0]['score']);
        self::assertSame(300, $result['frames'][9]['score']);
    }

    public function testDutch200AndSymbolNormalization(): void
    {
        $frames = [
            ['rolls' => ['X'], 'splits' => []],
            ['rolls' => ['9', '/'], 'splits' => []],
            ['rolls' => ['X'], 'splits' => []],
            ['rolls' => ['9', '/'], 'splits' => []],
            ['rolls' => ['X'], 'splits' => []],
            ['rolls' => ['9', '/'], 'splits' => []],
            ['rolls' => ['X'], 'splits' => []],
            ['rolls' => ['9', '/'], 'splits' => []],
            ['rolls' => ['X'], 'splits' => []],
            ['rolls' => ['9', '/', 'X'], 'splits' => []],
        ];

        $result = $this->calculator->calculateFrames($frames);

        self::assertSame(200, $result['totalScore']);
        self::assertSame(6, $result['strikes']);
        self::assertSame(5, $result['spares']);
    }

    public function testMixedFoulsGuttersSplitsAndZeroNormalization(): void
    {
        $frames = [
            ['rolls' => ['0', '7'], 'splits' => []],
            ['rolls' => ['F', '8'], 'splits' => []],
            ['rolls' => ['7', '/'], 'splits' => [0]],
            ['rolls' => ['-', '-'], 'splits' => []],
            ['rolls' => ['X'], 'splits' => []],
            ['rolls' => ['6', '2'], 'splits' => []],
            ['rolls' => ['4', '/'], 'splits' => []],
            ['rolls' => ['7', '1'], 'splits' => []],
            ['rolls' => ['9', '/'], 'splits' => []],
            ['rolls' => ['8', '1'], 'splits' => []],
        ];

        $result = $this->calculator->calculateFrames($frames);

        self::assertSame('-', $result['frames'][0]['rolls'][0]);
        self::assertSame(1, $result['fouls']);
        self::assertSame(3, $result['gutters']);
        self::assertSame(1, $result['splits']);
        self::assertSame(1, $result['strikes']);
        self::assertSame(3, $result['spares']);
        self::assertSame(103, $result['totalScore']);
    }

    public function testRejectsInvalidPinsSum(): void
    {
        $frames = array_fill(0, 9, ['rolls' => ['4', '5'], 'splits' => []]);
        $frames[2] = ['rolls' => ['6', '5'], 'splits' => []];
        $frames[] = ['rolls' => ['1', '2'], 'splits' => []];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_frame_pins');
        $this->calculator->calculateFrames($frames);
    }

    public function testRejectsWrongFrameCount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_frame_count');
        $this->calculator->calculateFrames([['rolls' => ['X']]]);
    }

    public function testTenthFrameBonusRules(): void
    {
        $frames = array_fill(0, 9, ['rolls' => ['-', '-'], 'splits' => []]);
        $frames[] = ['rolls' => ['X', '7', '/'], 'splits' => [1]];

        $result = $this->calculator->calculateFrames($frames);

        self::assertSame(20, $result['totalScore']);
        self::assertSame(1, $result['strikes']);
        self::assertSame(1, $result['spares']);
        self::assertSame(1, $result['splits']);
    }

    public function testPolicyPermissions(): void
    {
        $policy = new BowlingPolicy();
        $creator = new AuthenticatedUser(id: 'u1', email: 'a@b.de', isAdmin: false, jti: 'j1');
        $participant = new AuthenticatedUser(id: 'u2', email: 'b@b.de', isAdmin: false, jti: 'j2');
        $stranger = new AuthenticatedUser(id: 'u3', email: 'c@b.de', isAdmin: false, jti: 'j3');
        $admin = new AuthenticatedUser(id: 'u4', email: 'd@b.de', isAdmin: true, jti: 'j4');

        self::assertTrue($policy->canEdit($creator, 'u1', ['u2']));
        self::assertTrue($policy->canEdit($participant, 'u1', ['u2']));
        self::assertFalse($policy->canEdit($stranger, 'u1', ['u2']));
        self::assertTrue($policy->canEdit($admin, 'u1', ['u2']));

        self::assertTrue($policy->canDelete($creator, 'u1'));
        self::assertFalse($policy->canDelete($participant, 'u1'));
        self::assertFalse($policy->canDelete($stranger, 'u1'));
        self::assertTrue($policy->canDelete($admin, 'u1'));
    }
}
