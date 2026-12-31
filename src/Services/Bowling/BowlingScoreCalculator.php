<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Bowling;

use InvalidArgumentException;

/**
 * Reine Validierungs- und Berechnungslogik für klassisches 10-Frame-Bowling
 * sowie den Schnell-Modus (nur Endscore 0..300).
 *
 * Kanonisches Frame-Format (exakt 10 Einträge):
 * [
 *   { "rolls": ["X"], "splits": [], "score": 29 },
 *   { "rolls": ["7", "/"], "splits": [0], "score": 49 },
 *   ...
 *   { "rolls": ["X", "9", "/"], "splits": [], "score": 214 }
 * ]
 *
 * Gültige Wurf-Symbole: 'X' (Strike), '/' (Spare), '-' (Gutter/0),
 * 'F' (Foul/0), '1'..'9' (Pins). '0' wird zu '-' normalisiert.
 */
final class BowlingScoreCalculator
{
    public const int FRAME_COUNT = 10;
    public const int MAX_SCORE = 300;
    public const int MAX_HANDICAP = 200;

    /**
     * Validiert und normalisiert einen kompletten 10-Frame-Eintrag.
     *
     * @param list<mixed> $rawFrames
     * @return array{
     *     frames: list<array{rolls: list<string>, splits: list<int>, score: int}>,
     *     totalScore: int,
     *     strikes: int,
     *     spares: int,
     *     fouls: int,
     *     gutters: int,
     *     splits: int
     * }
     */
    public function calculateFrames(array $rawFrames): array
    {
        if (count($rawFrames) !== self::FRAME_COUNT) {
            throw new InvalidArgumentException('invalid_frame_count');
        }

        $normalizedFrames = [];
        $allPins = [];
        $strikes = 0;
        $spares = 0;
        $fouls = 0;
        $gutters = 0;
        $splitsCount = 0;

        for ($i = 0; $i < self::FRAME_COUNT; $i++) {
            $raw = $rawFrames[$i] ?? null;
            if (!is_array($raw)) {
                throw new InvalidArgumentException('invalid_frame_format');
            }

            $rawRolls = $raw['rolls'] ?? null;
            if (!is_array($rawRolls) || $rawRolls === []) {
                throw new InvalidArgumentException('invalid_frame_rolls');
            }

            $rolls = [];
            foreach ($rawRolls as $roll) {
                if (!is_scalar($roll)) {
                    throw new InvalidArgumentException('invalid_roll_symbol');
                }
                $sym = $this->normalizeSymbol((string) $roll);
                if ($sym === null) {
                    throw new InvalidArgumentException('invalid_roll_symbol');
                }
                $rolls[] = $sym;
            }

            $rawSplits = $raw['splits'] ?? [];
            if (!is_array($rawSplits)) {
                throw new InvalidArgumentException('invalid_split_indices');
            }
            $splits = [];
            foreach ($rawSplits as $idx) {
                if (!is_int($idx)) {
                    throw new InvalidArgumentException('invalid_split_indices');
                }
                if (!in_array($idx, $splits, true)) {
                    $splits[] = $idx;
                }
            }
            sort($splits);

            $isTenth = $i === 9;
            $framePins = $isTenth
                ? $this->validateTenthFrame($rolls, $splits)
                : $this->validateRegularFrame($rolls, $splits);

            foreach ($rolls as $sym) {
                if ($sym === 'X') {
                    $strikes++;
                } elseif ($sym === '/') {
                    $spares++;
                } elseif ($sym === 'F') {
                    $fouls++;
                } elseif ($sym === '-') {
                    $gutters++;
                }
            }
            $splitsCount += count($splits);

            $normalizedFrames[] = [
                'rolls' => $rolls,
                'splits' => $splits,
                'pins' => $framePins,
            ];
            foreach ($framePins as $p) {
                $allPins[] = $p;
            }
        }

        // Kumulative Scores berechnen
        $resultFrames = [];
        $running = 0;
        $rollCursor = 0;

        for ($i = 0; $i < self::FRAME_COUNT; $i++) {
            $frame = $normalizedFrames[$i];
            $rolls = $frame['rolls'];
            $pins = $frame['pins'];

            if ($i < 9) {
                if ($rolls[0] === 'X') {
                    $frameScore = 10 + ($allPins[$rollCursor + 1] ?? 0) + ($allPins[$rollCursor + 2] ?? 0);
                    $rollCursor += 1;
                } elseif (count($rolls) >= 2 && $rolls[1] === '/') {
                    $frameScore = 10 + ($allPins[$rollCursor + 2] ?? 0);
                    $rollCursor += 2;
                } else {
                    $frameScore = ($pins[0] ?? 0) + ($pins[1] ?? 0);
                    $rollCursor += count($pins);
                }
            } else {
                $frameScore = array_sum($pins);
                $rollCursor += count($pins);
            }

            $running += $frameScore;
            $resultFrames[] = [
                'rolls' => $rolls,
                'splits' => $frame['splits'],
                'score' => $running,
            ];
        }

        if ($running < 0 || $running > self::MAX_SCORE) {
            throw new InvalidArgumentException('invalid_total_score');
        }

        return [
            'frames' => $resultFrames,
            'totalScore' => $running,
            'strikes' => $strikes,
            'spares' => $spares,
            'fouls' => $fouls,
            'gutters' => $gutters,
            'splits' => $splitsCount,
        ];
    }

