<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Middleware\MinecraftChatMiddleware;
use Sinclear\Api\Security\Policy\MinecraftChatPolicy;
use Sinclear\Api\Services\Minecraft\MinecraftChatService;

/**
 * Endpoints fuer die Minecraft-Chat-Bridge (BeyondMC-Plugin).
 *
 * Auth: Authorization: Bearer <MINECRAFT_CHAT_KEY> (geprueft vom globalen
 * MinecraftChatMiddleware, kein JWT). Alle Antworten sind JSON.
 */
final readonly class MinecraftChatController
{
    public function __construct(
        private MinecraftChatService $service,
        private MinecraftChatPolicy $policy,
        private LoggerInterface $logger,
    ) {}

    public function session(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->isAuthenticated($request)) {
            return ResponseFactory::json(['error' => 'unauthorized'], 401, $response);
        }

        $body = $this->decodeBody($request);
        if ($body === null) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        $playerUuid = $body['playerUuid'] ?? null;
        if (!is_string($playerUuid) || trim($playerUuid) === '') {
            return ResponseFactory::json(['error' => 'invalid_request'], 400, $response);
        }

        try {
            $result = $this->service->session($playerUuid);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e, $response);
        }

        return ResponseFactory::json($result, 200, $response);
    }

    public function read(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->isAuthenticated($request)) {
            return ResponseFactory::json(['error' => 'unauthorized'], 401, $response);
        }

        $body = $this->decodeBody($request);
        if ($body === null) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        $playerUuid = $body['playerUuid'] ?? null;
        $conversationId = $body['conversationId'] ?? null;
        $seq = $body['seq'] ?? null;

        if (!is_string($playerUuid) || trim($playerUuid) === ''
            || !is_string($conversationId) || trim($conversationId) === ''
            || !(is_int($seq) || (is_string($seq) && ctype_digit($seq)))) {
            return ResponseFactory::json(['error' => 'invalid_request'], 400, $response);
        }

        try {
            $this->service->markRead($playerUuid, trim($conversationId), (int) $seq);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e, $response);
        }

        return ResponseFactory::noContent($response);
    }

    /**
     * @param array<string, string> $args
     */
    public function conversations(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        if (!$this->isAuthenticated($request)) {
            return ResponseFactory::json(['error' => 'unauthorized'], 401, $response);
        }

        $playerUuid = (string) ($args['uuid'] ?? '');

        try {
            $conversations = $this->service->conversations($playerUuid);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e, $response);
        }

        return ResponseFactory::json(['conversations' => $conversations], 200, $response);
    }

    private function isAuthenticated(ServerRequestInterface $request): bool
    {
        return $this->policy->canAccess(
            $request->getAttribute(MinecraftChatMiddleware::ATTRIBUTE) === true,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeBody(ServerRequestInterface $request): ?array
    {
        $decoded = json_decode((string) $request->getBody(), true);
        return is_array($decoded) ? $decoded : null;
    }

    private function errorResponse(\RuntimeException $e, ResponseInterface $response): ResponseInterface
    {
        $error = $e->getMessage();

        $mapped = match ($error) {
            'invalid_uuid' => ['error' => 'invalid_uuid', 'status' => 400],
            'not_linked' => ['error' => 'not_linked', 'status' => 404],
            'chat_disabled' => ['error' => 'chat_disabled', 'status' => 403],
            'forbidden' => ['error' => 'forbidden', 'status' => 403],
            'rate_limit_exceeded' => ['error' => 'rate_limit_exceeded', 'status' => 429],
            'centrifugo_unavailable' => ['error' => 'centrifugo_unavailable', 'status' => 503],
            default => null,
        };

        if ($mapped === null) {
            $this->logger->error('[MinecraftChat] unexpected error', ['exception' => $e]);
            return ResponseFactory::json(['error' => 'internal_error'], 500, $response);
        }

        $response = ResponseFactory::json(['error' => $mapped['error']], $mapped['status'], $response);
        if ($mapped['status'] === 429) {
            $response = $response->withHeader('Retry-After', '60');
        }
        return $response;
    }
}
