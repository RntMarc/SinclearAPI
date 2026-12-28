<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Middleware\ArcadeSessionMiddleware;
use Sinclear\Api\Services\ArcadeProgressService;

final readonly class ArcadeProgressController
{
    public function __construct(
        private ArcadeProgressService $progressService,
    ) {}

    public function list(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $session = $this->requireSession($request);

        return ResponseFactory::json([
            'data' => [
                'levels' => $this->progressService->list(
                    (string) $session['userId'],
                    (string) $session['gameId'],
                ),
            ],
        ], 200, $response);
    }

    /** @param array<string, string> $args */
    public function submit(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $session = $this->requireSession($request);

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        try {
            $level = $this->progressService->submit(
                (string) $session['userId'],
                (string) $session['gameId'],
                (int) $args['boardSize'],
                (int) $args['levelNumber'],
                $body['timeMs'] ?? null,
                $body['moves'] ?? null,
                $body['hintsUsed'] ?? 0,
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $level], 200, $response);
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
            'invalid_board_size', 'invalid_level_number',
            'invalid_time', 'invalid_moves', 'invalid_hints' => 400,
            default => 500,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }
}
