<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\MinecraftStatsPolicy;
use Sinclear\Api\Services\Minecraft\MinecraftActivityQuery;
use Sinclear\Api\Services\Minecraft\MinecraftActivityService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionsQuery;
use Sinclear\Api\Services\Minecraft\MinecraftUuid;

/**
 * JWT-geschuetzte Lese-Endpoints fuer abgeschlossene Minecraft-Sessions.
 */
final readonly class MinecraftSessionController
{
    public function __construct(
        private MinecraftSessionService $service,
        private MinecraftActivityService $activityService,
        private MinecraftStatsPolicy $policy,
    ) {}

    /**
     * @param array<string, string> $args
     */
    public function playerSessions(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $request->getAttribute(AuthenticatedUser::class);
        if (!$user instanceof AuthenticatedUser) {
            throw new \RuntimeException('Authentication required');
        }
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $uuid = MinecraftUuid::normalize($args['uuid'] ?? null);
        if ($uuid === null) {
            return ResponseFactory::json(['error' => 'invalid_uuid'], 400, $response);
        }

        try {
            $query = MinecraftSessionsQuery::fromQueryParams($request->getQueryParams(), 3, 50);
        } catch (InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
        }

        return ResponseFactory::json($this->service->playerSessions($uuid, $query), 200, $response);
    }

    public function recentSessions(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $user = $request->getAttribute(AuthenticatedUser::class);
        if (!$user instanceof AuthenticatedUser) {
            throw new \RuntimeException('Authentication required');
        }
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $query = MinecraftSessionsQuery::fromQueryParams($request->getQueryParams(), 20, 100);
        } catch (InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
        }

        return ResponseFactory::json($this->service->recentSessions($query), 200, $response);
    }

    public function activity(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $user = $request->getAttribute(AuthenticatedUser::class);
        if (!$user instanceof AuthenticatedUser) {
            throw new \RuntimeException('Authentication required');
        }
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $query = MinecraftActivityQuery::fromQueryParams($request->getQueryParams());
        } catch (InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
        }

        return ResponseFactory::json($this->activityService->activity($query), 200, $response);
    }
}
