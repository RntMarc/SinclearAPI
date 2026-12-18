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
use Sinclear\Api\Services\Minecraft\MinecraftReleaseWatcher;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

final class MinecraftReleaseWatcherTest extends TestCase
{
    private string $stateFile;

    protected function setUp(): void
    {
        $this->stateFile = sys_get_temp_dir() . '/minecraft-release-' . uniqid('', true) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->stateFile)) {
            unlink($this->stateFile);
        }
    }

    public function testFirstRunInitializesStateWithoutMail(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        $watcher = $this->watcher(
            $this->manifestResponse('26.4', '2026-12-08T09:55:40+00:00'),
            $mailer,
        );

        $result = $watcher->checkAndNotify();

        self::assertSame('initialized', $result['status']);
        self::assertSame('26.4', $result['version']);
        $state = json_decode((string) file_get_contents($this->stateFile), true);
        self::assertSame('26.4', $state['notifiedVersion']);
    }

    public function testNewVersionSendsMailAndPersistsOnce(): void
    {
        $this->writeState(['notifiedVersion' => '26.3']);

        $sent = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())
            ->method('send')
            ->willReturnCallback(function (RawMessage $message) use (&$sent): void {
                $sent[] = $message;
            });

        $watcher = $this->watcher(
            $this->manifestResponse('26.4', '2026-12-08T09:55:40+00:00'),
            $mailer,
        );

        $first = $watcher->checkAndNotify();
        self::assertSame('notified', $first['status']);
        self::assertCount(1, $sent);
        $email = $sent[0];
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $email);
        self::assertSame('admin@example.test', $email->getTo()[0]->getAddress());
        self::assertStringContainsString('26.4', (string) $email->getSubject());
        self::assertStringContainsString(
            'tool/minecraft_advancements.py --update',
            (string) $email->getTextBody(),
        );
        self::assertStringContainsString(
            'tool/minecraft_assets.py --build --upload',
            (string) $email->getTextBody(),
        );
        $state = json_decode((string) file_get_contents($this->stateFile), true);
        self::assertSame('26.4', $state['notifiedVersion']);

        $second = $this->watcher(
            $this->manifestResponse('26.4', '2026-12-08T09:55:40+00:00'),
            $mailer,
        )->checkAndNotify();
        self::assertSame('unchanged', $second['status']);
    }

    public function testHttpFailureDoesNotTouchState(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        $watcher = $this->watcher(new Response(500, [], ''), $mailer);

        $result = $watcher->checkAndNotify();

        self::assertSame('fetch_failed', $result['status']);
        self::assertFileDoesNotExist($this->stateFile);
    }

    public function testMailFailureKeepsOldVersion(): void
    {
        $this->writeState(['notifiedVersion' => '26.3']);

        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())
            ->method('send')
            ->willThrowException(new \RuntimeException('smtp down'));

        $watcher = $this->watcher(
            $this->manifestResponse('26.4', '2026-12-08T09:55:40+00:00'),
            $mailer,
        );

        $result = $watcher->checkAndNotify();

        self::assertSame('mail_failed', $result['status']);
        $state = json_decode((string) file_get_contents($this->stateFile), true);
        self::assertSame('26.3', $state['notifiedVersion']);
    }

    public function testMissingAdminEmailIsReportedWithoutMail(): void
    {
        $this->writeState(['notifiedVersion' => '26.3']);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        $watcher = $this->watcher(
            $this->manifestResponse('26.4', '2026-12-08T09:55:40+00:00'),
            $mailer,
            adminEmail: '',
        );

        $result = $watcher->checkAndNotify();

        self::assertSame('no_admin_email', $result['status']);
        $state = json_decode((string) file_get_contents($this->stateFile), true);
        self::assertSame('26.3', $state['notifiedVersion']);
    }

    private function watcher(
        Response $response,
        MailerInterface $mailer,
        string $adminEmail = 'admin@example.test',
    ): MinecraftReleaseWatcher {
        $history = [];
        $mock = new MockHandler([$response]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $settings = new Settings(
            app: [],
            db: [],
            jwt: [],
            discord: [],
            smtp: [
                'from' => 'noreply@example.test',
                'admin_email' => $adminEmail,
            ],
            cors: [],
            rate_limit: [],
            pagination: [],
            minecraft: [
                'version_manifest_url' => 'https://manifest.test/version_manifest_v2.json',
            ],
        );

        return new MinecraftReleaseWatcher(
            $settings,
            $mailer,
            new NullLogger(),
            $this->stateFile,
            $client,
        );
    }

    private function manifestResponse(string $release, string $releaseTime): Response
    {
        return new Response(200, [], json_encode([
            'latest' => ['release' => $release, 'snapshot' => '26.4.1-rc-3'],
            'versions' => [[
                'id' => $release,
                'type' => 'release',
                'releaseTime' => $releaseTime,
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        file_put_contents($this->stateFile, json_encode($state, JSON_THROW_ON_ERROR));
    }
}
