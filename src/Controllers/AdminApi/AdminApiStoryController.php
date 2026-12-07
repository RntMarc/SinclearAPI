<?php

namespace Sinclear\Api\Controllers\AdminApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Services\AdminAuditService;

final readonly class AdminApiStoryController
{
    use AdminApiConcern;

    public function __construct(
        private StoryRepository $storyRepo,
        private AdminAuditService $auditService,
    ) {}

    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = (string) $args['id'];

        if ($this->storyRepo->findById($id) === null) {
            return ResponseFactory::noContent($response);
        }

        $this->storyRepo->delete($id);
        $this->auditService->record($user, 'delete', 'story', $id, $request);

        return ResponseFactory::noContent($response);
    }
}
