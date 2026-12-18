<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Application\Settings;
use Sinclear\Api\Services\Games\GameStatsCache;
use Sinclear\Api\Services\Games\Siege\SiegeClient;
use Sinclear\Api\Services\Games\Siege\SiegeIntegration;
use Sinclear\Api\Services\Games\Siege\SiegeQuotaGuard;

final class SiegeIntegrationTest extends TestCase
{
    private const string PROFILE_ID = 'f67508fb-fd32-414e-8c8c-e1dff7b2eb92';
    private const string USER_ID = '11111111-2222-3333-4444-555555555555';
    private const string MATCH_1 = '66ed352f-47e3-4eb5-958a-f45640a1a928';
    private const string MATCH_2 = '7d1faf77-1b21-4ad3-b6df-3368e087a9f4';

    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/sinclear-siege-int-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testResolveProfileRejectsInvalidInputWithoutHttpCall(): void
    {
        $history = [];
        $integration = $this->integration([], $history);

        try {
            $integration->resolveProfile('invalid name with spaces!');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertSame('invalid_account_id', $e->getMessage());
        }

        self::assertCount(0, $history);
    }

    public function testResolveProfileByPcUsernameReturnsCanonicalUuidAndUbisoftAvatar(): void
    {
        $history = [];
        $integration = $this->integration([
            new Response(200, [], json_encode($this->sampleProfile(updatedAt: '2026-12-17T20:00:00Z'))),
        ], $history);

        $resolved = $integration->resolveProfile('Nordwind');

        self::assertSame(self::PROFILE_ID, $resolved['accountId']);
        self::assertSame('Nordwind', $resolved['displayName']);
        self::assertSame(
            'https://ubisoft-avatars.akamaized.net/' . self::USER_ID . '/default_256_256.png',
            $resolved['avatarUrl'],
        );
        self::assertSame('pc', $resolved['profile']['platform']);
        self::assertSame('/siege/v2/profiles/pc/Nordwind', $history[0]['request']->getUri()->getPath());
    }

    public function testRefreshAllPerformsDeltaSyncAndSkipsUnchangedDetails(): void
    {
        $now = strtotime('2026-12-17T20:00:00Z');
        $clock = static function () use (&$now): int {
            return $now;
        };

        $history = [];
        $integration = $this->integration([
            // Lauf 1: config + batch + matches + operators + maps + sessions
            new Response(200, [], json_encode($this->sampleConfig())),
            new Response(200, [], json_encode([$this->sampleProfile(updatedAt: '2026-12-17T19:30:00Z')])),
            new Response(200, [], json_encode([$this->sampleMatch(self::MATCH_1, '2026-12-17T19:20:00Z')])),
            new Response(200, [], json_encode([$this->sampleOperator()])),
            new Response(200, [], json_encode([$this->sampleMap()])),
            new Response(200, [], json_encode([$this->sampleSession()])),
            // Lauf 2 (3h spaeter, unveraendertes Profil): nur batch (config aus Cache, 0 Detail-Calls!)
            new Response(200, [], json_encode([$this->sampleProfile(updatedAt: '2026-12-17T19:30:00Z')])),
            // Lauf 3 (weitere 3h spaeter, neues Match): batch + matches?after=MATCH_1 + operators + maps + sessions
            new Response(200, [], json_encode([$this->sampleProfile(updatedAt: '2026-12-17T23:45:00Z', rp: 2880)])),
            new Response(200, [], json_encode([$this->sampleMatch(self::MATCH_2, '2026-12-17T23:40:00Z')])),
            new Response(200, [], json_encode([$this->sampleOperator()])),
            new Response(200, [], json_encode([$this->sampleMap()])),
            new Response(200, [], json_encode([$this->sampleSession(rp: 2880)])),
        ], $history, $clock);

        $accounts = [['accountId' => self::PROFILE_ID, 'userId' => 'beyond-1']];

        // Lauf 1 (Erst-Sync)
        $integration->refreshAll($accounts);
        self::assertCount(6, $history);

        $stats = $integration->getCachedStats(self::PROFILE_ID);
        self::assertNotNull($stats);
        self::assertSame('Gold II', $stats['rank']['rankName']);
        self::assertSame('#ffe14c', $stats['rank']['tierColor']);
        self::assertSame(0.581, $stats['headshotRate']);
        self::assertCount(1, $stats['matchHistory']);
        self::assertCount(1, $stats['operators']);
        self::assertSame('Ram', $stats['operators'][0]['operatorName']);
        self::assertCount(1, $stats['maps']);
        self::assertSame('Clubhouse', $stats['maps'][0]['mapName']);
        self::assertCount(1, $stats['sessions']);

        // Zu frueher Aufruf (1h spaeter) wird komplett uebersprungen
        $now += 3600;
        $integration->refreshAll($accounts);
        self::assertCount(6, $history);

        // Lauf 2 (nach 3h, unveraendertes Profil -> nur 1 Batch-Call, Details bleiben erhalten)
        $now += 7200;
        $integration->refreshAll($accounts);
        self::assertCount(7, $history);
        $statsAfterIdle = $integration->getCachedStats(self::PROFILE_ID);
        self::assertNotNull($statsAfterIdle);
        self::assertCount(1, $statsAfterIdle['matchHistory']);

        // Lauf 3 (nach weiteren 3h, geaendertes Profil -> incremental matches mit `after=MATCH_1`)
        $now += 10800;
        $integration->refreshAll($accounts);
        self::assertCount(12, $history);

        parse_str($history[8]['request']->getUri()->getQuery(), $matchQuery);
        self::assertSame(self::MATCH_1, $matchQuery['after']);

        $statsAfterUpdate = $integration->getCachedStats(self::PROFILE_ID);
        self::assertNotNull($statsAfterUpdate);
        self::assertCount(2, $statsAfterUpdate['matchHistory']);
        self::assertSame(self::MATCH_2, $statsAfterUpdate['matchHistory'][0]['matchId']);
        self::assertSame(self::MATCH_1, $statsAfterUpdate['matchHistory'][1]['matchId']);
        self::assertSame(2880, $statsAfterUpdate['rank']['rankPoints']);
    }

