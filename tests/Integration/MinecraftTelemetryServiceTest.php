<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Repository\MinecraftAdvancementRepository;
use Sinclear\Api\Repository\MinecraftPlayerRepository;
use Sinclear\Api\Repository\MinecraftSessionRepository;
use Sinclear\Api\Repository\MinecraftStatRepository;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementIngestService;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementQuery;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionIngestService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionsQuery;
use Sinclear\Api\Tests\Support\MinecraftTestSchema;

/**
 * Integrationstest fuer Session- und Advancement-Ingest/Lesezugriff gegen MySQL.
 * Laeuft nur auf dem Server (kein MySQL lokal).
 */
final class MinecraftTelemetryServiceTest extends TestCase
{
    private const string P1 = 'f6d584ff-9577-472b-9aa2-88b7878eac37';
    private const string P2 = 'ca48cfb5-bfcb-4f25-bbbf-966cb5892c80';

    private PDO $db;
    private MinecraftSessionIngestService $sessionIngest;
    private MinecraftSessionService $sessionService;
    private MinecraftAdvancementIngestService $advancementIngest;
    private MinecraftAdvancementService $advancementService;

    protected function setUp(): void
    {
        $this->db = new PDO(
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                $_ENV['DB_HOST'] ?? '127.0.0.1',
                $_ENV['DB_PORT'] ?? '3306',
                $_ENV['DB_NAME'] ?? 'sinclear_test',
            ),
            $_ENV['DB_USER'] ?? 'root',
            $_ENV['DB_PASSWORD'] ?? '',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );
        $this->db->exec("SET time_zone = '+00:00'");

