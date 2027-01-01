<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\ColorHuntPolicy;
use Sinclear\Api\Services\ColorHuntColorAnalyzer;

final class ColorHuntColorAnalyzerTest extends TestCase
{
    public function testPaletteContainsTenDistinctColors(): void
    {
        $analyzer = new ColorHuntColorAnalyzer();
        $palette = $analyzer->paletteForApi();

        self::assertCount(10, $palette);
        $keys = array_column($palette, 'key');
        self::assertCount(10, array_unique($keys));
        self::assertTrue($analyzer->isValidColorKey('blue'));
        self::assertFalse($analyzer->isValidColorKey('ultraviolet'));
    }

    public function testPickRandomColorPrefersExcludedFreeColors(): void
    {
        $analyzer = new ColorHuntColorAnalyzer();
        $all = array_keys(ColorHuntColorAnalyzer::PALETTE);
        $excluded = array_slice($all, 0, 9);
        $expected = $all[9];

        self::assertSame($expected, $analyzer->pickRandomColorKey($excluded));
    }

    public function testRgbMatchesExpectedPaletteColors(): void
    {
        self::assertTrue(ColorHuntColorAnalyzer::rgbMatchesColor(37, 99, 235, 'blue'));
        self::assertFalse(ColorHuntColorAnalyzer::rgbMatchesColor(239, 68, 68, 'blue'));
        self::assertTrue(ColorHuntColorAnalyzer::rgbMatchesColor(239, 68, 68, 'red'));
        self::assertTrue(ColorHuntColorAnalyzer::rgbMatchesColor(34, 197, 94, 'green'));
        self::assertTrue(ColorHuntColorAnalyzer::rgbMatchesColor(234, 179, 8, 'yellow'));
        // Grau / ungesättigt darf nicht matchen
        self::assertFalse(ColorHuntColorAnalyzer::rgbMatchesColor(128, 128, 128, 'blue'));
    }

    public function testPointsForMatchPercentSoftCheckBounds(): void
    {
        self::assertSame(1, ColorHuntColorAnalyzer::pointsForMatchPercent(0));
        self::assertSame(2, ColorHuntColorAnalyzer::pointsForMatchPercent(5));
        self::assertSame(5, ColorHuntColorAnalyzer::pointsForMatchPercent(18));
        self::assertSame(8, ColorHuntColorAnalyzer::pointsForMatchPercent(40));
        self::assertSame(10, ColorHuntColorAnalyzer::pointsForMatchPercent(55));
        self::assertSame(10, ColorHuntColorAnalyzer::pointsForMatchPercent(100));
    }

    public function testCalculateBoardScoreCountsLinesAndFullBoardBonus(): void
    {
        // 3x3 komplett gefüllt: 9×10 = 90 + 8 Linien (3 Reihen + 3 Spalten + 2 Diag) × 5 = 40 + Full 20 = 150
        $full3 = [];
        for ($i = 0; $i < 9; $i++) {
            $full3[$i] = 10;
        }
        $resFull = ColorHuntColorAnalyzer::calculateBoardScore(3, $full3);
        self::assertSame(90, $resFull['slotSum']);
        self::assertSame(8, $resFull['completedLines']);
        self::assertSame(40, $resFull['lineBonus']);
        self::assertSame(20, $resFull['fullBoardBonus']);
        self::assertSame(150, $resFull['totalPoints']);

        // Eine einzelne Reihe auf 4x4 (Slots 0..3)
        $row = [0 => 8, 1 => 9, 2 => 7, 3 => 10];
        $resRow = ColorHuntColorAnalyzer::calculateBoardScore(4, $row);
        self::assertSame(34, $resRow['slotSum']);
        self::assertSame(1, $resRow['completedLines']);
        self::assertSame(5, $resRow['lineBonus']);
        self::assertSame(0, $resRow['fullBoardBonus']);
        self::assertSame(39, $resRow['totalPoints']);
    }

    public function testPolicyEnforcesAntiSpoilerForOtherUsers(): void
    {
        $policy = new ColorHuntPolicy();
        $alice = new AuthenticatedUser('user-alice', 'alice@example.com', false, 'jti-alice');
        $admin = new AuthenticatedUser('user-admin', 'admin@example.com', true, 'jti-admin');

        // Eigene Fotos sind während laufender Runde erlaubt
        self::assertTrue($policy->canViewEntryPhoto($alice, 'user-alice', false, true));
        // Fremde Fotos während laufender Runde blockiert
        self::assertFalse($policy->canViewEntryPhoto($alice, 'user-bob', false, true));
        // Fremde Fotos nach Rundenende erlaubt
        self::assertTrue($policy->canViewEntryPhoto($alice, 'user-bob', true, true));
        // Admin darf (z. B. Moderation) immer sehen
        self::assertTrue($policy->canViewEntryPhoto($admin, 'user-bob', false, false));
    }
}
