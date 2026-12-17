<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Application\Settings;
use Sinclear\Api\Services\Games\Deadlock\DeadlockClient;
use Sinclear\Api\Services\Games\Deadlock\DeadlockIntegration;
use Sinclear\Api\Services\Games\GameStatsCache;

final class DeadlockIntegrationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/deadlock-integration-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->dir);
    }

    public function testRefreshAllWritesNormalizedStatsAndMeta(): void
    {
        $matches = [];
        for ($i = 0; $i < 160; $i++) {
            $matches[] = [
                'account_id' => 42,
                'match_id' => 1000 + $i,
                'hero_id' => 7,
                'hero_level' => 10,
                'start_time' => 100 + $i,
                'game_mode' => 1,
                'match_mode' => 1,
                'player_team' => 0,
                'player_kills' => 1,
                'player_deaths' => 2,
                'player_assists' => 3,
                'net_worth' => 1000,
                'last_hits' => 10,
                'denies' => 1,
                'match_duration_s' => 1800,
                'match_result' => 1,
                'player_match_outcome' => 1,
                'abandoned_time_s' => 0,
            ];
        }

        $client = $this->client([
            new Response(200, [], json_encode([
                [
                    'id' => 7,
                    'name' => 'Wraith',
                    'hero_type' => 'assassin',
                    'tags' => ['Assassin', 'Burst'],
                    'description' => ['role' => 'Flanker'],
                    'images' => [
                        'icon_image_small' => 'https://example.test/wraith_sm.png',
                        'icon_hero_card' => 'https://example.test/wraith_card.png',
                    ],
                ],
            ])),
            new Response(200, [], json_encode([
                [
                    'tier' => 1,
                    'name' => 'Initiate',
                    'images' => ['large' => 'https://example.test/rank01_lg.png'],
                ],
            ])),
            new Response(200, [], json_encode([[
                'account_id' => 42,
                'badge' => 12,
                'rank' => 1,
                'subrank' => 2,
                'last_match' => ['match_id' => 999, 'start_time' => 90],
            ]])),
            new Response(200, [], json_encode([[
                'account_id' => 42,
                'hero_id' => 7,
                'matches_played' => 4,
                'wins' => 3,
                'last_played' => 200,
                'time_played' => 3600,
                'kills' => 5,
                'deaths' => 6,
                'assists' => 7,
            ]])),
            new Response(200, [], json_encode($matches)),
            new Response(200, [], json_encode([
                [
                    'match_id' => 1159,
                    'start_time' => 259,
                    'player_score' => 420.5,
                    'rank' => 12,
                    'division' => 1,
                    'division_tier' => 2,
                ],
                [
                    'match_id' => 1158,
                    'start_time' => 258,
                    'player_score' => 400.0,
                    'rank' => 11,
                    'division' => 1,
                    'division_tier' => 1,
                ],
            ])),
        ]);

        $cache = new GameStatsCache($this->dir, 3600);
        $integration = new DeadlockIntegration($this->deadlockClient($client), $cache, new NullLogger());

        $integration->refreshAll([['accountId' => '42']]);

        $stats = $cache->read('deadlock', '42');
        self::assertNotNull($stats);
        self::assertSame('42', $stats['accountId']);
        self::assertSame(12, $stats['rank']['badge']);
        self::assertSame('Initiate', $stats['rank']['name']);
        self::assertSame('https://example.test/rank01_lg.png', $stats['rank']['iconUrl']);
        self::assertSame('999', $stats['rank']['lastMatch']['matchId']);
        self::assertSame(4, $stats['heroStats'][0]['matchesPlayed']);
        self::assertSame('Wraith', $stats['heroStats'][0]['heroName']);
        self::assertSame('https://example.test/wraith_sm.png', $stats['heroStats'][0]['heroIconUrl']);
        self::assertSame('https://example.test/wraith_card.png', $stats['heroStats'][0]['heroCardUrl']);
        self::assertSame('Flanker', $stats['heroStats'][0]['heroRole']);
        self::assertSame(['Assassin', 'Burst'], $stats['heroStats'][0]['heroTags']);
        self::assertSame(3, $stats['heroStats'][0]['wins']);
        self::assertSame(1, $stats['heroStats'][0]['losses']);
        self::assertSame(0.75, $stats['heroStats'][0]['winRate']);
        self::assertCount(150, $stats['matchHistory']);
        self::assertSame('1159', $stats['matchHistory'][0]['matchId']);
        self::assertSame('Wraith', $stats['matchHistory'][0]['heroName']);
        self::assertSame('https://example.test/wraith_sm.png', $stats['matchHistory'][0]['heroIconUrl']);
        self::assertCount(2, $stats['mmrHistory']);
        self::assertSame('1158', $stats['mmrHistory'][0]['matchId']);
        self::assertSame('1159', $stats['mmrHistory'][1]['matchId']);
        self::assertSame(420.5, $stats['mmrHistory'][1]['playerScore']);
        self::assertSame(1, $stats['mmrHistory'][1]['rank']);
        self::assertSame(2, $stats['mmrHistory'][1]['subrank']);
        self::assertSame('Initiate', $stats['mmrHistory'][1]['name']);

        self::assertNotNull($cache->readAux('deadlock', 'heroes', 86400));
        self::assertNotNull($cache->readAux('deadlock', 'ranks', 86400));

        $meta = $cache->meta('deadlock');
        self::assertNotNull($meta['lastRefreshedAt']);
        self::assertNotNull($meta['nextRefreshAt']);
        self::assertSame(3600, $meta['intervalSeconds']);
    }

    public function testRefreshAllUsesCachedAssetsWithoutRequestingThemAgain(): void
    {
        $cache = new GameStatsCache($this->dir, 3600);
        $cache->writeAux('deadlock', 'heroes', [7 => ['name' => 'Wraith', 'iconUrl' => 'hero-icon']]);
        $cache->writeAux('deadlock', 'ranks', [1 => ['name' => 'Initiate', 'iconUrl' => 'rank-icon']]);

        $client = $this->client([
            new Response(200, [], json_encode([[
                'account_id' => 42,
                'badge' => 12,
                'rank' => 1,
                'subrank' => 2,
            ]])),
            new Response(200, [], json_encode([[
                'account_id' => 42,
                'hero_id' => 7,
                'matches_played' => 1,
                'wins' => 1,
            ]])),
            new Response(200, [], json_encode([[
                'match_id' => 1,
                'hero_id' => 7,
                'start_time' => 10,
            ]])),
            new Response(200, [], json_encode([])),
        ]);

        $integration = new DeadlockIntegration($this->deadlockClient($client), $cache, new NullLogger());
        $integration->refreshAll([['accountId' => '42']]);

        $stats = $cache->read('deadlock', '42');
        self::assertNotNull($stats);
        self::assertSame('Initiate', $stats['rank']['name']);
        self::assertSame('rank-icon', $stats['rank']['iconUrl']);
        self::assertSame('Wraith', $stats['heroStats'][0]['heroName']);
        self::assertSame('hero-icon', $stats['heroStats'][0]['heroIconUrl']);
    }

    public function testRefreshAllWritesStatsWithNullAssetFieldsWhenAssetsFail(): void
    {
        $client = $this->client([
            new Response(500, [], ''),
            new Response(500, [], ''),
            new Response(200, [], json_encode([[
                'account_id' => 42,
                'badge' => 12,
                'rank' => 1,
                'subrank' => 2,
            ]])),
            new Response(200, [], json_encode([[
                'account_id' => 42,
                'hero_id' => 7,
                'matches_played' => 2,
                'wins' => 1,
            ]])),
            new Response(200, [], json_encode([[
                'match_id' => 1,
                'hero_id' => 7,
                'start_time' => 10,
            ]])),
            new Response(200, [], json_encode([])),
        ]);

        $cache = new GameStatsCache($this->dir, 3600);
        $integration = new DeadlockIntegration($this->deadlockClient($client), $cache, new NullLogger());

        $integration->refreshAll([['accountId' => '42']]);

        $stats = $cache->read('deadlock', '42');
        self::assertNotNull($stats);
        self::assertNull($stats['rank']['name']);
        self::assertNull($stats['rank']['iconUrl']);
        self::assertNull($stats['heroStats'][0]['heroName']);
        self::assertNull($stats['heroStats'][0]['heroIconUrl']);
        self::assertNull($stats['matchHistory'][0]['heroName']);
        self::assertNull($stats['matchHistory'][0]['heroIconUrl']);
        self::assertNull($cache->readAux('deadlock', 'heroes', 86400));
        self::assertNull($cache->readAux('deadlock', 'ranks', 86400));
    }

    public function testResolveProfileDerivesSteamId64(): void
    {
        $client = $this->client([
            new Response(200, [], json_encode([[
                'account_id' => 42,
                'personaname' => 'Player',
                'avatarfull' => 'https://example.test/avatar_full.jpg',
                'avatar' => 'https://example.test/avatar.jpg',
                'profileurl' => 'https://steamcommunity.test/player',
            ]])),
        ]);

        $integration = new DeadlockIntegration(
            $this->deadlockClient($client),
            new GameStatsCache($this->dir, 3600),
            new NullLogger(),
        );

        $profile = $integration->resolveProfile('42');

        self::assertSame('42', $profile['accountId']);
        self::assertSame('Player', $profile['displayName']);
        self::assertSame('https://example.test/avatar_full.jpg', $profile['avatarUrl']);
        self::assertSame('76561197960265770', $profile['profile']['steamId64']);
    }

    public function testResolveProfileMapsServiceUnavailableToApiUnavailable(): void
    {
        $client = $this->client([new Response(503, ['Retry-After' => '30'], '')]);

        $integration = new DeadlockIntegration(
            $this->deadlockClient($client),
            new GameStatsCache($this->dir, 3600),
            new NullLogger(),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('game_api_unavailable');

        $integration->resolveProfile('42');
    }

    public function testGetMatchDetailFetchesEnrichesCachesAndAttachesBeyondPlayers(): void
    {
        $cache = new GameStatsCache($this->dir, 3600);
        $cache->writeAux('deadlock', 'heroes', [
            7 => ['name' => 'Wraith', 'iconUrl' => 'https://example.test/wraith.png', 'cardUrl' => null, 'role' => null, 'tags' => []],
        ]);
        $cache->writeAux('deadlock', 'ranks', [
            5 => ['name' => 'Mystic', 'iconUrl' => 'https://example.test/rank5.png'],
        ]);
        $cache->write('deadlock', '42', [
            'accountId' => '42',
            'matchHistory' => [['matchId' => '9001']],
        ]);

        $client = $this->client([
            new Response(200, [], json_encode([
                'match_info' => [
                    'match_id' => 9001,
                    'start_time' => 1700000000,
                    'duration_s' => 1800,
                    'game_mode' => 1,
                    'match_mode' => 1,
                    'winning_team' => 0,
                    'average_badge_team0' => 53,
                    'average_badge_team1' => 51,
                    'players' => [
                        [
                            'account_id' => 42,
                            'team' => 0,
                            'hero_id' => 7,
                            'hero_level' => 24,
                            'kills' => 10,
                            'deaths' => 3,
                            'assists' => 12,
                            'net_worth' => 38000,
                            'last_hits' => 140,
                            'denies' => 9,
                            'player_damage' => 41000,
                            'boss_damage' => 12000,
                            'player_healing' => 3500,
                            'player_damage_taken' => 22000,
                            'items' => [
                                ['item_id' => 101, 'game_time_s' => 120, 'sold_time_s' => 0],
                                ['item_id' => 999, 'game_time_s' => 0, 'sold_time_s' => 0],
                            ],
                        ],
                    ],
                ],
            ])),
            new Response(200, [], json_encode([
                [
                    'id' => 101,
                    'name' => 'Headshot Booster',
                    'type' => 'upgrade',
                    'item_slot_type' => 'weapon',
                    'item_tier' => 1,
                    'cost' => 500,
                    'shop_image_small' => 'https://example.test/hsb.png',
                ],
                [
                    'id' => 999,
                    'name' => 'Card Trick',
                    'type' => 'ability',
                ],
            ])),
        ]);

        $beyondAccounts = [
            ['userId' => 'user-42', 'accountId' => '42', 'displayName' => 'Marc', 'avatarUrl' => 'https://example.test/marc.png'],
        ];

        $integration = new DeadlockIntegration($this->deadlockClient($client), $cache, new NullLogger());
        $detail = $integration->getMatchDetail('9001', $beyondAccounts);

        self::assertNotNull($detail);
        self::assertSame('9001', $detail['matchId']);
        self::assertSame(0, $detail['winningTeam']);
        self::assertSame('Mystic', $detail['teams'][0]['averageRankName']);
        self::assertCount(1, $detail['players']);
        self::assertSame('user-42', $detail['players'][0]['beyondUserId']);
        self::assertSame('Marc', $detail['players'][0]['beyondDisplayName']);
        self::assertCount(1, $detail['players'][0]['items']);
        self::assertSame('Headshot Booster', $detail['players'][0]['items'][0]['name']);
        self::assertSame('weapon', $detail['players'][0]['items'][0]['slotType']);

        // Zweiter Aufruf bedient sich aus dem Match-Cache ohne weiteren HTTP-Call.
        $cached = $integration->getMatchDetail('9001', $beyondAccounts);
        self::assertNotNull($cached);
        self::assertSame('user-42', $cached['players'][0]['beyondUserId']);
    }

    public function testGetMatchDetailRejectsUnknownMatch(): void
    {
        $cache = new GameStatsCache($this->dir, 3600);
        $cache->write('deadlock', '42', [
            'accountId' => '42',
            'matchHistory' => [['matchId' => '1111']],
        ]);

        $integration = new DeadlockIntegration(
            $this->deadlockClient($this->client([])),
            $cache,
            new NullLogger(),
        );

        self::assertNull($integration->getMatchDetail('9999', [['userId' => 'u1', 'accountId' => '42']]));
    }

    /** @param list<Response> $responses */
    private function client(array $responses): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    }

    private function deadlockClient(Client $client): DeadlockClient
    {
        return new DeadlockClient(new Settings(
            app: [],
            db: [],
            jwt: [],
            discord: [],
            smtp: [],
            cors: [],
            rate_limit: [],
            pagination: [],
            games: [
                'deadlock_base_url' => 'https://deadlock.test',
                'deadlock_api_key' => '',
                'cache_ttl' => 3600,
            ],
        ), new NullLogger(), $client);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($dir);
    }
}
