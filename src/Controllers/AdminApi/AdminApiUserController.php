<?php

namespace Sinclear\Api\Controllers\AdminApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\AdminUserService;

final readonly class AdminApiUserController
{
    use AdminApiConcern;

    private const array ERROR_MAP = [
        'email_required' => ['error' => 'email_required', 'status' => 400],
        'invalid_email' => ['error' => 'invalid_email', 'status' => 400],
        'invalid_discord_id' => ['error' => 'invalid_discord_id', 'status' => 400],
        'email_already_exists' => ['error' => 'email_already_exists', 'status' => 409],
        'discord_id_already_exists' => ['error' => 'discord_id_already_exists', 'status' => 409],
    ];

    public function __construct(
        private AdminUserService $adminUserService,
        private AdminAuditService $auditService,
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

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $admin = $this->requireUser($request);
        $body = $this->parsedBody($request);

        $rawEmail = $body['email'] ?? null;
        if (!is_string($rawEmail)) {
            return ResponseFactory::json(
                ['error' => $rawEmail === null ? 'email_required' : 'invalid_email'],
                400,
                $response,
            );
        }

        $rawDiscordId = $body['discordId'] ?? null;
        if ($rawDiscordId !== null && !is_string($rawDiscordId)) {
            return ResponseFactory::json(['error' => 'invalid_discord_id'], 400, $response);
        }

        try {
            $created = $this->adminUserService->createUser($rawEmail, $rawDiscordId);
            $this->auditService->record($admin, 'create', 'user', (string) $created['id'], $request);
            return ResponseFactory::json(['data' => $created], 201, $response);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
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

    private function errorResponse(string $message, ResponseInterface $response): ResponseInterface
    {
        $mapped = self::ERROR_MAP[$message] ?? null;
        if ($mapped !== null) {
            return ResponseFactory::json(['error' => $mapped['error']], $mapped['status'], $response);
        }

        return ResponseFactory::json(['error' => 'internal_error'], 500, $response);
    }
}
