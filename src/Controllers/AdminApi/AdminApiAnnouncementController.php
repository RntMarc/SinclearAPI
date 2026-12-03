<?php

declare(strict_types=1);

namespace Sinclear\Api\Controllers\AdminApi;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\AnnouncementService;

/**
 * Admin-JSON-API fuer Ankuendigungen (Step-up-Token fuer Schreibzugriffe).
 */
final readonly class AdminApiAnnouncementController
{
    use AdminApiConcern;

    public function __construct(
        private AnnouncementService $announcements,
        private AdminAuditService $auditService,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        return ResponseFactory::json(
            ['data' => $this->announcements->listAllForAdmin()],
            200,
            $response,
        );
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $announcement = $this->announcements->create(
                $this->parsedBody($request),
                $user->id,
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        $this->auditService->record(
            $user,
            'create',
            'announcement',
            (string) $announcement['id'],
            $request,
        );

        return ResponseFactory::json(['data' => $announcement], 201, $response);
    }

    public function update(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        try {
            $announcement = $this->announcements->update(
                (string) $args['id'],
                $this->parsedBody($request),
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        $this->auditService->record(
            $user,
            'update',
            'announcement',
            (string) $args['id'],
            $request,
        );

        return ResponseFactory::json(['data' => $announcement], 200, $response);
    }

    public function delete(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);

        if (!$this->announcements->delete((string) $args['id'])) {
            return ResponseFactory::json(['error' => 'announcement_not_found'], 404, $response);
        }

        $this->auditService->record(
            $user,
            'delete',
            'announcement',
            (string) $args['id'],
            $request,
        );

        return ResponseFactory::noContent($response);
    }

    private function errorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'announcement_not_found' => 404,
            'title_required',
            'title_too_long',
            'text_required',
            'text_too_long',
            'invalid_severity',
            'invalid_link_url',
            'link_url_too_long',
            'link_label_too_long',
            'invalid_is_active',
            'invalid_valid_from',
            'invalid_valid_until',
            'invalid_validity_window',
            'no_fields_to_update' => 400,
            default => 500,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }
}