    public function validateQuickScore(mixed $value): int
    {
        if (!is_int($value)) {
            throw new InvalidArgumentException('invalid_total_score');
        }
        if ($value < 0 || $value > self::MAX_SCORE) {
            throw new InvalidArgumentException('invalid_total_score');
        }

        return $value;
    }

    public function validateHandicap(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        if (!is_int($value) || $value < 0 || $value > self::MAX_HANDICAP) {
            throw new InvalidArgumentException('invalid_handicap');
        }

        return $value;
    }

    /**
     * @param list<string> $rolls
     * @param list<int> $splits
     * @return list<int>
     */
    private function validateRegularFrame(array $rolls, array $splits): array
    {
        if ($rolls[0] === 'X') {
            if (count($rolls) !== 1 || $splits !== []) {
                throw new InvalidArgumentException('invalid_frame_rolls');
            }
            return [10];
        }

        if ($rolls[0] === '/') {
            throw new InvalidArgumentException('invalid_frame_rolls');
        }

        if (count($rolls) !== 2) {
            throw new InvalidArgumentException('invalid_frame_rolls');
        }

        $first = $this->symbolToPins($rolls[0], null);
        if ($rolls[1] === 'X') {
            throw new InvalidArgumentException('invalid_frame_rolls');
        }
        if ($rolls[1] === '/') {
            $second = 10 - $first;
        } else {
            $second = $this->symbolToPins($rolls[1], $first);
            if ($first + $second >= 10) {
                throw new InvalidArgumentException('invalid_frame_pins');
            }
        }

        foreach ($splits as $idx) {
            // Split nur nach dem ersten Wurf möglich, wenn 2..9 Pins stehen bleiben (also 1..8 umgefallen? bzw. 2..8 Pins umgefallen / mind. 2 stehen)
            if ($idx !== 0 || $first < 1 || $first > 8) {
                throw new InvalidArgumentException('invalid_split_indices');
            }
        }

        return [$first, $second];
    }

