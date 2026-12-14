<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\MinecraftStatsPolicy;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementQuery;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementService;
use Sinclear\Api\Services\Minecraft\MinecraftUuid;

/**
 * JWT-geschuetzte Lese-Endpoints fuer Minecraft-Advancements.
 */
final readonly class MinecraftAdvancementController
{
    public function __construct(
        private MinecraftAdvancementService $service,
        private MinecraftStatsPolicy $policy,
    ) {}

    /**
     * @param array<string, string> $args
     */
    public function playerAdvancements(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $uuid = MinecraftUuid::normalize($args['uuid'] ?? null);
        if ($uuid === null) {
            return ResponseFactory::json(['error' => 'invalid_uuid'], 400, $response);
        }

        try {
            $query = MinecraftAdvancementQuery::fromQueryParams($request->getQueryParams());
        } catch (InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
        }

        return ResponseFactory::json($this->service->playerAdvancements($uuid, $query), 200, $response);
    }

    public function ranking(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        if (!$this->policy->canView($user)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $query = MinecraftAdvancementQuery::fromQueryParams($request->getQueryParams());
        } catch (InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
        }

        return ResponseFactory::json($this->service->ranking($query), 200, $response);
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
