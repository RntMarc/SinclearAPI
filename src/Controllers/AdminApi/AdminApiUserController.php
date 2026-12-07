<?php

namespace Sinclear\Api\Controllers\AdminApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\AdminUserService;

final readonly class AdminApiUserController
{
    use AdminApiConcern;

    public function __construct(
        private AdminUserService $adminUserService,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        $params = $request->getQueryParams();
        $page = max(1, (int) ($params['page'] ?? 1));
        $limit = min(100, max(1, (int) ($params['limit'] ?? 20)));
        $query = trim((string) ($params['q'] ?? ''));

        $isAdmin = null;
        $rawIsAdmin = $params['isAdmin'] ?? null;
        if ($rawIsAdmin !== null && $rawIsAdmin !== '') {
            $normalized = strtolower(trim((string) $rawIsAdmin));
            if (!in_array($normalized, ['1', '0', 'true', 'false'], true)) {
                return ResponseFactory::json(['error' => 'invalid_is_admin'], 400, $response);
            }
            $isAdmin = $normalized === '1' || $normalized === 'true';
        }

        $result = $this->adminUserService->listSummaries(
            $page,
            $limit,
            $query !== '' ? $query : null,
            $isAdmin,
        );

        return ResponseFactory::json([
            'data' => $result['data'],
            'meta' => $result['meta'],
        ], 200, $response);
    }

    public function detail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);

        $user = $this->adminUserService->getDetail((string) $args['id']);
        if ($user === null) {
            return ResponseFactory::json(['error' => 'user_not_found'], 404, $response);
        }

        return ResponseFactory::json(['data' => $user], 200, $response);
    }
}
