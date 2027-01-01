<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\DoomlingsPolicy;
use Sinclear\Api\Services\Doomlings\DoomlingsMatchService;
use Sinclear\Api\Services\Doomlings\DoomlingsPackService;
use Sinclear\Api\Services\Doomlings\DoomlingsTabletopService;

/**
 * Authenticated HTTP controller for Doomlings:
 * - Protected card catalog, cache-generation metadata, and card/asset images
 * - Online multiplayer matches (live & async)
 * - Tabletop Score Calculator & unified Career statistics
 */
final readonly class DoomlingsController
{
    public function __construct(
        private DoomlingsPackService $packService,
        private DoomlingsMatchService $matchService,
        private DoomlingsTabletopService $tabletopService,
        private DoomlingsPolicy $policy,
    ) {}

    // -------------------------------------------------------------------------
    // Card Pack, Compendium & Protected Image Delivery
    // -------------------------------------------------------------------------

    public function packMeta(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json(['data' => $this->packService->getPackMeta()], 200, $response)
            ->withHeader('Cache-Control', 'no-cache, private');
    }

    public function listCards(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json(['data' => $this->packService->getCatalog()], 200, $response)
            ->withHeader('Cache-Control', 'no-cache, private');
    }

    /** @param array<string, string> $args */
    public function cardImage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $query = $request->getQueryParams();
        $variant = is_string($query['variant'] ?? null) && $query['variant'] === 'thumb' ? 'thumb' : 'full';

        try {
            $img = $this->packService->getCardImage((string) ($args['cardKey'] ?? ''), $variant);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return $this->binaryImageResponse($request, $response, $img);
    }

    /** @param array<string, string> $args */
    public function assetImage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $img = $this->packService->getAssetImage((string) ($args['assetKey'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return $this->binaryImageResponse($request, $response, $img);
    }

    // -------------------------------------------------------------------------
    // Online Multiplayer Matches (Live & Async)
    // -------------------------------------------------------------------------

    public function listMatches(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $q = $request->getQueryParams();
        $filter = is_string($q['filter'] ?? null) ? $q['filter'] : 'mine';
        $page = max(1, (int) ($q['page'] ?? 1));
        $limit = min(50, max(1, (int) ($q['limit'] ?? 20)));

        return ResponseFactory::json($this->matchService->listMatches($user, $filter, $page, $limit), 200, $response);
    }

    public function createMatch(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $detail = $this->matchService->createLobby($user, $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 201, $response);
    }

    /** @param array<string, string> $args */
    public function getMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $detail = $this->matchService->getMatchDetail($user, (string) ($args['matchId'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function joinMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $detail = $this->matchService->joinLobby($user, (string) ($args['matchId'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function declineMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $this->matchService->declineLobby($user, (string) ($args['matchId'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => ['declined' => true]], 200, $response);
    }

    /** @param array<string, string> $args */
    public function leaveMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $this->matchService->leaveLobby($user, (string) ($args['matchId'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => ['left' => true]], 200, $response);
    }

    /** @param array<string, string> $args */
    public function inviteMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body) || !isset($body['userIds']) || !is_array($body['userIds'])) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }
        $ids = array_values(array_filter($body['userIds'], static fn(mixed $v): bool => is_string($v)));

        try {
            $detail = $this->matchService->inviteUsers($user, (string) ($args['matchId'] ?? ''), $ids);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function startMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $detail = $this->matchService->startMatch($user, (string) ($args['matchId'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function applyAction(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $detail = $this->matchService->applyAction($user, (string) ($args['matchId'] ?? ''), $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $detail], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $this->matchService->deleteMatch($user, (string) ($args['matchId'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return $response->withStatus(204);
    }

    // -------------------------------------------------------------------------
    // Tabletop Score Calculator & Career Stats (/games/doomlings/...)
    // -------------------------------------------------------------------------

    public function scorePreview(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $result = $this->tabletopService->previewScores($body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $result], 200, $response);
    }

    public function listTabletopMatches(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        return ResponseFactory::json($this->tabletopService->listMatches($request->getQueryParams()), 200, $response);
    }

    public function createTabletopMatch(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $match = $this->tabletopService->createMatch($user, $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $match], 201, $response);
    }

    /** @param array<string, string> $args */
    public function getTabletopMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $match = $this->tabletopService->getMatch((string) ($args['matchId'] ?? ''));
        if ($match === null) {
            return ResponseFactory::json(['error' => 'match_not_found'], 404, $response);
        }
        return ResponseFactory::json(['data' => $match], 200, $response);
    }

    /** @param array<string, string> $args */
    public function updateTabletopMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return ResponseFactory::json(['error' => 'invalid_json'], 400, $response);
        }

        try {
            $match = $this->tabletopService->updateMatch($user, (string) ($args['matchId'] ?? ''), $body);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $match], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteTabletopMatch(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $this->tabletopService->deleteMatch($user, (string) ($args['matchId'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return $response->withStatus(204);
    }

    public function leaderboard(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        return ResponseFactory::json(['data' => $this->tabletopService->leaderboard($request->getQueryParams())], 200, $response);
    }

    /** @param array<string, string> $args */
    public function userStats(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $userId = (string) ($args['userId'] ?? '');
        return ResponseFactory::json(['data' => $this->tabletopService->userStats($userId, $request->getQueryParams())], 200, $response);
    }

    public function compare(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $q = $request->getQueryParams();
        $ids = array_values(array_filter(explode(',', (string) ($q['userIds'] ?? ''))));
        if (count($ids) !== 2) {
            return ResponseFactory::json(['error' => 'two_user_ids_required'], 400, $response);
        }

        try {
            $data = $this->tabletopService->compare($ids[0], $ids[1], $q);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /** @param array{bytes: string, mime: string, etag: string, cacheGeneration: int} $img */
    private function binaryImageResponse(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $img,
    ): ResponseInterface {
        $ifNoneMatch = trim($request->getHeaderLine('If-None-Match'));
        if ($ifNoneMatch !== '' && $ifNoneMatch === $img['etag']) {
            return $response
                ->withStatus(304)
                ->withHeader('ETag', $img['etag'])
                ->withHeader('X-Doomlings-Cache-Generation', (string) $img['cacheGeneration'])
                ->withHeader('Cache-Control', 'private, max-age=31536000, immutable');
        }

        $response->getBody()->write($img['bytes']);
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', $img['mime'])
            ->withHeader('Content-Length', (string) strlen($img['bytes']))
            ->withHeader('ETag', $img['etag'])
            ->withHeader('X-Doomlings-Cache-Generation', (string) $img['cacheGeneration'])
            ->withHeader('Cache-Control', 'private, max-age=31536000, immutable');
    }

    private function errorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'match_not_found', 'card_not_found', 'image_not_found', 'asset_not_found' => 404,
            'forbidden', 'not_a_participant', 'not_your_turn', 'not_your_prompt', 'not_your_play_when' => 403,
            'version_conflict', 'match_already_started', 'match_already_finished', 'match_not_active', 'lobby_full' => 409,
            default => 400,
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