    /**
     * @param list<string> $rolls
     * @param list<int> $splits
     * @return list<int>
     */
    private function validateTenthFrame(array $rolls, array $splits): array
    {
        $count = count($rolls);
        if ($count < 2 || $count > 3) {
            throw new InvalidArgumentException('invalid_frame_rolls');
        }

        if ($rolls[0] === '/') {
            throw new InvalidArgumentException('invalid_frame_rolls');
        }

        $pins = [];
        $r0 = $rolls[0];
        $r1 = $rolls[1];

        if ($r0 === 'X') {
            $pins[] = 10;
            if ($r1 === '/') {
                throw new InvalidArgumentException('invalid_frame_rolls');
            }
            if ($r1 === 'X') {
                $pins[] = 10;
                if ($count !== 3) {
                    throw new InvalidArgumentException('invalid_frame_rolls');
                }
                $r2 = $rolls[2];
                if ($r2 === '/') {
                    throw new InvalidArgumentException('invalid_frame_rolls');
                }
                $pins[] = $r2 === 'X' ? 10 : $this->symbolToPins($r2, null);
            } else {
                $p1 = $this->symbolToPins($r1, null);
                $pins[] = $p1;
                if ($count !== 3) {
                    throw new InvalidArgumentException('invalid_frame_rolls');
                }
                $r2 = $rolls[2];
                if ($r2 === 'X') {
                    throw new InvalidArgumentException('invalid_frame_rolls');
                }
                if ($r2 === '/') {
                    $pins[] = 10 - $p1;
                } else {
                    $p2 = $this->symbolToPins($r2, $p1);
                    if ($p1 + $p2 >= 10) {
                        throw new InvalidArgumentException('invalid_frame_pins');
                    }
                    $pins[] = $p2;
                }
            }
        } else {
            $p0 = $this->symbolToPins($r0, null);
            $pins[] = $p0;
            if ($r1 === 'X') {
                throw new InvalidArgumentException('invalid_frame_rolls');
            }
            if ($r1 === '/') {
                $pins[] = 10 - $p0;
                if ($count !== 3) {
                    throw new InvalidArgumentException('invalid_frame_rolls');
                }
                $r2 = $rolls[2];
                if ($r2 === '/') {
                    throw new InvalidArgumentException('invalid_frame_rolls');
                }
                $pins[] = $r2 === 'X' ? 10 : $this->symbolToPins($r2, null);
            } else {
                $p1 = $this->symbolToPins($r1, $p0);
                if ($p0 + $p1 >= 10) {
                    throw new InvalidArgumentException('invalid_frame_pins');
                }
                $pins[] = $p1;
                if ($count !== 2) {
                    throw new InvalidArgumentException('invalid_frame_rolls');
                }
            }
        }

        foreach ($splits as $idx) {
            if ($idx < 0 || $idx >= $count) {
                throw new InvalidArgumentException('invalid_split_indices');
            }
            $sym = $rolls[$idx];
            if ($sym === 'X' || $sym === '/' || $sym === '-' || $sym === 'F') {
                throw new InvalidArgumentException('invalid_split_indices');
            }
            $val = (int) $sym;
            if ($val < 1 || $val > 8) {
                throw new InvalidArgumentException('invalid_split_indices');
            }
            // Split nur auf einem vollen Pin-Rack (Wurf 0 immer; Wurf 1 nur nach Strike; Wurf 2 nur nach X/X oder Spare)
            $isFreshRack = $idx === 0
                || ($idx === 1 && $r0 === 'X')
                || ($idx === 2 && (($r0 === 'X' && $r1 === 'X') || $r1 === '/'));
            if (!$isFreshRack) {
                throw new InvalidArgumentException('invalid_split_indices');
            }
        }

        return $pins;
    }

    private function normalizeSymbol(string $raw): ?string
    {
        $sym = strtoupper(trim($raw));
        return match ($sym) {
            'X' => 'X',
            '/' => '/',
            '-', '0' => '-',
            'F' => 'F',
            '1', '2', '3', '4', '5', '6', '7', '8', '9' => $sym,
            default => null,
        };
    }

    private function symbolToPins(string $sym, ?int $previousPins): int
    {
        if ($sym === '-' || $sym === 'F') {
            return 0;
        }
        if ($sym === 'X') {
            return 10;
        }
        if ($sym === '/') {
            return $previousPins !== null ? 10 - $previousPins : throw new InvalidArgumentException('invalid_frame_rolls');
        }

        return (int) $sym;
    }
}
