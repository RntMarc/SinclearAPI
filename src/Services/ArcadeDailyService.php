<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sinclear\Api\Repository\ArcadeDailyAttemptRepository;
use Sinclear\Api\Repository\ArcadeDailyChallengeRepository;

final readonly class ArcadeDailyService
{
    private const int GENERATOR_VERSION = 1;

    private const int MAX_STATE_BYTES = 65536;

    public function __construct(
        private ArcadeGameService $gameService,
        private ArcadeDailyChallengeRepository $challengeRepo,
        private ArcadeDailyAttemptRepository $attemptRepo,
        private ArcadeScoreService $scoreService,
        private ?OnFireService $onFireService = null,
    ) {}

    /** @return array<string, mixed> */
    public function status(string $userId, string $gameId): array
    {
        $this->requireDailyGame($gameId);

        $today = self::utcToday();
        $attempt = $this->attemptRepo->findByUserAndGameDate($userId, $gameId, $today);

        $data = [
            'date' => $today,
            'status' => $attempt === null
                ? 'available'
                : ($attempt['status'] === 'completed' ? 'completed' : 'in_progress'),
            'startedAt' => null,
            'completedAt' => null,
            'durationMs' => null,
            'serverTime' => self::formatTimestamp(new DateTimeImmutable('now', new DateTimeZone('UTC'))),
        ];

        if ($attempt !== null) {
            $data['startedAt'] = self::formatTimestampValue($attempt['startedAt']);
            $data['completedAt'] = self::formatTimestampValue($attempt['completedAt']);
            $data['durationMs'] = $attempt['durationMs'];
        }

        return $data;
    }

    /**
     * Startet oder setzt den einen Tages-Versuch fort.
     *
     * @return array<string, mixed>
     */
    public function start(string $userId, string $gameId): array
    {
        $game = $this->requireDailyGame($gameId);

        $today = self::utcToday();
        $challenge = $this->challengeRepo->getOrCreate(
            $gameId,
            $today,
            self::generateSeed(),
            self::GENERATOR_VERSION,
        );

        $attempt = $this->attemptRepo->findByUserAndGameDate($userId, $gameId, $today);
        if ($attempt !== null && $attempt['status'] === 'completed') {
            throw new InvalidArgumentException('daily_already_completed');
        }

        if ($attempt === null) {
            $attempt = $this->attemptRepo->create(
                (string) $challenge['id'],
                $userId,
                $gameId,
                $today,
            );
        }

        return [
            'date' => $today,
            'status' => 'in_progress',
            'attemptId' => $attempt['id'],
            'seed' => $challenge['seed'],
            'startedAt' => self::formatTimestampValue($attempt['startedAt']),
            'serverTime' => self::formatTimestamp(new DateTimeImmutable('now', new DateTimeZone('UTC'))),
            'state' => $attempt['state'],
        ];
    }

    /** @return array<string, mixed> */
    public function saveState(string $userId, string $gameId, string $attemptId, mixed $state): array
    {
        $this->requireDailyGame($gameId);
        $attempt = $this->requireOwnedAttempt($userId, $gameId, $attemptId);

        if ($attempt['status'] !== 'in_progress') {
            throw new InvalidArgumentException('daily_not_in_progress');
        }

        if (!is_array($state)) {
            throw new InvalidArgumentException('invalid_state');
        }

        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > self::MAX_STATE_BYTES) {
            throw new InvalidArgumentException('invalid_state');
        }

        $this->attemptRepo->updateState($attempt['id'], $json);

        return [
            'updatedAt' => self::formatTimestamp(new DateTimeImmutable('now', new DateTimeZone('UTC'))),
        ];
    }

    /** @return array<string, mixed> */
    public function complete(string $userId, string $gameId, string $attemptId): array
    {
        $this->requireDailyGame($gameId);
        $attempt = $this->requireOwnedAttempt($userId, $gameId, $attemptId);

        if ($attempt['status'] === 'completed') {
            throw new InvalidArgumentException('daily_already_completed');
        }
        if ($attempt['status'] !== 'in_progress') {
            throw new InvalidArgumentException('daily_not_in_progress');
        }

        if (!self::withinGraceWindow((string) $attempt['challengeDate'])) {
            throw new InvalidArgumentException('daily_expired');
        }

        $startedAt = self::parseTimestamp((string) $attempt['startedAt']);
        $completedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $durationMs = max(0, (int) (($completedAt->getTimestamp() - $startedAt->getTimestamp()) * 1000));

        $this->attemptRepo->markCompleted(
            $attempt['id'],
            $completedAt->format('Y-m-d H:i:s.v'),
            $durationMs,
        );

        $result = $this->scoreService->recordDailyScore(
            $userId,
            $gameId,
            $durationMs,
            ['durationMs' => $durationMs],
            (string) $attempt['challengeDate'],
        );

        $this->onFireService?->record($userId, 'arcade_daily_complete');

        return [
            'date' => (string) $attempt['challengeDate'],
            'durationMs' => $durationMs,
            'score' => $result['score'],
            'rank' => $result['rank'],
            'bestScore' => $result['bestScore'],
            'isPersonalBest' => $result['isPersonalBest'],
        ];
    }

    /**
     * Tagesübersicht (Kalender) inkl. Streak für die App.
     *
     * @return array<string, mixed>
     */
    public function overview(
        string $gameId,
        string $userId,
        ?string $from,
        ?string $to,
    ): array {
        $game = $this->requireDailyGame($gameId);

        $startDate = self::dateOf((string) ($game['createdAt'] ?? ''));
        $today = self::utcToday();
        $fromDate = $this->resolveRangeDate($from, $startDate);
        $toDate = $this->resolveRangeDate($to, $today);

        if ($fromDate > $toDate) {
            throw new InvalidArgumentException('invalid_date_range');
        }
        if ($this->daysBetween($fromDate, $toDate) > 400) {
            throw new InvalidArgumentException('invalid_date_range');
        }

        $attempts = $this->attemptRepo->listByGameAndUser($gameId, $userId);
        $byDate = [];
        foreach ($attempts as $attempt) {
            $byDate[(string) $attempt['challengeDate']] = $attempt;
        }

        $completedDates = $this->attemptRepo->listCompletedDates($gameId, $userId);
        $completedSet = array_fill_keys($completedDates, true);

        $days = [];
        $cursor = $fromDate;
        while ($cursor <= $toDate) {
            $days[] = $this->formatDay($cursor, $today, $startDate, $byDate[$cursor] ?? null);
            $cursor = self::addDays($cursor, 1);
        }

        return [
            'today' => $today,
            'startDate' => $startDate,
            'currentStreak' => self::currentStreak($completedSet, $today),
            'longestStreak' => self::longestStreak($completedDates),
            'days' => $days,
        ];
    }

    /**
     * @param array<string, mixed>|null $attempt
     * @return array<string, mixed>
     */
    private function formatDay(string $date, string $today, string $startDate, ?array $attempt): array
    {
        if ($date < $startDate || $date > $today) {
            return ['date' => $date, 'status' => 'locked', 'durationMs' => null];
        }

        if ($attempt === null) {
            return [
                'date' => $date,
                'status' => $date === $today ? 'available' : 'missed',
                'durationMs' => null,
            ];
        }

        $status = (string) $attempt['status'];
        if ($status === 'completed') {
            return ['date' => $date, 'status' => 'completed', 'durationMs' => $attempt['durationMs']];
        }
        if ($status === 'in_progress') {
            return [
                'date' => $date,
                'status' => $date === $today ? 'in_progress' : 'failed',
                'durationMs' => null,
            ];
        }

        return ['date' => $date, 'status' => 'failed', 'durationMs' => null];
    }

    /** @return array<string, mixed> */
    private function requireDailyGame(string $gameId): array
    {
        $game = $this->gameService->findById($gameId);
        if ($game === null) {
            throw new InvalidArgumentException('unknown_game');
        }
        if (($game['scoringMode'] ?? 'all_time') !== 'daily') {
            throw new InvalidArgumentException('not_daily_game');
        }

        return $game;
    }

    /** @return array<string, mixed> */
    private function requireOwnedAttempt(string $userId, string $gameId, string $attemptId): array
    {
        $attempt = $this->attemptRepo->findById($attemptId);
        if ($attempt === null
            || (string) $attempt['userId'] !== $userId
            || (string) $attempt['gameId'] !== $gameId) {
            throw new InvalidArgumentException('daily_attempt_not_found');
        }

        return $attempt;
    }

    private static function generateSeed(): string
    {
        return bin2hex(random_bytes(8));
    }

    private static function utcToday(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d');
    }

    private static function dateOf(string $timestamp): string
    {
        $parsed = self::parseTimestamp($timestamp);

        return $parsed->format('Y-m-d');
    }

    private static function parseTimestamp(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private static function resolveRangeDate(?string $date, string $fallback): string
    {
        if ($date === null || $date === '') {
            return $fallback;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
            throw new InvalidArgumentException('invalid_date');
        }

        try {
            return self::parseTimestamp($date . 'T00:00:00')->format('Y-m-d');
        } catch (\Exception) {
            throw new InvalidArgumentException('invalid_date');
        }
    }

    private static function addDays(string $date, int $days): string
    {
        return self::parseTimestamp($date . 'T00:00:00')
            ->modify(($days >= 0 ? '+' : '') . $days . ' days')
            ->format('Y-m-d');
    }

    private static function daysBetween(string $from, string $to): int
    {
        $a = self::parseTimestamp($from . 'T00:00:00');
        $b = self::parseTimestamp($to . 'T00:00:00');

        return (int) (($b->getTimestamp() - $a->getTimestamp()) / 86400);
    }

    private static function withinGraceWindow(string $challengeDate): bool
    {
        $today = self::utcToday();

        return $challengeDate === $today || $challengeDate === self::addDays($today, -1);
    }

    /**
     * @param array<string, bool> $completedSet
     */
    private static function currentStreak(array $completedSet, string $today): int
    {
        $cursor = isset($completedSet[$today]) ? $today : self::addDays($today, -1);
        $streak = 0;

        while (isset($completedSet[$cursor])) {
            $streak++;
            $cursor = self::addDays($cursor, -1);
        }

        return $streak;
    }

    /**
     * @param list<string> $completedDates
     */
    private static function longestStreak(array $completedDates): int
    {
        if ($completedDates === []) {
            return 0;
        }

        $longest = 1;
        $run = 1;
        for ($i = 1, $n = count($completedDates); $i < $n; $i++) {
            if ($completedDates[$i] === self::addDays($completedDates[$i - 1], 1)) {
                $run++;
                $longest = max($longest, $run);
            } else {
                $run = 1;
            }
        }

        return $longest;
    }

    private static function formatTimestamp(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function formatTimestampValue(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return self::formatTimestamp(self::parseTimestamp($value));
        } catch (\Exception) {
            return null;
        }
    }
}