        MinecraftTestSchema::drop($this->db);
        MinecraftTestSchema::create($this->db);
        $this->db->exec("
            CREATE TABLE GameAccount (
                id varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                game varchar(50) NOT NULL,
                accountId varchar(191) NOT NULL,
                displayName varchar(191) DEFAULT NULL,
                avatarUrl varchar(1024) DEFAULT NULL,
                profile JSON DEFAULT NULL,
                lastSyncedAt datetime(3) DEFAULT NULL,
                createdAt datetime(3) NOT NULL,
                updatedAt datetime(3) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY GameAccount_user_game_key (userId, game),
                UNIQUE KEY GameAccount_game_accountId_unique (game, accountId)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $playerRepo = new MinecraftPlayerRepository($this->db);
        $statRepo = new MinecraftStatRepository($this->db);
        $sessionRepo = new MinecraftSessionRepository($this->db);
        $advancementRepo = new MinecraftAdvancementRepository($this->db);

        $this->sessionIngest = new MinecraftSessionIngestService(
            $this->db, $sessionRepo, $playerRepo, $statRepo, new NullLogger(),
        );
        $this->sessionService = new MinecraftSessionService($sessionRepo, $playerRepo);
        $this->advancementIngest = new MinecraftAdvancementIngestService(
            $this->db, $advancementRepo, $playerRepo, $statRepo, new NullLogger(),
        );
        $this->advancementService = new MinecraftAdvancementService($advancementRepo, $playerRepo);
    }

    protected function tearDown(): void
    {
        MinecraftTestSchema::drop($this->db);
    }

    public function testSessionsAreIdempotentAndAggregatedAcrossWorlds(): void
    {
        $payload = [
            'schemaVersion' => 1,
            'serverId' => 'MedionSMP',
            'world' => 'world',
            'sessions' => [[
                'sessionId' => '11111111-1111-1111-1111-111111111111',
                'playerUuid' => self::P1,
                'playerName' => 'Notch',
                'startedAt' => '2026-12-14 18:00:00.000',
                'endedAt' => '2026-12-14 20:00:00.000',
                'durationTicks' => 144000,
                'stats' => [
                    ['category' => 'minecraft:custom', 'stat' => 'minecraft:play_time', 'value' => 144000],
                    ['category' => 'minecraft:mined', 'stat' => 'minecraft:netherrack', 'value' => 4210],
                ],
            ]],
        ];

        $first = $this->sessionIngest->ingest($payload);
        self::assertSame(1, $first['accepted']);
        self::assertSame(0, $first['duplicates']);
        self::assertSame(2, $first['storedStats']);

        $duplicate = $this->sessionIngest->ingest($payload);
        self::assertSame(0, $duplicate['accepted']);
        self::assertSame(1, $duplicate['duplicates']);

        $otherWorld = $payload;
        $otherWorld['world'] = 'nether';
        $otherWorld['sessions'][0]['sessionId'] = '22222222-2222-2222-2222-222222222222';
        $otherWorld['sessions'][0]['startedAt'] = '2026-12-15 10:00:00.000';
        $otherWorld['sessions'][0]['endedAt'] = '2026-12-15 10:02:00.000';
        $otherWorld['sessions'][0]['durationTicks'] = 2400;
        $this->sessionIngest->ingest($otherWorld);

        $result = $this->sessionService->playerSessions(
            self::P1,
            MinecraftSessionsQuery::fromQueryParams(['serverId' => 'MedionSMP', 'limit' => '3']),
        );
        self::assertSame('Notch', $result['data']['player']['name']);
        self::assertCount(2, $result['data']['sessions']);
        self::assertSame('22222222-2222-2222-2222-222222222222', $result['data']['sessions'][0]['id']);
        self::assertSame(120, $result['data']['sessions'][0]['durationSeconds']);
        $older = $result['data']['sessions'][1];
        self::assertSame(
            4210,
            ((array) $older['stats'])['minecraft:mined']['minecraft:netherrack'],
        );

        $recent = $this->sessionService->recentSessions(
            MinecraftSessionsQuery::fromQueryParams(['serverId' => 'MedionSMP'], 20, 100),
        );
        self::assertCount(2, $recent['data']['sessions']);
        self::assertSame(self::P1, $recent['data']['sessions'][0]['player']['uuid']);
    }

    public function testAdvancementCatalogAndProgressAreAggregated(): void
    {
        $this->sessionIngest->ingest([
            'schemaVersion' => 1,
            'serverId' => 'MedionSMP',
            'world' => 'world',
            'sessions' => [[
                'sessionId' => '33333333-3333-3333-3333-333333333333',
                'playerUuid' => self::P1,
                'playerName' => 'Notch',
                'startedAt' => '2026-12-14 18:00:00.000',
                'endedAt' => '2026-12-14 20:00:00.000',
                'durationTicks' => 144000,
                'stats' => [],
            ]],
        ]);

        $catalog = [
            [
                'key' => 'minecraft:story/root',
                'parent' => null,
                'root' => 'minecraft:story/root',
                'frame' => 'task',
                'titleKey' => 'advancements.story.root.title',
                'title' => 'Minecraft',
                'descriptionKey' => 'advancements.story.root.description',
                'description' => 'The heart and story of the game',
                'icon' => 'minecraft:grass_block',
                'hidden' => false,
            ],
            [
                'key' => 'minecraft:story/mine_stone',
                'parent' => 'minecraft:story/root',
                'root' => 'minecraft:story/root',
                'frame' => 'task',
                'titleKey' => 'advancements.story.mine_stone.title',
                'title' => 'Stone Age',
                'descriptionKey' => 'advancements.story.mine_stone.description',
                'description' => 'Mine Stone with your new Pickaxe',
                'icon' => 'minecraft:wooden_pickaxe',
                'hidden' => false,
            ],
        ];

        $this->advancementIngest->ingest([
            'schemaVersion' => 1,
            'serverId' => 'MedionSMP',
            'world' => 'world',
            'collectedAt' => '2026-12-14 20:00:00.000',
            'catalogHash' => str_repeat('a', 64),
            'catalog' => $catalog,
            'players' => [
                [
                    'uuid' => self::P1,
                    'name' => 'Notch',
                    'dataVersion' => null,
                    'completed' => [
                        [
                            'key' => 'minecraft:story/root',
                            'completedAt' => '2026-12-14 18:05:00.000',
                        ],
                        [
                            'key' => 'minecraft:story/mine_stone',
                            'completedAt' => '2026-12-14 18:10:00.000',
                        ],
                    ],
                ],
                [
                    'uuid' => self::P2,
                    'name' => 'Alex',
                    'dataVersion' => null,
                    'completed' => [[
                        'key' => 'minecraft:story/root',
                        'completedAt' => '2026-12-14 18:20:00.000',
                    ]],
                ],
            ],
        ]);

        $detail = $this->advancementService->playerAdvancements(
            self::P1,
            MinecraftAdvancementQuery::fromQueryParams(['serverId' => 'MedionSMP']),
        );
        self::assertSame(2, $detail['data']['summary']['completed']);
        self::assertSame(2, $detail['data']['summary']['total']);

        $mineStone = null;
        foreach ($detail['data']['advancements'] as $advancement) {
            if ($advancement['key'] === 'minecraft:story/mine_stone') {
                $mineStone = $advancement;
                break;
            }
        }
        self::assertNotNull($mineStone);
        self::assertTrue($mineStone['done']);
        self::assertSame('2026-12-14T18:10:00Z', $mineStone['completedAt']);

        $ranking = $this->advancementService->ranking(
            MinecraftAdvancementQuery::fromQueryParams(['serverId' => 'MedionSMP']),
        );
        self::assertSame(2, $ranking['data']['catalogSize']);
        self::assertCount(2, $ranking['data']['ranking']);
        self::assertSame('Notch', $ranking['data']['ranking'][0]['name']);
        self::assertSame(2, $ranking['data']['ranking'][0]['completedCount']);
        self::assertSame('2026-12-14T20:00:00Z', $ranking['data']['ranking'][0]['lastOnlineAt']);
        self::assertSame('Alex', $ranking['data']['ranking'][1]['name']);
        self::assertSame(1, $ranking['data']['ranking'][1]['completedCount']);
        self::assertNull($ranking['data']['ranking'][1]['lastOnlineAt']);
    }
}