    public function testMatchDetailEnforcesBeyondOwnershipCachesAndAttachesBeyondUser(): void
    {
        $history = [];
        $integration = $this->integration([
            new Response(200, [], json_encode($this->sampleConfig())),
            new Response(200, [], json_encode([$this->sampleProfile(updatedAt: '2026-12-17T19:30:00Z')])),
            new Response(200, [], json_encode([$this->sampleMatch(self::MATCH_1, '2026-12-17T19:20:00Z')])),
            new Response(200, [], json_encode([$this->sampleOperator()])),
            new Response(200, [], json_encode([$this->sampleMap()])),
            new Response(200, [], json_encode([$this->sampleSession()])),
            new Response(200, [], json_encode($this->sampleMatchDetail(self::MATCH_1))),
        ], $history);

        $accounts = [[
            'accountId' => self::PROFILE_ID,
            'userId' => 'beyond-user-1',
            'displayName' => 'Nordwind',
            'avatarUrl' => 'https://example.test/avatar.png',
        ]];

        $integration->refreshAll($accounts);

        // Fremde Match-ID wird abgewiesen (0 Requests)
        self::assertNull($integration->getMatchDetail('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $accounts));
        self::assertCount(6, $history);

        // Bekannte Match-ID wird geladen und gecacht
        $detail = $integration->getMatchDetail(self::MATCH_1, $accounts);
        self::assertNotNull($detail);
        self::assertSame('Clubhouse', $detail['mapName']);
        self::assertCount(1, $detail['players']);
        self::assertSame('beyond-user-1', $detail['players'][0]['beyondUser']['userId']);
        self::assertCount(1, $detail['rounds']);
        self::assertSame('Ram', $detail['rounds'][0]['players'][0]['operatorName']);
        self::assertCount(7, $history);

        // Zweiter Aufruf kommt aus dem Cache (kein weiterer HTTP-Request)
        $cachedDetail = $integration->getMatchDetail(self::MATCH_1, $accounts);
        self::assertNotNull($cachedDetail);
        self::assertCount(7, $history);
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history
     * @param (callable(): int)|null $clock
     */
    private function integration(array $responses, array &$history = [], ?callable $clock = null): SiegeIntegration
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $http = new Client(['handler' => $stack]);

        $settings = new Settings(
            app: [],
            db: [],
            jwt: [],
            discord: [],
            smtp: [],
            cors: [],
            rate_limit: [],
            pagination: [],
            games: [
                'siege_base_url' => 'https://api.stats.cc/siege',
                'siege_api_key' => 'scc_sk_test',
                'siege_refresh_interval' => 10800,
                'siege_daily_budget' => 155,
                'siege_quota_reserve' => 25,
            ],
        );

        $cache = new GameStatsCache($this->tmpDir, 3600);
        $guard = new SiegeQuotaGuard($cache, dailyBudget: 155, reserve: 25, clock: $clock);
        $client = new SiegeClient(
            settings: $settings,
            logger: new NullLogger(),
            quotaGuard: $guard,
            httpClient: $http,
            sleeper: static function (int $micros): void {},
        );

        return new SiegeIntegration(
            client: $client,
            quotaGuard: $guard,
            cache: $cache,
            logger: new NullLogger(),
            settings: $settings,
            clock: $clock,
        );
    }

    /** @return array<string, mixed> */
    private function sampleConfig(): array
    {
        return [
            'constants' => ['slugs' => ['current_season' => 'vital-signal']],
            'seasons' => [
                'vital-signal' => [
                    'slug' => 'vital-signal',
                    'display' => 'Vital Signal',
                    'year' => 11,
                    'season' => 4,
                    'primary_color' => '#3b6183',
                    'secondary_color' => '#4e80ad',
                ],
            ],
            'rank_tiers' => [
                'gold' => ['slug' => 'gold', 'display' => 'Gold', 'color' => '#ffe14c'],
            ],
            'ranks' => [
                'v7-gold-ii' => [
                    'slug' => 'v7-gold-ii',
                    'display' => 'Gold II',
                    'tier' => 'gold',
                    'min_points' => 2800,
                    'max_points' => 2899,
                ],
            ],
            'operators' => [
                'ram' => ['slug' => 'ram', 'display' => 'Ram', 'side' => 'attacker', 'color' => '#d9534f', 'ctu' => 'reu'],
            ],
            'operator_sides' => [
                'attacker' => ['slug' => 'attacker', 'display' => 'Angreifer'],
            ],
            'ctus' => [
                'reu' => ['slug' => 'reu', 'display' => 'REU'],
            ],
            'maps' => [
                'club-house' => ['slug' => 'club-house', 'display' => 'Clubhouse'],
            ],
            'playlists' => [
                'ranked' => ['slug' => 'ranked', 'display' => 'Ranked'],
            ],
            'modes' => [
                'ranked-bomb' => ['slug' => 'ranked-bomb', 'display' => 'Bombe'],
            ],
            'profile_match_outcomes' => [
                'win' => ['slug' => 'win', 'display' => 'Sieg'],
            ],
            'end_game_reasons' => [
                'finished' => ['slug' => 'finished', 'display' => 'Beendet'],
            ],
            'round_end_reasons' => [
                'defused' => ['slug' => 'defused', 'display' => 'Entschärft'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function sampleProfile(string $updatedAt, int $rp = 2845): array
    {
        return [
            'id' => self::PROFILE_ID,
            'user_id' => self::USER_ID,
            'username' => 'Nordwind',
            'platform' => 'pc',
            'level' => 312,
            'hs' => 58.1,
            'avatar_url' => null,
            'updated_at' => $updatedAt,
            'last_played_at' => $updatedAt,
            'ranked_season_records' => [
                'vital-signal' => [
                    'season' => 'vital-signal',
                    'rank' => 'v7-gold-ii',
                    'rank_points' => $rp,
                    'max_rank' => 'v7-gold-ii',
                    'max_rank_points' => $rp,
                ],
            ],
            'ranked_solo_season_records' => [],
            'season_mode_records' => [
                'vital-signal' => [
                    'ranked-bomb' => [
                        'season' => 'vital-signal',
                        'mode' => 'ranked-bomb',
                        'matches' => 20,
                        'wins' => 12,
                        'losses' => 8,
                        'draws' => 0,
                        'abandons' => 0,
                        'kills' => 120,
                        'deaths' => 100,
                        'assists' => 30,
                        'headshots' => 60,
                        'kd' => 1.2,
                        'wr' => 60.0,
                        'kpm' => 6.0,
                    ],
                ],
            ],
            'bans' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function sampleMatch(string $matchId, string $endedAt): array
    {
        return [
            'id' => $matchId,
            'datacenter' => 'eu-central-1',
            'playlist' => 'ranked',
            'mode' => 'ranked-bomb',
            'map' => 'club-house',
            'end_reason' => 'finished',
            'scores' => [4, 2],
            'started_at' => '2026-12-17T19:00:00Z',
            'ended_at' => $endedAt,
            'player_summary' => [
                'profile_id' => self::PROFILE_ID,
                'username' => 'Nordwind',
                'team' => 0,
                'outcome' => 'win',
                'rounds' => 6,
                'round_wins' => 4,
                'round_losses' => 2,
                'kills' => 8,
                'deaths' => 4,
                'assists' => 2,
                'headshots' => 5,
                'opening_kills' => 2,
                'opening_deaths' => 1,
                'clutch_1v1_wins' => 1,
            ],
            'ranked_session' => [
                'created_at' => $endedAt,
                'rank' => 'v7-gold-ii',
                'rank_points' => 2845,
                'rank_points_delta' => 28,
                'wins' => 1,
                'losses' => 0,
                'abandons' => 0,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function sampleOperator(): array
    {
        return [
            'operator' => 'ram',
            'rounds_played' => 45,
            'wins' => 27,
            'losses' => 18,
            'kills' => 40,
            'deaths' => 32,
            'assists' => 10,
            'headshots' => 22,
            'opening_kills' => 6,
            'opening_deaths' => 4,
            'clutch_1v1_wins' => 2,
            'clutch_1v1_losses' => 1,
            'kills_2k' => 5,
            'kills_3k' => 2,
            'kills_4k' => 0,
            'kills_5k' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private function sampleMap(): array
    {
        return [
            'map' => 'club-house',
            'matches_played' => 10,
            'wins' => 6,
            'losses' => 4,
            'draws' => 0,
            'abandons' => 0,
            'rounds' => 62,
            'round_wins' => 36,
            'round_losses' => 26,
            'kills' => 58,
            'deaths' => 48,
            'assists' => 14,
            'headshots' => 30,
            'playtime' => 12400,
            'clutch_wins' => 2,
            'opening_kills' => 9,
            'opening_deaths' => 7,
        ];
    }

    /** @return array<string, mixed> */
    private function sampleSession(int $rp = 2845): array
    {
        return [
            'created_at' => '2026-12-17T19:20:00Z',
            'rank' => 'v7-gold-ii',
            'rank_points' => $rp,
            'rank_points_delta' => 28,
            'wins' => 2,
            'losses' => 1,
            'abandons' => 0,
        ];
    }

    /** @return array<string, mixed> */
    private function sampleMatchDetail(string $matchId): array
    {
        return [
            'id' => $matchId,
            'datacenter' => 'eu-central-1',
            'playlist' => 'ranked',
            'mode' => 'ranked-bomb',
            'map' => 'club-house',
            'end_reason' => 'finished',
            'scores' => [4, 2],
            'started_at' => '2026-12-17T19:00:00Z',
            'ended_at' => '2026-12-17T19:20:00Z',
            'profiles' => [
                [
                    'id' => self::PROFILE_ID,
                    'username' => 'Nordwind',
                    'ranked_session' => $this->sampleSession(),
                ],
            ],
            'player_summaries' => [
                [
                    'profile_id' => self::PROFILE_ID,
                    'username' => 'Nordwind',
                    'team' => 0,
                    'outcome' => 'win',
                    'kills' => 8,
                    'deaths' => 4,
                    'assists' => 2,
                    'headshots' => 5,
                    'rounds' => 6,
                    'opening_kills' => 2,
                    'opening_deaths' => 1,
                    'clutch_1v1_wins' => 1,
                    'kills_2k' => 1,
                    'kills_3k' => 0,
                    'kills_4k' => 0,
                    'kills_5k' => 0,
                ],
            ],
            'rounds' => [
                [
                    'index' => 0,
                    'winner_team' => 0,
                    'end_reason' => 'defused',
                    'scores' => [1, 0],
                    'player_summaries' => [
                        [
                            'profile_id' => self::PROFILE_ID,
                            'operator' => 'ram',
                            'kills' => 2,
                            'deaths' => 0,
                            'assists' => 1,
                            'headshots' => 1,
                            'outcome' => 'win',
                            'clutch' => 0,
                        ],
                    ],
                ],
            ],
        ];
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
