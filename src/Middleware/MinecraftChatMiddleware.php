<?php

declare(strict_types=1);

namespace Sinclear\Api\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\RateLimiter;

/**
 * Sichert die Minecraft-Chat-Bridge-Endpoints unter /api/v2/minecraft/chat
 * (POST /session, POST /read, GET /players/{uuid}/conversations).
 *
 * Verwendet ein eigenes Shared Secret (`MINECRAFT_CHAT_KEY`), das nicht mit
 * `MINECRAFT_INGEST_KEY` geteilt wird: Wer den Chat-Key kennt, kann sich
 * gegenueber Centrifugo als jeder verknuepfte Nutzer ausgeben.
 *
 * Reihenfolge der Pruefungen:
 *   1. Key vorhanden        -> 401 unauthorized (Fehlversuch je IP gezaehlt)
 *   2. Key konfiguriert     -> 503 ingest_disabled
 *   3. Key gueltig          -> 401 invalid_key (Fehlversuche je IP begrenzt)
 *   4. Rate-Limit je Key    -> 429 rate_limited + Retry-After
 *   5. Body-Groesse (POST)  -> 413 payload_too_large
 *
 * Der Key wird nie geloggt. HTTPS erzwingt die globale RequireHttpsMiddleware.
 */
final readonly class MinecraftChatMiddleware implements MiddlewareInterface
{
    public const string ATTRIBUTE = 'minecraft_chat_authenticated';

    private const string PATH_PREFIX = '/api/v2/minecraft/chat';

    public function __construct(
        private string $chatKey,
        private int $maxBodyBytes,
        private int $rateLimitPerMinute,
        private int $invalidKeyRateLimitPerMinute,
        private RateLimiter $rateLimiter,
        private LoggerInterface $logger,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->isChatPath($request)) {
            return $handler->handle($request);
        }

        $providedKey = $this->extractKey($request);

        if ($providedKey === null || $providedKey === '') {
            return $this->rejectInvalidKey($request, 'unauthorized');
        }

        if ($this->chatKey === '') {
            $this->logger->warning('[MinecraftChat] key not configured (chat bridge ingest disabled)');
            return ResponseFactory::json(['error' => 'ingest_disabled'], 503);
        }

        if (!hash_equals($this->chatKey, $providedKey)) {
            return $this->rejectInvalidKey($request, 'invalid_key');
        }

        if (!$this->rateLimiter->isAllowed('minecraft_chat_key', $this->rateLimitPerMinute, 60)) {
            $this->logger->warning('[MinecraftChat] rate limited');
            return $this->rateLimited();
        }

        if ($request->getMethod() === 'POST' && $this->exceedsBodyLimit($request)) {
            $this->logger->warning('[MinecraftChat] payload too large');
            return ResponseFactory::json(['error' => 'payload_too_large'], 413);
        }

        return $handler->handle($request->withAttribute(self::ATTRIBUTE, true));
    }

    private function rejectInvalidKey(ServerRequestInterface $request, string $error): ResponseInterface
    {
        $ip = $this->getClientIp($request);
        $this->logger->warning('[MinecraftChat] invalid key attempt', ['ip' => $ip]);

        if (!$this->rateLimiter->isAllowed('minecraft_chat_ip:' . $ip, $this->invalidKeyRateLimitPerMinute, 60)) {
            return $this->rateLimited();
        }

        return ResponseFactory::json(['error' => $error], 401);
    }

    private function rateLimited(): ResponseInterface
    {
        return ResponseFactory::json(['error' => 'rate_limited'], 429)
            ->withHeader('Retry-After', '60');
    }

    private function isChatPath(ServerRequestInterface $request): bool
    {
        $path = rtrim($request->getUri()->getPath(), '/');
        return $path === self::PATH_PREFIX || str_starts_with($path, self::PATH_PREFIX . '/');
    }

    private function extractKey(ServerRequestInterface $request): ?string
    {
        $auth = $request->getHeaderLine('Authorization');
        if ($auth === '') {
            return null;
        }

        if (str_starts_with($auth, 'Bearer ')) {
            return substr($auth, 7);
        }

        return null;
    }

    private function getClientIp(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        return $serverParams['REMOTE_ADDR'] ?? '127.0.0.1';
    }

    private function exceedsBodyLimit(ServerRequestInterface $request): bool
    {
        $length = trim($request->getHeaderLine('Content-Length'));
        if ($length !== '' && ctype_digit($length) && (int) $length > $this->maxBodyBytes) {
            return true;
        }

        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        // Nur bis max+1 Bytes lesen, damit uebergrosse Bodies nicht vollstaendig
        // in den Speicher gezogen werden.
        $read = '';
        while (strlen($read) <= $this->maxBodyBytes && !$body->eof()) {
            $chunk = $body->read($this->maxBodyBytes + 1 - strlen($read));
            if ($chunk === '') {
                break;
            }
            $read .= $chunk;
        }

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return strlen($read) > $this->maxBodyBytes;
    }
}
