<?php

namespace Sinclear\Api\Controllers\AdminApi;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Repository\FeedPostCommentRepository;
use Sinclear\Api\Repository\FeedPostRepository;
use Sinclear\Api\Repository\ForumMemberRepository;
use Sinclear\Api\Repository\ForumRepository;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\ForumService;

final readonly class AdminApiForumController
{
    use AdminApiConcern;

    private const array ERROR_MAP = [
        'name_required' => ['error' => 'name_required', 'status' => 400],
        'forum_not_found' => ['error' => 'forum_not_found', 'status' => 404],
        'post_not_found' => ['error' => 'post_not_found', 'status' => 404],
        'user_not_found' => ['error' => 'user_not_found', 'status' => 404],
        'already_member' => ['error' => 'already_member', 'status' => 409],
        'not_member' => ['error' => 'not_member', 'status' => 404],
        'invalid_image' => ['error' => 'invalid_image', 'status' => 400],
        'invalid_image_encoding' => ['error' => 'invalid_image_encoding', 'status' => 400],
        'image_too_large' => ['error' => 'image_too_large', 'status' => 400],
        'invalid_image_format' => ['error' => 'invalid_image_format', 'status' => 400],
        'unsupported_image_format' => ['error' => 'unsupported_image_format', 'status' => 400],
        'image_dimensions_too_large' => ['error' => 'image_dimensions_too_large', 'status' => 400],
    ];

    public function __construct(
        private ForumRepository $forumRepo,
        private ForumMemberRepository $forumMemberRepo,
        private FeedPostRepository $postRepo,
        private FeedPostCommentRepository $commentRepo,
        private ForumService $forumService,
        private AdminAuditService $auditService,
    ) {}

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        $result = $this->forumRepo->list(1, 99999);
        $forumIds = array_column($result['data'], 'id');
        $memberCounts = $this->forumMemberRepo->countByForums($forumIds);
        $tripLinked = $this->forumRepo->findTripLinkedForumIds($forumIds);

        $data = array_map(fn(array $f) => [
            'id' => $f['id'],
            'name' => $f['name'],
            'description' => $f['description'] ?? null,
            'image' => $f['image'] ?? null,
            'memberCount' => $memberCounts[$f['id']] ?? 0,
            'isTripLinked' => $tripLinked[$f['id']] ?? false,
            'createdAt' => $f['createdAt'],
            'updatedAt' => $f['updatedAt'] ?? null,
        ], $result['data']);

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    public function detail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);

        try {
            $detail = $this->forumService->getForumAdminDetail((string) $args['id']);
            return ResponseFactory::json(['data' => $detail], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $this->parsedBody($request);

        $name = trim((string) ($body['name'] ?? ''));
        $description = isset($body['description']) && is_string($body['description'])
            ? trim($body['description']) : null;
        $image = isset($body['image']) && is_string($body['image'])
            ? $body['image'] : null;

        try {
            $forum = $this->forumService->createForum($name, $description, $image);
            $this->auditService->record($user, 'create', 'forum', (string) $forum['id'], $request);
            return ResponseFactory::json(['data' => $forum], 201, $response);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
    }

    public function update(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = (string) $args['id'];
        $body = $this->parsedBody($request);

        $data = [];
        if (array_key_exists('name', $body)) {
            $data['name'] = trim((string) ($body['name'] ?? ''));
        }
        if (array_key_exists('description', $body)) {
            $data['description'] = is_string($body['description']) ? trim($body['description']) : null;
        }
        if (array_key_exists('image', $body)) {
            $data['image'] = is_string($body['image']) ? $body['image'] : null;
        }

        if ($data === []) {
            return ResponseFactory::json(['error' => 'no_fields_to_update'], 400, $response);
        }

        try {
            $updated = $this->forumService->updateForum($id, $data);
            $this->auditService->record($user, 'update', 'forum', $id, $request);
            return ResponseFactory::json(['data' => $updated], 200, $response);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
    }

    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = (string) $args['id'];

        try {
            $this->forumService->deleteForum($id);
            $this->auditService->record($user, 'delete', 'forum', $id, $request);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
    }

    public function addMember(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $forumId = (string) $args['id'];
        $body = $this->parsedBody($request);

        $userId = trim((string) ($body['userId'] ?? ''));
        if ($userId === '') {
            return ResponseFactory::json(['error' => 'userId_required'], 400, $response);
        }

        try {
            $member = $this->forumService->addMemberByAdmin($forumId, $userId);
            $this->auditService->record($user, 'add_member', 'forum', $forumId, $request);
            return ResponseFactory::json(['data' => $member], 201, $response);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
    }

    public function removeMember(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $forumId = (string) $args['id'];
        $targetUserId = (string) $args['userId'];

        try {
            $this->forumService->removeMemberByAdmin($forumId, $targetUserId);
            $this->auditService->record($user, 'remove_member', 'forum', $forumId, $request);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
    }

    private function errorResponse(string $message, ResponseInterface $response): ResponseInterface
    {
        $mapped = self::ERROR_MAP[$message] ?? null;
        if ($mapped !== null) {
            return ResponseFactory::json(['error' => $mapped['error']], $mapped['status'], $response);
        }
        return ResponseFactory::json(['error' => 'internal_error'], 500, $response);
    }

    public function deletePost(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $forumId = (string) $args['forumId'];
        $postId = (string) $args['postId'];

        $post = $this->postRepo->findById($postId);
        if ($post === null) {
            return ResponseFactory::noContent($response);
        }

        if ((string) $post['forumId'] !== $forumId) {
            return ResponseFactory::json(['error' => 'object_not_found'], 404, $response);
        }

        $this->forumService->deletePost($forumId, $postId);
        $this->auditService->record($user, 'delete', 'forum_post', $postId, $request);

        return ResponseFactory::noContent($response);
    }

    public function updatePostRetention(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $forumId = (string) $args['forumId'];
        $postId = (string) $args['postId'];
        $body = $this->parsedBody($request);

        if (!array_key_exists('keepForever', $body) || !is_bool($body['keepForever'])) {
            return ResponseFactory::json(['error' => 'keepForever_required'], 400, $response);
        }

        try {
            $updated = $this->forumService->setPostKeepForever($forumId, $postId, $body['keepForever'], $user->id);
            $this->auditService->record($user, 'update', 'forum_post', $postId, $request);
            return ResponseFactory::json(['data' => $updated], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }
    }

    public function deleteComment(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $forumId = (string) $args['forumId'];
        $postId = (string) $args['postId'];
        $commentId = (string) $args['commentId'];

        $comment = $this->commentRepo->findById($commentId);
        if ($comment === null) {
            return ResponseFactory::noContent($response);
        }

        $post = $this->postRepo->findById($postId);
        if ($post === null || (string) $post['forumId'] !== $forumId) {
            return ResponseFactory::json(['error' => 'object_not_found'], 404, $response);
        }

        if ((string) $comment['postId'] !== $postId) {
            return ResponseFactory::json(['error' => 'object_not_found'], 404, $response);
        }

        $this->forumService->deleteComment($postId, $commentId);
        $this->auditService->record($user, 'delete', 'forum_comment', $commentId, $request);

        return ResponseFactory::noContent($response);
    }
}
