<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Doomlings\Engine;

/**
 * Pure, DB-free 1st Edition Doomlings scoring engine.
 *
 * Shared by BOTH online matches and the tabletop score calculator so Drop-of-Life
 * bonuses, variable traits, Faith color swaps, and all 15 Final Catastrophes
 * evaluate identically everywhere.
 */
final readonly class DoomlingsScoreCalculator
{
    public const array BASE_COLORS = ['blue', 'green', 'red', 'purple'];
    public const array ALL_COLORS = ['blue', 'green', 'red', 'purple', 'colorless'];

    /**
     * Scores all players in a game (online or tabletop).
     *
     * Each player entry accepts:
     * - `seatIndex`: int
     * - `traitKeys`: list<string> (cardKeys in their trait pile)
     * - `genePool`: int (1..8)
     * - `handCount`: int (>= 0, used by Camouflage)
     * - `faithColorMap`: array{from: string, to: string}|null (optional Faith color transform)
     * - `sentienceColor`: string|null (optional chosen color for Sentience)
     * - `viralColor`: string|null (optional chosen color for Viral)
     * - `deusExBonus`: int (optional drawn card face value for Deus Ex Machina)
     *
     * @param list<array<string, mixed>> $players
     * @param array<string, array<string, mixed>> $catalog Card definitions keyed by cardKey
     * @param string|null $finalCatastropheKey Active 3rd catastrophe cardKey (or Prepper choice)
     * @return list<array<string, mixed>> Score results per player (same order, with placement & isWinner)
     */
    public function scoreAll(
        array $players,
        array $catalog,
        ?string $finalCatastropheKey = null,
    ): array {
        $isAiTakeover = $finalCatastropheKey === 'catastrophe-ai-takeover';

        // Precompute effective colors & counts per player (after optional Faith transform)
        $prepared = [];
        $totalSwarmsAcrossAll = 0;

        foreach ($players as $idx => $p) {
            $traitKeys = array_values(array_map('strval', (array) ($p['traitKeys'] ?? [])));
            $faithMap = is_array($p['faithColorMap'] ?? null) ? $p['faithColorMap'] : null;
            $faithFrom = is_string($faithMap['from'] ?? null) ? strtolower($faithMap['from']) : null;
            $faithTo = is_string($faithMap['to'] ?? null) ? strtolower($faithMap['to']) : null;

            $traits = [];
            $colorCounts = ['blue' => 0, 'green' => 0, 'red' => 0, 'purple' => 0, 'colorless' => 0];
            $kidneyCount = 0;
            $swarmCount = 0;

            foreach ($traitKeys as $key) {
                $def = $catalog[$key] ?? null;
                $colors = is_array($def['colors'] ?? null) ? array_values($def['colors']) : ['colorless'];
                $effectiveColors = [];
                foreach ($colors as $col) {
                    $c = strtolower((string) $col);
                    if ($faithFrom !== null && $faithTo !== null && $c === $faithFrom) {
                        $c = $faithTo;
                    }
                    $effectiveColors[] = $c;
                }
                $effectiveColors = array_values(array_unique($effectiveColors));
                foreach ($effectiveColors as $ec) {
                    if (isset($colorCounts[$ec])) {
                        $colorCounts[$ec]++;
                    }
                }

                $subtypes = is_array($def['subtypes'] ?? null) ? $def['subtypes'] : [];
                $isDominant = in_array('dominant', $subtypes, true);
                $isColorless = in_array('colorless', $effectiveColors, true);
                $pointsRaw = $def['points'] ?? 0;
                $isVariable = $pointsRaw === 'variable';
                $basePoints = $isVariable ? 0 : (int) $pointsRaw;

                // AI Takeover: Each colorless trait is now worth 2. Ignore all colorless trait effects (excluding dominants).
                $effectIgnored = $isAiTakeover && $isColorless && !$isDominant;
                if ($effectIgnored) {
                    $basePoints = 2;
                    $isVariable = false;
                }

                if ($this->isSwarm($key)) {
                    $swarmCount++;
                    $totalSwarmsAcrossAll++;
                }
                if ($this->isKidney($key)) {
                    $kidneyCount++;
                }

                $traits[] = [
                    'cardKey' => $key,
                    'def' => $def,
                    'colors' => $effectiveColors,
                    'subtypes' => $subtypes,
                    'isDominant' => $isDominant,
                    'isColorless' => $isColorless,
                    'isVariable' => $isVariable,
                    'basePoints' => $basePoints,
                    'effectIgnored' => $effectIgnored,
                ];
            }

            $prepared[$idx] = [
                'seatIndex' => (int) ($p['seatIndex'] ?? $idx),
                'genePool' => max(1, min(8, (int) ($p['genePool'] ?? 5))),
                'handCount' => max(0, (int) ($p['handCount'] ?? 0)),
                'traits' => $traits,
                'traitCount' => count($traits),
                'colorCounts' => $colorCounts,
                'kidneyCount' => $kidneyCount,
                'swarmCount' => $swarmCount,
                'sentienceColor' => is_string($p['sentienceColor'] ?? null) ? strtolower($p['sentienceColor']) : null,
                'viralColor' => is_string($p['viralColor'] ?? null) ? strtolower($p['viralColor']) : null,
                'deusExBonus' => (int) ($p['deusExBonus'] ?? 0),
            ];
        }

        // Cross-player metrics: min/max trait count, Viral penalties
        $allTraitCounts = array_map(static fn(array $p): int => $p['traitCount'], $prepared);
        $maxTraits = $allTraitCounts !== [] ? max($allTraitCounts) : 0;
        $minTraits = $allTraitCounts !== [] ? min($allTraitCounts) : 0;

        // Collect active Viral choices from all players
        $viralEffects = [];
        foreach ($prepared as $idx => $p) {
            foreach ($p['traits'] as $t) {
                if ($t['cardKey'] === 'trait-viral' && !$t['effectIgnored']) {
                    $chosen = $p['viralColor'] ?? $this->bestViralColorForOpponents($idx, $prepared);
                    $viralEffects[] = ['ownerIdx' => $idx, 'color' => $chosen];
                }
            }
        }

        $results = [];
        foreach ($prepared as $idx => $p) {
            $faceValueTotal = 0;
            $bonusTotal = 0;
            $breakdown = [];

            $distinctColorsPresent = 0;
            foreach (self::BASE_COLORS as $bc) {
                if ($p['colorCounts'][$bc] > 0) {
                    $distinctColorsPresent++;
                }
            }

            // First pass: resolve face values (including variable traits!)
            $resolvedFaceValues = [];
            foreach ($p['traits'] as $tIdx => $t) {
                $fv = $t['basePoints'];
                if ($t['isVariable'] && !$t['effectIgnored']) {
                    $fv = match (true) {
                        $this->isSwarm($t['cardKey']) => $totalSwarmsAcrossAll,
                        $this->isKidney($t['cardKey']) => $p['kidneyCount'],
                        $t['cardKey'] === 'trait-altruistic',
                        $t['cardKey'] === 'trait-random-fertilization' => $p['genePool'],
                        $t['cardKey'] === 'trait-gratitude' => $distinctColorsPresent,
                        default => 0,
                    };
                }
                $resolvedFaceValues[$tIdx] = $fv;
                $faceValueTotal += $fv;
            }

            // Second pass: Drop of Life bonus points per trait
            foreach ($p['traits'] as $tIdx => $t) {
                $bonus = 0;
                $reason = null;

                if (!$t['effectIgnored']) {
                    $key = $t['cardKey'];
                    switch ($key) {
                        case 'trait-apex-predator':
                            $strictlyMost = true;
                            foreach ($prepared as $otherIdx => $other) {
                                if ($otherIdx !== $idx && $other['traitCount'] >= $p['traitCount']) {
                                    $strictlyMost = false;
                                    break;
                                }
                            }
                            if (count($prepared) > 1 && $strictlyMost) {
                                $bonus = 4;
                                $reason = 'Most traits in pile';
                            }
                            break;

                        case 'trait-branches':
                            $oppGreenPairs = 0;
                            foreach ($prepared as $otherIdx => $other) {
                                if ($otherIdx !== $idx) {
                                    $oppGreenPairs += intdiv($other['colorCounts']['green'], 2);
                                }
                            }
                            $bonus = $oppGreenPairs;
                            break;

                        case 'trait-camouflage':
                            $bonus = $p['handCount'];
                            break;

                        case 'trait-egg-clusters':
                            $bonus = $p['colorCounts']['blue'];
                            break;

                        case 'trait-fortunate':
                            $g = $p['colorCounts']['green'];
                            $isStrictlyHighest = $g > 0
                                && $g > $p['colorCounts']['blue']
                                && $g > $p['colorCounts']['red']
                                && $g > $p['colorCounts']['purple'];
                            if ($isStrictlyHighest) {
                                $bonus = 2;
                            }
                            break;

                        case 'trait-heat-vision':
                            $bonus = $p['colorCounts']['red'];
                            break;

                        case 'trait-immunity':
                            $negCount = 0;
                            foreach ($resolvedFaceValues as $rfv) {
                                if ($rfv < 0) {
                                    $negCount++;
                                }
                            }
                            $bonus = $negCount * 2;
                            break;

                        case 'trait-mindful':
                            $bonus = $p['colorCounts']['colorless'];
                            break;

                        case 'trait-overgrowth':
                            $bonus = $p['colorCounts']['green'];
                            break;

                        case 'trait-pack-behavior':
                            $pairs = 0;
                            foreach (self::BASE_COLORS as $bc) {
                                $pairs += intdiv($p['colorCounts'][$bc], 2);
                            }
                            $bonus = $pairs;
                            break;

                        case 'trait-pollination':
                            $ones = 0;
                            foreach ($resolvedFaceValues as $rfv) {
                                if ($rfv === 1) {
                                    $ones++;
                                }
                            }
                            $bonus = $ones;
                            break;

                        case 'trait-sentience':
                            $chosen = $p['sentienceColor'] ?? $this->mostCommonBaseColor($p['colorCounts']);
                            if ($chosen !== null && isset($p['colorCounts'][$chosen])) {
                                $bonus = $p['colorCounts'][$chosen];
                                $reason = 'Sentience: ' . $chosen;
                            }
                            break;

                        case 'trait-sticky-secretions':
                            $bonus = $p['colorCounts']['purple'];
                            break;

                        case 'trait-symbiosis':
                            $nonZero = [];
                            foreach (self::BASE_COLORS as $bc) {
                                if ($p['colorCounts'][$bc] > 0) {
                                    $nonZero[] = $p['colorCounts'][$bc];
                                }
                            }
                            if (count($nonZero) >= 2) {
                                $bonus = min($nonZero) * 2;
                            }
                            break;

                        case 'trait-tiny':
                            $bonus = -$p['traitCount'];
                            break;
                    }
                }

                $bonusTotal += $bonus;
                $breakdown[] = [
                    'cardKey' => $t['cardKey'],
                    'faceValue' => $resolvedFaceValues[$tIdx],
                    'bonus' => $bonus,
                    'reason' => $reason,
                ];
            }

            // Apply opponent Viral penalties
            foreach ($viralEffects as $ve) {
                if ($ve['ownerIdx'] !== $idx && $ve['color'] !== null && isset($p['colorCounts'][$ve['color']])) {
                    $penalty = -$p['colorCounts'][$ve['color']];
                    $bonusTotal += $penalty;
                    $breakdown[] = [
                        'cardKey' => 'trait-viral',
                        'faceValue' => 0,
                        'bonus' => $penalty,
                        'reason' => 'Viral (' . $ve['color'] . ')',
                    ];
                }
            }

            // Final Catastrophe point modifiers
            $catScore = 0;
            switch ($finalCatastropheKey) {
                case 'catastrophe-grey-goo':
                    if ($p['traitCount'] === $maxTraits && $maxTraits > 0) {
                        $catScore = -5;
                    }
                    break;
                case 'catastrophe-overpopulation':
                    if ($p['traitCount'] === $minTraits) {
                        $catScore = 4;
                    }
                    break;
                case 'catastrophe-ice-age':
                    $catScore = -$p['colorCounts']['red'];
                    break;
                case 'catastrophe-retrovirus':
                    $catScore = -$p['colorCounts']['green'];
                    break;
                case 'catastrophe-solar-flare':
                    $catScore = -$p['colorCounts']['purple'];
                    break;
                case 'catastrophe-super-volcano':
                    $catScore = -$p['colorCounts']['blue'];
                    break;
                case 'catastrophe-the-big-one':
                    $missing = 0;
                    foreach (self::BASE_COLORS as $bc) {
                        if ($p['colorCounts'][$bc] === 0) {
                            $missing++;
                        }
                    }
                    $catScore = -2 * $missing;
                    break;
                case 'catastrophe-deus-ex-machina':
                    $catScore = $p['deusExBonus'];
                    break;
            }

            $total = $faceValueTotal + $bonusTotal + $catScore;
            $dominantColor = $this->mostCommonBaseColor($p['colorCounts']) ?? ($p['colorCounts']['colorless'] > 0 ? 'colorless' : null);

            $results[] = [
                'seatIndex' => $p['seatIndex'],
                'faceValueScore' => $faceValueTotal,
                'bonusScore' => $bonusTotal,
                'catastropheScore' => $catScore,
                'totalScore' => $total,
                'traitCount' => $p['traitCount'],
                'dominantCount' => count(array_filter($p['traits'], static fn(array $t): bool => $t['isDominant'])),
                'dominantColor' => $dominantColor,
                'colorCounts' => $p['colorCounts'],
                'breakdown' => $breakdown,
                'placement' => 1,
                'isWinner' => false,
            ];
        }

        // Assign placements (competition ranking: ties share same placement & winner status in casual play)
        $sortedScores = array_map(static fn(array $r): int => $r['totalScore'], $results);
        rsort($sortedScores);
        $topScore = $sortedScores[0] ?? 0;

        foreach ($results as &$r) {
            $rank = 1;
            foreach ($sortedScores as $sc) {
                if ($sc > $r['totalScore']) {
                    $rank++;
                }
            }
            $r['placement'] = $rank;
            $r['isWinner'] = $results !== [] && $r['totalScore'] === $topScore;
        }
        unset($r);

        return $results;
    }

    private function isSwarm(string $cardKey): bool
    {
        return str_starts_with($cardKey, 'trait-swarm');
    }

    private function isKidney(string $cardKey): bool
    {
        return str_starts_with($cardKey, 'trait-kidney');
    }

    /** @param array<string, int> $colorCounts */
    private function mostCommonBaseColor(array $colorCounts): ?string
    {
        $best = null;
        $bestCount = 0;
        foreach (self::BASE_COLORS as $c) {
            if (($colorCounts[$c] ?? 0) > $bestCount) {
                $bestCount = $colorCounts[$c];
                $best = $c;
            }
        }
        return $best;
    }

    /** @param list<array<string, mixed>> $prepared */
    private function bestViralColorForOpponents(int $ownerIdx, array $prepared): ?string
    {
        $totals = ['blue' => 0, 'green' => 0, 'red' => 0, 'purple' => 0];
        foreach ($prepared as $idx => $p) {
            if ($idx === $ownerIdx) {
                continue;
            }
            foreach (self::BASE_COLORS as $c) {
                $totals[$c] += $p['colorCounts'][$c] ?? 0;
            }
        }
        return $this->mostCommonBaseColor($totals);
    }
}
