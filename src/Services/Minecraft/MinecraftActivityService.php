<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use DateTimeImmutable;
use DateTimeZone;
use Sinclear\Api\Repository\MinecraftSessionRepository;

/**
 * Aggregiert abgeschlossene Minecraft-Sessions zu tagesgenauen Aktivitaetsdaten
 * (fuer Heatmaps und Spielzeit-Verlaeufe).
 */
final readonly class MinecraftActivityService
{
    public function __construct(
        private MinecraftSessionRepository $sessionRepo,
    ) {}

    /**
     * @return array{data: array<string, mixed>, meta: array{activeDays: int}}
     */
    public function activity(MinecraftActivityQuery $query, ?DateTimeImmutable $now = null): array
    {
        $tz = new DateTimeZone($query->timezone);
        $utc = new DateTimeZone('UTC');
        $reference = ($now ?? new DateTimeImmutable('now', $utc))->setTimezone($tz);
        $startLocal = $reference->setTime(0, 0, 0)->modify('-' . ($query->days - 1) . ' days');
        $sinceUtc = $startLocal->setTimezone($utc)->format('Y-m-d H:i:s.v');

        $rows = $this->sessionRepo->findSessionsForActivity(
            $query->serverId,
            $query->world,
            $query->playerUuid,
            $sinceUtc,
        );

        return self::aggregate($rows, $query, $reference);
    }

    /**
     * Reine Aggregationslogik (ohne Datenbank testbar).
     *
     * @param list<array{endedAt: string, durationTicks: int, playerUuid: string}> $rows
     * @return array{data: array<string, mixed>, meta: array{activeDays: int}}
     */
    public static function aggregate(
        array $rows,
        MinecraftActivityQuery $query,
        DateTimeImmutable $referenceInTz,
    ): array {
        $tz = new DateTimeZone($query->timezone);
        $utc = new DateTimeZone('UTC');
        $endLocal = $referenceInTz->setTimezone($tz)->setTime(0, 0, 0);
        $startLocal = $endLocal->modify('-' . ($query->days - 1) . ' days');
        $startDate = $startLocal->format('Y-m-d');
        $endDate = $endLocal->format('Y-m-d');

        /** @var array<string, array{durationTicks: int, sessionCount: int, players: array<string, true>}> $buckets */
        $buckets = [];
        $totalTicks = 0;
        $totalSessions = 0;

        foreach ($rows as $row) {
            try {
                $ended = (new DateTimeImmutable($row['endedAt'], $utc))->setTimezone($tz);
            } catch (\Exception) {
                continue;
            }
            $day = $ended->format('Y-m-d');
            if ($day < $startDate || $day > $endDate) {
                continue;
            }

            if (!isset($buckets[$day])) {
                $buckets[$day] = [
                    'durationTicks' => 0,
                    'sessionCount' => 0,
                    'players' => [],
                ];
            }
            $ticks = max(0, (int) $row['durationTicks']);
            $buckets[$day]['durationTicks'] += $ticks;
            $buckets[$day]['sessionCount']++;
            $buckets[$day]['players'][$row['playerUuid']] = true;

            $totalTicks += $ticks;
            $totalSessions++;
        }

        ksort($buckets);

        $daily = [];
        foreach ($buckets as $date => $bucket) {
            $daily[] = [
                'date' => $date,
                'durationTicks' => $bucket['durationTicks'],
                'durationSeconds' => intdiv($bucket['durationTicks'], 20),
                'sessionCount' => $bucket['sessionCount'],
                'playerCount' => count($bucket['players']),
            ];
        }

        [$longestStreak, $currentStreak] = self::computeStreaks(array_keys($buckets), $endLocal);

        $scope = $query->playerUuid !== null
            ? 'player'
            : ($query->serverId !== null ? 'server' : 'global');

        return [
            'data' => [
                'scope' => $scope,
                'serverId' => $query->serverId,
                'world' => $query->world,
                'playerUuid' => $query->playerUuid,
                'timezone' => $query->timezone,
                'days' => $query->days,
                'startDate' => $startDate,
                'endDate' => $endDate,
                'summary' => [
                    'totalDurationTicks' => $totalTicks,
                    'totalDurationSeconds' => intdiv($totalTicks, 20),
                    'totalSessions' => $totalSessions,
                    'activeDays' => count($daily),
                    'longestStreakDays' => $longestStreak,
                    'currentStreakDays' => $currentStreak,
                ],
                'daily' => $daily,
                'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            'meta' => [
                'activeDays' => count($daily),
            ],
        ];
    }

    /**
     * @param list<string> $sortedActiveDates Aufsteigend sortierte YYYY-MM-DD-Tage
     * @return array{0: int, 1: int} [longestStreakDays, currentStreakDays]
     */
    private static function computeStreaks(array $sortedActiveDates, DateTimeImmutable $today): array
    {
        if ($sortedActiveDates === []) {
            return [0, 0];
        }

        $activeSet = array_fill_keys($sortedActiveDates, true);

        $longest = 0;
        $running = 0;
        $prevDate = null;
        foreach ($sortedActiveDates as $dateStr) {
            $current = DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr);
            if ($current === false) {
                continue;
            }
            if ($prevDate !== null && $prevDate->modify('+1 day')->format('Y-m-d') === $dateStr) {
                $running++;
            } else {
                $running = 1;
            }
            if ($running > $longest) {
                $longest = $running;
            }
            $prevDate = $current;
        }

        $todayStr = $today->format('Y-m-d');
        $yesterdayStr = $today->modify('-1 day')->format('Y-m-d');
        $cursor = null;
        if (isset($activeSet[$todayStr])) {
            $cursor = $today;
        } elseif (isset($activeSet[$yesterdayStr])) {
            $cursor = $today->modify('-1 day');
        }

        $currentStreak = 0;
        while ($cursor !== null && isset($activeSet[$cursor->format('Y-m-d')])) {
            $currentStreak++;
            $cursor = $cursor->modify('-1 day');
        }

        return [$longest, $currentStreak];
    }
}
