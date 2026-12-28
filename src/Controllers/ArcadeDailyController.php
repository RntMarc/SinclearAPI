<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Middleware\ArcadeSessionMiddleware;
use Sinclear\Api\Services\ArcadeDailyService;

final readonly class ArcadeDailyController
{
    public function __construct(
        private ArcadeDailyService $dailyService,
    ) {}

    public function status(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->requireSession($request);

        try {
            $data = $this->dailyService->status((string) $session['userId'], (string) $session['gameId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    public function start(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->requireSession($request);

        try {
            $data = $this->dailyService->start((string) $session['userId'], (string) $session['gameId']);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    public function saveState(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->requireSession($request);

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $attemptId = isset($body['attemptId']) && is_string($body['attemptId'])
            ? $body['attemptId']
            : '';

        try {
            $data = $this->dailyService->saveState(
                (string) $session['userId'],
                (string) $session['gameId'],
                $attemptId,
                $body['state'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    public function complete(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->requireSession($request);

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $attemptId = isset($body['attemptId']) && is_string($body['attemptId'])
            ? $body['attemptId']
            : '';

        try {
            $data = $this->dailyService->complete(
                (string) $session['userId'],
                (string) $session['gameId'],
                $attemptId,
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    /** @return array<string, mixed> */
    private function requireSession(ServerRequestInterface $request): array
    {
        $session = $request->getAttribute(ArcadeSessionMiddleware::ATTRIBUTE);
        if (!is_array($session)) {
            throw new \RuntimeException('Arcade session required');
        }

        return $session;
    }

    private function errorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'unknown_game', 'daily_attempt_not_found' => 404,
            'not_daily_game' => 400,
            'daily_already_completed', 'daily_not_in_progress', 'daily_expired' => 409,
            'invalid_state' => 400,
            default => 500,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }
}
