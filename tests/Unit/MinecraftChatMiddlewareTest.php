<?php

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Sinclear\Api\Middleware\MinecraftChatMiddleware;
use Sinclear\Api\Services\RateLimiter;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

class MinecraftChatMiddlewareTest extends TestCase
{
    private const string CHAT_KEY = 'test-minecraft-chat-key';
    private const string PATH_SESSION = '/api/v2/minecraft/chat/session';

    private string $rateLimitDir;

    protected function setUp(): void
    {
        $this->rateLimitDir = sys_get_temp_dir() . '/sinclear_chat_middleware_test_' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->rateLimitDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->rateLimitDir);
    }

    private function middleware(
        string $configuredKey = self::CHAT_KEY,
        int $maxBodyBytes = 1024,
        int $rateLimitPerMinute = 10,
        int $invalidKeyLimit = 5,
    ): MinecraftChatMiddleware {
        return new MinecraftChatMiddleware(
            chatKey: $configuredKey,
            maxBodyBytes: $maxBodyBytes,
            rateLimitPerMinute: $rateLimitPerMinute,
            invalidKeyRateLimitPerMinute: $invalidKeyLimit,
            rateLimiter: new RateLimiter($this->rateLimitDir),
            logger: new NullLogger(),
        );
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public ?ServerRequestInterface $request = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;
                return new Response(200);
            }
        };
    }

    private function request(
        string $method = 'POST',
        string $path = self::PATH_SESSION,
        ?string $key = self::CHAT_KEY,
        string $body = '{"playerUuid":"ca48cfb5-bfcb-4f25-bbbf-966cb5892c80"}',
    ): ServerRequestInterface {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $path)
            ->withBody((new \Slim\Psr7\Factory\StreamFactory())->createStream($body));
        if ($key !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $key);
        }
        return $request;
    }

    public function testValidKeyPassesThroughAndMarksAuthenticated(): void
    {
        $handler = $this->handler();
        $response = $this->middleware()->process($this->request(), $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($handler->request?->getAttribute(MinecraftChatMiddleware::ATTRIBUTE));
    }

    public function testMissingKeyReturns401Unauthorized(): void
    {
        $handler = $this->handler();
        $response = $this->middleware()->process($this->request(key: null), $handler);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('unauthorized', json_decode((string) $response->getBody(), true)['error']);
        $this->assertNull($handler->request);
    }

    public function testWrongKeyReturns401InvalidKey(): void
    {
        $handler = $this->handler();
        $response = $this->middleware()->process($this->request(key: 'wrong'), $handler);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('invalid_key', json_decode((string) $response->getBody(), true)['error']);
        $this->assertNull($handler->request);
    }

    public function testUnconfiguredKeyReturns503IngestDisabled(): void
    {
        $handler = $this->handler();
        $response = $this->middleware(configuredKey: '')->process($this->request(), $handler);

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('ingest_disabled', json_decode((string) $response->getBody(), true)['error']);
        $this->assertNull($handler->request);
    }

    public function testOversizedBodyReturns413(): void
    {
        $handler = $this->handler();
        $response = $this->middleware(maxBodyBytes: 16)->process($this->request(body: str_repeat('x', 32)), $handler);

        $this->assertSame(413, $response->getStatusCode());
        $this->assertSame('payload_too_large', json_decode((string) $response->getBody(), true)['error']);
        $this->assertNull($handler->request);
    }

    public function testNonChatPathPassesWithoutKey(): void
    {
        $handler = $this->handler();
        $response = $this->middleware()->process(
            $this->request(path: '/api/v2/minecraft/stats', key: null),
            $handler,
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($handler->request?->getAttribute(MinecraftChatMiddleware::ATTRIBUTE));
    }

    public function testRateLimitPerKeyReturns429WithRetryAfter(): void
    {
        $middleware = $this->middleware(rateLimitPerMinute: 1);
        $this->assertSame(200, $middleware->process($this->request(), $this->handler())->getStatusCode());

        $response = $middleware->process($this->request(), $this->handler());
        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('rate_limited', json_decode((string) $response->getBody(), true)['error']);
        $this->assertSame('60', $response->getHeaderLine('Retry-After'));
    }

    public function testInvalidKeyAttemptsPerIpAreLimited(): void
    {
        $middleware = $this->middleware(invalidKeyLimit: 1);
        $this->assertSame(401, $middleware->process($this->request(key: 'wrong'), $this->handler())->getStatusCode());

        $response = $middleware->process($this->request(key: 'wrong'), $this->handler());
        $this->assertSame(429, $response->getStatusCode());
    }

    public function testConversationsGetPathIsProtected(): void
    {
        $handler = $this->handler();
        $response = $this->middleware()->process(
            $this->request(
                method: 'GET',
                path: '/api/v2/minecraft/chat/players/ca48cfb5-bfcb-4f25-bbbf-966cb5892c80/conversations',
                body: '',
            ),
            $handler,
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($handler->request?->getAttribute(MinecraftChatMiddleware::ATTRIBUTE));
    }
}
