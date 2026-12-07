<?php

namespace Sinclear\Api\Controllers\AdminApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\DirectMessageService;

final readonly class AdminApiChatController
{
    use AdminApiConcern;

    public function __construct(
        private DirectMessageService $messageService,
        private AdminAuditService $auditService,
    ) {}

    public function deleteMessage(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = (string) $args['id'];

        $this->messageService->hardDeleteMessageAsAdmin($id);
        $this->auditService->record($user, 'delete', 'chat_message', $id, $request);

        return ResponseFactory::noContent($response);
    }
}
