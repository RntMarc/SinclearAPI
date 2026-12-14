<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Middleware\MinecraftIngestMiddleware;
use Sinclear\Api\Security\Policy\MinecraftIngestPolicy;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementIngestService;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementValidator;
use Sinclear\Api\Services\Minecraft\MinecraftIngestService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionIngestService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionValidator;
use Sinclear\Api\Services\Minecraft\MinecraftSnapshotValidator;
use Sinclear\Api\Services\Minecraft\MinecraftValidationException;

final readonly class MinecraftIngestController
{
    public function __construct(
        private MinecraftSnapshotValidator $validator,
        private MinecraftIngestService $service,
        private MinecraftSessionValidator $sessionValidator,
        private MinecraftSessionIngestService $sessionService,
        private MinecraftAdvancementValidator $advancementValidator,
        private MinecraftAdvancementIngestService $advancementService,
        private MinecraftIngestPolicy $policy,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, string> $args
     */
    public function ingest(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        return $this->handle(
            request: $request,
            response: $response,
            validator: fn (array $payload): array => $this->validator->validate($payload),
            service: fn (array $normalized): array => $this->service->ingest($normalized),
            logContext: 'stats',
        );
    }

    /**
     * @param array<string, string> $args
     */
    public function ingestSessions(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        return $this->handle(
            request: $request,
            response: $response,
            validator: fn (array $payload): array => $this->sessionValidator->validate($payload),
            service: fn (array $normalized): array => $this->sessionService->ingest($normalized),
            logContext: 'sessions',
        );
    }

    /**
     * @param array<string, string> $args
     */
    public function ingestAdvancements(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        return $this->handle(
            request: $request,
            response: $response,
            validator: fn (array $payload): array => $this->advancementValidator->validate($payload),
            service: fn (array $normalized): array => $this->advancementService->ingest($normalized),
            logContext: 'advancements',
        );
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $validator
     * @param callable(array<string, mixed>): array<string, mixed> $service
     */
    private function handle(
        ServerRequestInterface $request,
        ResponseInterface $response,
        callable $validator,
        callable $service,
        string $logContext,
    ): ResponseInterface {
        if (!$this->policy->canIngest($request->getAttribute(MinecraftIngestMiddleware::ATTRIBUTE) === true)) {
            return ResponseFactory::json(['error' => 'unauthorized'], 401, $response);
        }

        $payload = json_decode((string) $request->getBody(), true);
        if (!is_array($payload)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $normalized = $validator($payload);
        } catch (MinecraftValidationException $e) {
            $body = ['error' => $e->errorCode];
            if ($e->details !== []) {
                $body['details'] = $e->details;
            }
            return ResponseFactory::json($body, 400, $response);
        }

        try {
            $result = $service($normalized);
        } catch (\Throwable $e) {
            $this->logger->error('[MinecraftIngest] processing failed', [
                'context' => $logContext,
                'exception' => $e,
            ]);
            return ResponseFactory::json(['error' => 'internal_error'], 500, $response);
        }

        return ResponseFactory::json($result, 200, $response);
    }
}
