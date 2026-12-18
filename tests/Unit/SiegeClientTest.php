<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Application\Settings;
use Sinclear\Api\Services\Games\GameStatsCache;
use Sinclear\Api\Services\Games\Siege\SiegeApiException;
use Sinclear\Api\Services\Games\Siege\SiegeClient;
use Sinclear\Api\Services\Games\Siege\SiegeQuotaGuard;

final class SiegeClientTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/sinclear-siege-client-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testConfigDoesNotCountAgainstQuota(): void
    {
        $history = [];
        $guard = new SiegeQuotaGuard(new GameStatsCache($this->tmpDir, 3600));
        $client = $this->siegeClient([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['seasons' => []])),
        ], $guard, $history);

        $config = $client->config('de');

        self::assertSame(['seasons' => []], $config);
        self::assertSame(0, $guard->snapshot()['localUsedToday']);
        self::assertSame('scc_sk_test', $history[0]['request']->getHeaderLine('x-api-key'));
        self::assertSame('de', $history[0]['request']->getHeaderLine('x-locale'));
        self::assertSame('/siege/v2/config', $history[0]['request']->getUri()->getPath());
    }

    public function testProfilesBatchPostsJsonAndTracksQuotaHeaders(): void
    {
        $history = [];
        $now = time();
        $guard = new SiegeQuotaGuard(new GameStatsCache($this->tmpDir, 3600), clock: static fn (): int => $now);
        $client = $this->siegeClient([
            new Response(200, [
                'x-quota-limit' => '250',
                'x-quota-remaining' => '240',
                'x-quota-reset' => (string) ($now + 3600),
            ], json_encode([['id' => 'f67508fb-fd32-414e-8c8c-e1dff7b2eb92', 'username' => 'Nordwind']])),
        ], $guard, $history);

        $rows = $client->profilesBatch(['f67508fb-fd32-414e-8c8c-e1dff7b2eb92']);

        self::assertCount(1, $rows);
        self::assertSame('Nordwind', $rows[0]['username']);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('/siege/v2/profiles/batch', $history[0]['request']->getUri()->getPath());
        self::assertSame(1, $guard->snapshot()['localUsedToday']);
        self::assertSame(240, $guard->snapshot()['headerRemaining']);
    }

    public function testRateLimitRetriesButQuotaExceededDoesNot(): void
    {
        $history = [];
        $sleeps = [];
        $guard = new SiegeQuotaGuard(new GameStatsCache($this->tmpDir, 3600));
        $client = $this->siegeClient([
            new Response(429, ['Retry-After' => '1'], json_encode(['kind' => 'rate_limited', 'message' => 'Too many requests'])),
            new Response(200, [], json_encode(['id' => 'f67508fb-fd32-414e-8c8c-e1dff7b2eb92'])),
        ], $guard, $history, $sleeps);

        $profile = $client->profileById('f67508fb-fd32-414e-8c8c-e1dff7b2eb92');
        self::assertNotNull($profile);
        self::assertCount(2, $history);
        self::assertCount(1, $sleeps);

        $history2 = [];
        $sleeps2 = [];
        $client2 = $this->siegeClient([
            new Response(429, ['Retry-After' => '7200'], json_encode(['kind' => 'quota_exceeded', 'message' => 'Quota exceeded'])),
        ], $guard, $history2, $sleeps2);

        try {
            $client2->profileById('f67508fb-fd32-414e-8c8c-e1dff7b2eb92');
            self::fail('Expected SiegeApiException');
        } catch (SiegeApiException $e) {
            self::assertTrue($e->isQuotaExceeded());
            self::assertSame(7200, $e->retryAfter);
        }

        self::assertCount(1, $history2);
        self::assertCount(0, $sleeps2);
        self::assertFalse($guard->canSpendInteractive());
    }

    public function testProfileNotAllowedDoesNotCountTowardQuota(): void
    {
        $history = [];
        $guard = new SiegeQuotaGuard(new GameStatsCache($this->tmpDir, 3600));
        $client = $this->siegeClient([
            new Response(403, [], json_encode(['kind' => 'profile_not_allowed', 'message' => 'Not a test profile'])),
        ], $guard, $history);

        try {
            $client->profileByUsername('OtherPlayer', 'pc');
            self::fail('Expected SiegeApiException');
        } catch (SiegeApiException $e) {
            self::assertTrue($e->isProfileNotAllowed());
        }

        self::assertSame(0, $guard->snapshot()['localUsedToday']);
    }

    /**
     * @param list<Response> $responses
     * @param array<int, array<string, mixed>> $history
     * @param list<int> $sleeps
     */
    private function siegeClient(
        array $responses,
        SiegeQuotaGuard $guard,
        array &$history = [],
        array &$sleeps = [],
    ): SiegeClient {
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
            ],
        );

        return new SiegeClient(
            settings: $settings,
            logger: new NullLogger(),
            quotaGuard: $guard,
            httpClient: $http,
            sleeper: static function (int $micros) use (&$sleeps): void {
                $sleeps[] = $micros;
            },
        );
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
