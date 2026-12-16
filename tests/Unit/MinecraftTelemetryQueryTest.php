<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementQuery;
use Sinclear\Api\Services\Minecraft\MinecraftSessionsQuery;
use Sinclear\Api\Services\Minecraft\MinecraftUuid;

final class MinecraftTelemetryQueryTest extends TestCase
{
    public function testSessionsQueryDefaultsAndValues(): void
    {
        $default = MinecraftSessionsQuery::fromQueryParams([]);
        self::assertNull($default->serverId);
        self::assertSame(3, $default->limit);

        $custom = MinecraftSessionsQuery::fromQueryParams(
            ['serverId' => 'MedionSMP', 'world' => 'world_nether', 'limit' => '10'],
            20,
            100,
        );
        self::assertSame('MedionSMP', $custom->serverId);
        self::assertSame('world_nether', $custom->world);
        self::assertSame(10, $custom->limit);
    }

    public function testSessionsQueryRejectsInvalidValues(): void
    {
        try {
            MinecraftSessionsQuery::fromQueryParams(['limit' => '0']);
            self::fail('expected invalid_limit');
        } catch (InvalidArgumentException $e) {
            self::assertSame('invalid_limit', $e->getMessage());
        }

        try {
            MinecraftSessionsQuery::fromQueryParams(['serverId' => 'bad server']);
            self::fail('expected invalid_server_id');
        } catch (InvalidArgumentException $e) {
            self::assertSame('invalid_server_id', $e->getMessage());
        }
    }

    public function testAdvancementQueryRejectsInvalidValues(): void
    {
        self::assertNull(MinecraftAdvancementQuery::fromQueryParams([])->limit);

        try {
            MinecraftAdvancementQuery::fromQueryParams(['limit' => '501']);
            self::fail('expected invalid_limit');
        } catch (InvalidArgumentException $e) {
            self::assertSame('invalid_limit', $e->getMessage());
        }
    }

    public function testUuidNormalization(): void
    {
        self::assertSame(
            'f6d584ff-9577-472b-9aa2-88b7878eac37',
            MinecraftUuid::normalize('F6D584FF9577472B9AA288B7878EAC37'),
        );
        self::assertNull(MinecraftUuid::normalize('nope'));
    }
}
