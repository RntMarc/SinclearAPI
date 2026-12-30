<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Controllers\AppController;
use Slim\Psr7\Factory\ResponseFactory as PsrResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AppControllerChangelogsTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/sinclear_app_ctrl_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->tmpDir);
    }

    public function testReturnsSortedFilteredAndLimitedEntries(): void
    {
        file_put_contents(
            $this->tmpDir . '/changelog_history.json',
            json_encode([
                'entries' => [
                    [
                        'version' => '0.15.3',
                        'versionCode' => 100047,
                        'releasedAt' => '2026-12-20T10:00:00Z',
                        'changelog' => ['Old change'],
                    ],
                    [
                        'version' => '0.15.5',
                        'versionCode' => 100049,
                        'releasedAt' => '2026-12-30T22:15:00Z',
                        'changelog' => [' New feature ', '', 'Fix'],
                    ],
                    [
                        'version' => '0.15.4',
                        'versionCode' => 100048,
                        'releasedAt' => null,
                        'changelog' => ['Middle change'],
                    ],
                    [
                        'version' => '0.15.4-dup',
                        'versionCode' => 100048,
                        'releasedAt' => null,
                        'changelog' => ['Duplicate should be ignored'],
                    ],
                    [
                        'version' => '0.15.2',
                        'versionCode' => 100046,
                        'changelog' => [],
                    ],
                ],
            ]),
        );

        $controller = new AppController('https://example.de/downloads', new NullLogger(), $this->tmpDir);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v2/app/changelogs?sinceVersionCode=100047&limit=10')
            ->withQueryParams(['sinceVersionCode' => '100047', 'limit' => '10']);
        $response = $controller->changelogs($request, (new PsrResponseFactory())->createResponse());

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertIsArray($body);
        self::assertCount(2, $body['entries']);
        self::assertSame(100049, $body['entries'][0]['versionCode']);
        self::assertSame(['New feature', 'Fix'], $body['entries'][0]['changelog']);
        self::assertSame('2026-12-30T22:15:00Z', $body['entries'][0]['releasedAt']);
        self::assertSame(100048, $body['entries'][1]['versionCode']);
        self::assertNull($body['entries'][1]['releasedAt']);
    }

    public function testFallsBackToAppVersionJsonWhenHistoryMissing(): void
    {
        file_put_contents(
            $this->tmpDir . '/app_version.json',
            json_encode([
                'version' => '0.15.5',
                'versionCode' => 100049,
                'apkFile' => 'app-release.apk',
                'changelog' => ['Fallback entry'],
            ]),
        );

        $controller = new AppController('https://example.de/downloads', new NullLogger(), $this->tmpDir);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v2/app/changelogs');
        $response = $controller->changelogs($request, (new PsrResponseFactory())->createResponse());

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame([
            [
                'version' => '0.15.5',
                'versionCode' => 100049,
                'releasedAt' => null,
                'changelog' => ['Fallback entry'],
            ],
        ], $body['entries']);
    }

    public function testReturnsEmptyListWhenNoFilesExist(): void
    {
        $controller = new AppController('https://example.de/downloads', new NullLogger(), $this->tmpDir);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v2/app/changelogs');
        $response = $controller->changelogs($request, (new PsrResponseFactory())->createResponse());

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(['entries' => []], $body);
    }
}
