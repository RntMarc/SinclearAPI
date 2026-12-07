<?php

namespace Sinclear\Api\Controllers\AdminApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Repository\FeedbackCommentRepository;
use Sinclear\Api\Repository\FeedbackSuggestionRepository;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\FeedbackService;

final readonly class AdminApiFeedbackController
{
    use AdminApiConcern;

    public function __construct(
        private FeedbackService $feedbackService,
        private FeedbackSuggestionRepository $suggestionRepo,
        private FeedbackCommentRepository $commentRepo,
        private AdminAuditService $auditService,
    ) {}

    public function deleteSuggestion(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = (string) $args['id'];

        if ($this->suggestionRepo->findById($id) === null) {
            return ResponseFactory::noContent($response);
        }

        $this->feedbackService->deleteSuggestion($id, $user->id, true);
        $this->auditService->record($user, 'delete', 'feedback_suggestion', $id, $request);

        return ResponseFactory::noContent($response);
    }

    public function deleteComment(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $suggestionId = (string) $args['suggestionId'];
        $commentId = (string) $args['commentId'];

        $comment = $this->commentRepo->findById($commentId);
        if ($comment === null) {
            return ResponseFactory::noContent($response);
        }

        if ((string) $comment['suggestionId'] !== $suggestionId) {
            return ResponseFactory::json(['error' => 'object_not_found'], 404, $response);
        }

        $this->feedbackService->deleteComment($suggestionId, $commentId, $user->id, true);
        $this->auditService->record($user, 'delete', 'feedback_comment', $commentId, $request);

        return ResponseFactory::noContent($response);
    }
}
