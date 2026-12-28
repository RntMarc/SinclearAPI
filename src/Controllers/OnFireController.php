<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Services\OnFireService;

final readonly class OnFireController
{
    public function __construct(
        private OnFireService $onFireService,
    ) {}

    /**
     * GET /on-fire/status?ids[]=...&ids[]=...
     *
     * Bulk status lookup for visible avatars. Returns only active (non-expired)
     * users with their current level (1..10) and expiry timestamp (UTC RFC 3339).
     */
    public function statusBulk(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        $params = $request->getQueryParams();
        $ids = $params['ids'] ?? [];
        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }
        if (!is_array($ids) || $ids === []) {
            return ResponseFactory::json(['error' => 'ids_required'], 400, $response);
        }

        $statuses = $this->onFireService->getStatusBulk(array_values($ids));
        return ResponseFactory::json(['data' => $statuses], 200, $response);
    }

    /**
     * GET /on-fire/me
     *
     * Returns the authenticated user's own On Fire status, today's points,
     * next level target, thresholds, and rule breakdown.
     */
    public function me(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        return ResponseFactory::json(['data' => $this->onFireService->getMe($user->id)], 200, $response);
    }

    /**
     * POST /on-fire/visit
     *
     * Explicit foreground app visit heartbeat (respects the configured cooldown
     * and daily cap of the `app_visit` rule).
     */
    public function visit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        return ResponseFactory::json(['data' => $this->onFireService->recordVisit($user->id)], 200, $response);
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
