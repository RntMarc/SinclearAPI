<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers\AdminApi;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\OnFireService;

final readonly class AdminApiOnFireController
{
    use AdminApiConcern;

    public function __construct(
        private OnFireService $onFireService,
        private AdminAuditService $auditService,
    ) {}

    /**
     * GET /admin-api/on-fire
     */
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        return ResponseFactory::json(
            ['data' => $this->onFireService->getAdminOverview()],
            200,
            $response,
        );
    }

    /**
     * PUT /admin-api/on-fire/config
     */
    public function updateConfig(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $config = $this->onFireService->updateConfig($this->parsedBody($request), $user->id);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        $this->auditService->record($user, 'update', 'on_fire_config', 'default', $request);

        return ResponseFactory::json(['data' => $config], 200, $response);
    }

    /**
     * PUT /admin-api/on-fire/rules/{actionKey}
     *
     * @param array<string, string> $args
     */
    public function updateRule(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        $actionKey = (string) ($args['actionKey'] ?? '');

        try {
            $rule = $this->onFireService->updateRule($actionKey, $this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        $this->auditService->record($user, 'update', 'on_fire_rule', $actionKey, $request);

        return ResponseFactory::json(['data' => $rule], 200, $response);
    }

    private function errorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'rule_not_found' => 404,
            'invalid_enabled',
            'invalid_min_active_mode',
            'invalid_timezone',
            'invalid_retention_days',
            'invalid_level_thresholds',
            'invalid_points',
            'invalid_daily_max_count',
            'invalid_scope',
            'invalid_cooldown_seconds',
            'no_fields_to_update' => 400,
            default => 500,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }
}
