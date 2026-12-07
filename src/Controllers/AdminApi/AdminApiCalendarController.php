<?php

namespace Sinclear\Api\Controllers\AdminApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\CalendarEventService;

final readonly class AdminApiCalendarController
{
    use AdminApiConcern;

    public function __construct(
        private CalendarEventService $calendarEventService,
        private AdminAuditService $auditService,
    ) {}

    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = (string) $args['id'];

        $this->calendarEventService->deleteAsAdmin($id);
        $this->auditService->record($user, 'delete', 'calendar_event', $id, $request);

        return ResponseFactory::noContent($response);
    }
}
