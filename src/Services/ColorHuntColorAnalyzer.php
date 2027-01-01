<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use InvalidArgumentException;

/**
 * Kuratierte Farbpalette, GD-Thumbnail-Erzeugung, HSV-Farbanalyse und
 * Punkteberechnung für das Arcade-Spiel Color Hunt.
 */
final readonly class ColorHuntColorAnalyzer
{
    public const int THUMB_MAX_DIM = 200;
    public const int THUMB_QUALITY = 75;
    public const int FULL_MAX_DIM = 1080;
    public const int FULL_MAX_BYTES = 350 * 1024;
    public const int LOW_MATCH_THRESHOLD = 20;

    /**
     * Kuratierte Palette mit 10 klar unterscheidbaren Zielfarben.
     *
     * Jeder Eintrag definiert `key`, `name`, `hex` sowie HSV-Zielbereiche:
     * - `hueRanges`: Liste von `[minDeg, maxDeg]` im Bereich `0..360`
     * - `minSat`: Mindest-Sättigung `0..1`
     * - `minVal` / `maxVal`: Helligkeitsbereich `0..1`
     *
     * @var array<string, array{
     *     key: string,
     *     name: string,
     *     hex: string,
     *     hueRanges: list<array{0: float, 1: float}>,
     *     minSat: float,
     *     minVal: float,
     *     maxVal: float
     * }>
     */
    public const array PALETTE = [
        'red' => [
            'key' => 'red',
            'name' => 'Kirschrot',
            'hex' => '#EF4444',
            'hueRanges' => [[0.0, 16.0], [342.0, 360.0]],
            'minSat' => 0.30,
            'minVal' => 0.22,
            'maxVal' => 1.0,
        ],
        'orange' => [
            'key' => 'orange',
            'name' => 'Mandarine',
            'hex' => '#F97316',
            'hueRanges' => [[16.0, 42.0]],
            'minSat' => 0.35,
            'minVal' => 0.35,
            'maxVal' => 1.0,
        ],
        'yellow' => [
            'key' => 'yellow',
            'name' => 'Sonnengelb',
            'hex' => '#EAB308',
            'hueRanges' => [[42.0, 72.0]],
            'minSat' => 0.30,
            'minVal' => 0.38,
            'maxVal' => 1.0,
        ],
        'green' => [
            'key' => 'green',
            'name' => 'Smaragdgrün',
            'hex' => '#22C55E',
            'hueRanges' => [[72.0, 160.0]],
            'minSat' => 0.22,
            'minVal' => 0.18,
            'maxVal' => 1.0,
        ],
        'cyan' => [
            'key' => 'cyan',
            'name' => 'Türkis',
            'hex' => '#06B6D4',
            'hueRanges' => [[160.0, 202.0]],
            'minSat' => 0.24,
            'minVal' => 0.22,
            'maxVal' => 1.0,
        ],
        'blue' => [
            'key' => 'blue',
            'name' => 'Kobaltblau',
            'hex' => '#2563EB',
            'hueRanges' => [[202.0, 250.0]],
            'minSat' => 0.24,
            'minVal' => 0.18,
            'maxVal' => 1.0,
        ],
        'indigo' => [
            'key' => 'indigo',
            'name' => 'Indigo',
            'hex' => '#6366F1',
            'hueRanges' => [[232.0, 272.0]],
            'minSat' => 0.22,
            'minVal' => 0.18,
            'maxVal' => 1.0,
        ],
        'purple' => [
            'key' => 'purple',
            'name' => 'Violett',
            'hex' => '#A855F7',
            'hueRanges' => [[265.0, 305.0]],
            'minSat' => 0.22,
            'minVal' => 0.20,
            'maxVal' => 1.0,
        ],
        'pink' => [
            'key' => 'pink',
            'name' => 'Magenta',
            'hex' => '#EC4899',
            'hueRanges' => [[305.0, 345.0]],
            'minSat' => 0.24,
            'minVal' => 0.25,
            'maxVal' => 1.0,
        ],
        'brown' => [
            'key' => 'brown',
            'name' => 'Kastanienbraun',
            'hex' => '#92400E',
            'hueRanges' => [[10.0, 45.0]],
            'minSat' => 0.24,
            'minVal' => 0.12,
            'maxVal' => 0.58,
        ],
    ];

    /**
     * Liefert die öffentliche Farbpalette für Clients.
     *
     * @return list<array{key: string, name: string, hex: string}>
     */
    public function paletteForApi(): array
    {
        $items = [];
        foreach (self::PALETTE as $entry) {
            $items[] = [
                'key' => $entry['key'],
                'name' => $entry['name'],
                'hex' => $entry['hex'],
            ];
        }

        return $items;
    }

    public function isValidColorKey(string $key): bool
    {
        return isset(self::PALETTE[$key]);
    }

    /**
     * @return array{key: string, name: string, hex: string}|null
     */
    public function getColorMeta(string $key): ?array
    {
        if (!isset(self::PALETTE[$key])) {
            return null;
        }
        $c = self::PALETTE[$key];

        return [
            'key' => $c['key'],
            'name' => $c['name'],
            'hex' => $c['hex'],
        ];
    }

    /**
     * Wählt zufällig eine Farbe aus der Palette, bevorzugt noch nicht vergebene.
     *
     * @param list<string> $excludedKeys
     */
    public function pickRandomColorKey(array $excludedKeys = []): string
    {
        $all = array_keys(self::PALETTE);
        $available = array_values(array_diff($all, $excludedKeys));
        $pool = $available !== [] ? $available : $all;

        return $pool[random_int(0, count($pool) - 1)];
    }

    /**
     * Analysiert ein Bild (rohe JPEG/PNG/WebP-Bytes) auf die angegebene Zielfarbe
     * und erzeugt gleichzeitig ein kompaktes 200×200 Thumbnail.
     *
     * @return array{
     *     thumbBytes: string,
     *     thumbMime: string,
     *     colorMatchPercent: int,
     *     points: int
     * }
     */
    public function analyzeAndCreateThumbnail(string $rawImageBytes, string $colorKey): array
    {
        if (!isset(self::PALETTE[$colorKey])) {
            throw new InvalidArgumentException('invalid_color_key');
        }

        if (!function_exists('imagecreatefromstring')) {
            // Fallback ohne GD (z. B. reine CLI-Umgebung ohne GD)
            return [
                'thumbBytes' => $rawImageBytes,
                'thumbMime' => 'image/jpeg',
                'colorMatchPercent' => 50,
                'points' => self::pointsForMatchPercent(50),
            ];
        }

        $src = @imagecreatefromstring($rawImageBytes);
        if ($src === false) {
            throw new InvalidArgumentException('invalid_image_format');
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        $scale = min(1.0, self::THUMB_MAX_DIM / max(1, max($srcW, $srcH)));
        $thumbW = max(1, (int) round($srcW * $scale));
        $thumbH = max(1, (int) round($srcH * $scale));

        $thumb = imagecreatetruecolor($thumbW, $thumbH);
        imagecopyresampled($thumb, $src, 0, 0, 0, 0, $thumbW, $thumbH, $srcW, $srcH);
        imagedestroy($src);

        $matchPercent = $this->computeMatchPercentFromGd($thumb, $colorKey);

        ob_start();
        if (function_exists('imagewebp')) {
            imagewebp($thumb, null, self::THUMB_QUALITY);
            $thumbMime = 'image/webp';
        } else {
            imagejpeg($thumb, null, self::THUMB_QUALITY);
            $thumbMime = 'image/jpeg';
        }
        $thumbBytes = (string) ob_get_clean();
        imagedestroy($thumb);

        return [
            'thumbBytes' => $thumbBytes,
            'thumbMime' => $thumbMime,
            'colorMatchPercent' => $matchPercent,
            'points' => self::pointsForMatchPercent($matchPercent),
        ];
    }

    /**
     * Berechnet den prozentualen Anteil passender Pixel (0..100) auf einem
     * kleinen GD-Image. Beachtet Mitte-Gewichtung (Objekt im Fokus zählt 1.5×).
     */
    private function computeMatchPercentFromGd(\GdImage $img, string $colorKey): int
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $step = max(1, (int) floor(max($w, $h) / 64));

        $matchedWeight = 0.0;
        $totalWeight = 0.0;

        for ($y = 0; $y < $h; $y += $step) {
            $ny = $h > 1 ? ($y / ($h - 1)) * 2.0 - 1.0 : 0.0;
            for ($x = 0; $x < $w; $x += $step) {
                $nx = $w > 1 ? ($x / ($w - 1)) * 2.0 - 1.0 : 0.0;
                $distSq = $nx * $nx + $ny * $ny;
                $weight = $distSq <= 0.45 ? 1.5 : 1.0;

                $rgb = imagecolorat($img, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                $totalWeight += $weight;
                if (self::rgbMatchesColor($r, $g, $b, $colorKey)) {
                    $matchedWeight += $weight;
                }
            }
        }

        if ($totalWeight <= 0.0) {
            return 0;
        }

        return (int) max(0, min(100, round(($matchedWeight / $totalWeight) * 100.0)));
    }

    public static function rgbMatchesColor(int $r, int $g, int $b, string $colorKey): bool
    {
        if (!isset(self::PALETTE[$colorKey])) {
            return false;
        }

        $spec = self::PALETTE[$colorKey];
        [$h, $s, $v] = self::rgbToHsv($r, $g, $b);

        if ($s < $spec['minSat'] || $v < $spec['minVal'] || $v > $spec['maxVal']) {
            return false;
        }

        foreach ($spec['hueRanges'] as [$minHue, $maxHue]) {
            if ($h >= $minHue && $h <= $maxHue) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: float, 1: float, 2: float} [hue 0..360, sat 0..1, val 0..1]
     */
    public static function rgbToHsv(int $r, int $g, int $b): array
    {
        $rf = $r / 255.0;
        $gf = $g / 255.0;
        $bf = $b / 255.0;

        $max = max($rf, $gf, $bf);
        $min = min($rf, $gf, $bf);
        $delta = $max - $min;

        $hue = 0.0;
        if ($delta > 0.00001) {
            if ($max === $rf) {
                $hue = 60.0 * fmod((($gf - $bf) / $delta), 6.0);
            } elseif ($max === $gf) {
                $hue = 60.0 * ((($bf - $rf) / $delta) + 2.0);
            } else {
                $hue = 60.0 * ((($rf - $gf) / $delta) + 4.0);
            }
            if ($hue < 0.0) {
                $hue += 360.0;
            }
        }

        $sat = $max > 0.00001 ? ($delta / $max) : 0.0;

        return [$hue, $sat, $max];
    }

    /**
     * Vergibt 1–10 Punkte je nach erkanntem Farbanteil (Soft-Check: jedes Foto
     * erhält mindestens 1 Punkt; ab ~55 % gibt es volle 10 Punkte, da Objekte
     * in realen Fotos fast immer etwas Hintergrund enthalten).
     */
    public static function pointsForMatchPercent(int $matchPercent): int
    {
        $clamped = max(0, min(100, $matchPercent));
        if ($clamped >= 55) {
            return 10;
        }
        if ($clamped >= 45) {
            return 9;
        }
        if ($clamped >= 36) {
            return 8;
        }
        if ($clamped >= 28) {
            return 7;
        }
        if ($clamped >= 22) {
            return 6;
        }
        if ($clamped >= 16) {
            return 5;
        }
        if ($clamped >= 11) {
            return 4;
        }
        if ($clamped >= 7) {
            return 3;
        }
        if ($clamped >= 3) {
            return 2;
        }

        return 1;
    }

    /**
     * Berechnet die Gesamtpunkte eines Spielers:
     * Summe der Slot-Punkte + 5 Punkte pro vollständiger Reihe/Spalte/Diagonale
     * + 20 Punkte bei komplettem Board.
     *
     * @param array<int, int> $slotPointsMap Map `slotIndex => points`
     * @return array{slotSum: int, completedLines: int, lineBonus: int, fullBoardBonus: int, totalPoints: int}
     */
    public static function calculateBoardScore(int $gridSize, array $slotPointsMap): array
    {
        $totalSlots = $gridSize * $gridSize;
        $slotSum = 0;
        $filled = [];
        foreach ($slotPointsMap as $idx => $pts) {
            if ($idx >= 0 && $idx < $totalSlots) {
                $filled[$idx] = true;
                $slotSum += max(0, $pts);
            }
        }

        $completedLines = 0;

        // Reihen
        for ($row = 0; $row < $gridSize; $row++) {
            $ok = true;
            for ($col = 0; $col < $gridSize; $col++) {
                if (!isset($filled[$row * $gridSize + $col])) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $completedLines++;
            }
        }

        // Spalten
        for ($col = 0; $col < $gridSize; $col++) {
            $ok = true;
            for ($row = 0; $row < $gridSize; $row++) {
                if (!isset($filled[$row * $gridSize + $col])) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $completedLines++;
            }
        }

        // Hauptdiagonale
        $diag1 = true;
        $diag2 = true;
        for ($i = 0; $i < $gridSize; $i++) {
            if (!isset($filled[$i * $gridSize + $i])) {
                $diag1 = false;
            }
            if (!isset($filled[$i * $gridSize + ($gridSize - 1 - $i)])) {
                $diag2 = false;
            }
        }
        if ($diag1) {
            $completedLines++;
        }
        if ($diag2) {
            $completedLines++;
        }

        $lineBonus = $completedLines * 5;
        $fullBoardBonus = count($filled) === $totalSlots ? 20 : 0;

        return [
            'slotSum' => $slotSum,
            'completedLines' => $completedLines,
            'lineBonus' => $lineBonus,
            'fullBoardBonus' => $fullBoardBonus,
            'totalPoints' => $slotSum + $lineBonus + $fullBoardBonus,
        ];
    }
}
