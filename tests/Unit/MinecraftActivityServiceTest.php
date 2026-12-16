<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Minecraft\MinecraftActivityQuery;
use Sinclear\Api\Services\Minecraft\MinecraftActivityService;

/**
 * DB-freie Unit-Tests fuer Query-Validierung und Tages-Aggregation von
 * `GET /minecraft/activity`.
 */
final class MinecraftActivityServiceTest extends TestCase
{
    public function testQueryDefaultsAndValidParams(): void
    {
        $default = MinecraftActivityQuery::fromQueryParams([]);
        self::assertNull($default->serverId);
        self::assertNull($default->world);
        self::assertNull($default->playerUuid);
        self::assertSame(180, $default->days);
        self::assertSame('UTC', $default->timezone);

        $custom = MinecraftActivityQuery::fromQueryParams([
            'serverId' => 'MedionSMP',
            'world' => 'world_nether',
            'playerUuid' => 'F6D584FF9577472B9AA288B7878EAC37',
            'days' => '90',
            'timezone' => 'Europe/Berlin',
        ]);
        self::assertSame('MedionSMP', $custom->serverId);
        self::assertSame('world_nether', $custom->world);
        self::assertSame('f6d584ff-9577-472b-9aa2-88b7878eac37', $custom->playerUuid);
        self::assertSame(90, $custom->days);
        self::assertSame('Europe/Berlin', $custom->timezone);
    }

    public function testQueryRejectsInvalidParams(): void
    {
        $cases = [
            ['invalid_server_id', ['serverId' => 'bad server']],
            ['invalid_world', ['world' => 'bad world']],
            ['invalid_uuid', ['playerUuid' => 'not-a-uuid']],
            ['invalid_days', ['days' => '6']],
            ['invalid_days', ['days' => '366']],
            ['invalid_days', ['days' => 'abc']],
            ['invalid_timezone', ['timezone' => 'Mars/Olympus']],
        ];

        foreach ($cases as [$expectedError, $params]) {
            try {
                MinecraftActivityQuery::fromQueryParams($params);
                self::fail('Expected ' . $expectedError);
            } catch (InvalidArgumentException $e) {
                self::assertSame($expectedError, $e->getMessage());
            }
        }
    }

    public function testAggregateRespectsTimezoneAndComputesStreaks(): void
    {
        $query = MinecraftActivityQuery::fromQueryParams([
            'serverId' => 'MedionSMP',
            'days' => '14',
            'timezone' => 'Europe/Berlin',
        ]);
        $reference = new DateTimeImmutable('2026-12-16T15:00:00+01:00');

        // 2026-12-15 23:30 UTC == 2026-12-16 00:30 Europe/Berlin!
        $rows = [
            ['endedAt' => '2026-12-10 10:00:00.000', 'durationTicks' => 12000, 'playerUuid' => 'u1'],
            ['endedAt' => '2026-12-11 10:00:00.000', 'durationTicks' => 24000, 'playerUuid' => 'u1'],
            ['endedAt' => '2026-12-12 10:00:00.000', 'durationTicks' => 36000, 'playerUuid' => 'u2'],
            ['endedAt' => '2026-12-15 18:00:00.000', 'durationTicks' => 18000, 'playerUuid' => 'u1'],
            ['endedAt' => '2026-12-15 23:30:00.000', 'durationTicks' => 12000, 'playerUuid' => 'u1'],
            ['endedAt' => '2026-12-16 12:00:00.000', 'durationTicks' => 6000, 'playerUuid' => 'u2'],
        ];

        $result = MinecraftActivityService::aggregate($rows, $query, $reference);
        $data = $result['data'];

        self::assertSame('server', $data['scope']);
        self::assertSame('2026-12-03', $data['startDate']);
        self::assertSame('2026-12-16', $data['endDate']);
        self::assertSame(5, $result['meta']['activeDays']);
        self::assertSame(6, $data['summary']['totalSessions']);
        self::assertSame(108000, $data['summary']['totalDurationTicks']);
        self::assertSame(5400, $data['summary']['totalDurationSeconds']);
        self::assertSame(3, $data['summary']['longestStreakDays']);
        self::assertSame(2, $data['summary']['currentStreakDays']);

        $byDate = [];
        foreach ($data['daily'] as $entry) {
            $byDate[$entry['date']] = $entry;
        }
        self::assertSame(2, $byDate['2026-12-16']['sessionCount']);
        self::assertSame(2, $byDate['2026-12-16']['playerCount']);
        self::assertSame(18000, $byDate['2026-12-16']['durationTicks']);
        self::assertSame(1, $byDate['2026-12-15']['sessionCount']);
    }

    public function testCurrentStreakIncludesYesterdayIfTodayEmpty(): void
    {
        $query = MinecraftActivityQuery::fromQueryParams(['days' => '7']);
        $reference = new DateTimeImmutable('2026-12-16T12:00:00Z', new DateTimeZone('UTC'));

        $rows = [
            ['endedAt' => '2026-12-14 10:00:00.000', 'durationTicks' => 2000, 'playerUuid' => 'u1'],
            ['endedAt' => '2026-12-15 10:00:00.000', 'durationTicks' => 4000, 'playerUuid' => 'u1'],
        ];

        $result = MinecraftActivityService::aggregate($rows, $query, $reference);

        self::assertSame(2, $result['data']['summary']['longestStreakDays']);
        self::assertSame(2, $result['data']['summary']['currentStreakDays']);
    }
}
