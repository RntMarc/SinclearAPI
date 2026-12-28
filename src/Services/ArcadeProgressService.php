<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use InvalidArgumentException;
use Sinclear\Api\Repository\ArcadeProgressRepository;

final readonly class ArcadeProgressService
{
    public const array BOARD_SIZES = [5, 7, 9];

    public function __construct(
        private ArcadeProgressRepository $repo,
    ) {}

    /**
     * Meldet einen geloesten Free-Play-Level und pflegt die Bestwerte.
     *
     * @return array<string, mixed>
     */
    public function submit(
        string $userId,
        string $gameId,
        int $boardSize,
        int $levelNumber,
        mixed $timeMs,
        mixed $moves,
        mixed $hintsUsed,
    ): array {
        if (!in_array($boardSize, self::BOARD_SIZES, true)) {
            throw new InvalidArgumentException('invalid_board_size');
        }
        if ($levelNumber < 1 || $levelNumber > 1000000) {
            throw new InvalidArgumentException('invalid_level_number');
        }

        $time = self::positiveInt($timeMs, 'invalid_time');
        $movesValue = self::optionalNonNegativeInt($moves);
        $hints = self::nonNegativeInt($hintsUsed);

        $row = $this->repo->upsert(
            $userId,
            $gameId,
            $boardSize,
            $levelNumber,
            $time,
            $movesValue,
            $hints,
        );

        return $this->format($row);
    }

    /** @return list<array<string, mixed>> */
    public function list(string $userId, string $gameId): array
    {
        return array_map($this->format(...), $this->repo->listByGameAndUser($gameId, $userId));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'boardSize' => $row['boardSize'],
            'levelNumber' => $row['levelNumber'],
            'bestTimeMs' => $row['bestTimeMs'],
            'bestMoves' => $row['bestMoves'],
            'hintsUsed' => $row['hintsUsed'],
            'updatedAt' => self::formatTimestamp($row['updatedAt'] ?? null),
        ];
    }

    private static function positiveInt(mixed $value, string $error): int
    {
        if (!is_int($value) || $value <= 0) {
            throw new InvalidArgumentException($error);
        }

        return $value;
    }

    private static function nonNegativeInt(mixed $value): int
    {
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException('invalid_hints');
        }

        return $value;
    }

    private static function optionalNonNegativeInt(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException('invalid_moves');
        }

        return $value;
    }

    private static function formatTimestamp(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
