<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\BowlingPolicy;
use Sinclear\Api\Services\BowlingService;
use Sinclear\Api\Support\MediaQuality;

final readonly class BowlingController
{
    public function __construct(
        private BowlingService $service,
        private BowlingPolicy $policy,
    ) {}

    public function listMatches(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $result = $this->service->listMatches($request->getQueryParams());
        return ResponseFactory::json($result, 200, $response);
    }

    public function createMatch(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canCreate($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_body'], 400, $response);
        }

        try {
            $match = $this->service->createMatch($user, $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $match], 201, $response);
    }

    /** @param array<string, string> $args */
    public function getMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $match = $this->service->getMatch((string) ($args['matchId'] ?? ''));
        if ($match === null) {
            return ResponseFactory::json(['error' => 'match_not_found'], 404, $response);
        }

        return ResponseFactory::json(['data' => $match], 200, $response);
    }

    /** @param array<string, string> $args */
    public function updateMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_body'], 400, $response);
        }

        try {
            $match = $this->service->updateMatch($user, (string) ($args['matchId'] ?? ''), $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $match], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $this->service->deleteMatch($user, (string) ($args['matchId'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['deleted' => true], 200, $response);
    }

    /** @param array<string, string> $args */
    public function getMatchPhoto(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $lowData = MediaQuality::isLowData($request);
        $photo = $this->service->getMatchPhoto((string) ($args['matchId'] ?? ''), $lowData);
        if ($photo === null) {
            return ResponseFactory::json(['error' => 'photo_not_found'], 404, $response);
        }

        return ResponseFactory::json(['data' => $photo], 200, $response);
    }

    public function leaderboard(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json($this->service->leaderboard($request->getQueryParams()), 200, $response);
    }

    /** @param array<string, string> $args */
    public function userStats(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $stats = $this->service->getUserStats((string) ($args['userId'] ?? ''), $request->getQueryParams());
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $stats], 200, $response);
    }

    public function compare(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $params = $request->getQueryParams();
        $raw = $params['userIds'] ?? '';
        $userIds = is_string($raw)
            ? array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn (string $s): bool => $s !== '')))
            : [];

        try {
            $data = $this->service->compare($userIds, $params);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    private function errorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'match_not_found', 'user_not_found', 'place_not_found', 'photo_not_found' => 404,
            'forbidden' => 403,
            'photo_too_large' => 413,
            'invalid_body',
            'invalid_played_date',
            'invalid_time',
            'Invalid timezone',
            'invalid_mode',
            'invalid_photo',
            'invalid_photo_mime',
            'invalid_rounds',
            'invalid_entries',
            'invalid_player_identity',
            'duplicate_player_in_round',
            'invalid_entry_mode',
            'invalid_frame_count',
            'invalid_frame_format',
            'invalid_frame_rolls',
            'invalid_roll_symbol',
            'invalid_frame_pins',
            'invalid_split_indices',
            'invalid_total_score',
            'invalid_handicap',
            'invalid_compare_users' => 400,
            default => 500,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }

    private function requireUser(ServerRequestInterface $request): AuthenticatedUser
    {
        $user = $request->getAttribute(AuthenticatedUser::class);
        if (!$user instanceof AuthenticatedUser) {
            throw new \RuntimeException('Authentication required');
        }

        return $user;
    }
}
