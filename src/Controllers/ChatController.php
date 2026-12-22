<?php

namespace Sinclear\Api\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\DirectMessagePolicy;
use Sinclear\Api\Services\Centrifugo\CentrifugoTokenService;
use Sinclear\Api\Services\DirectMessageService;
use Sinclear\Api\Support\MediaQuality;

final readonly class ChatController
{
    private const array ERROR_MAP = [
        'conversation_not_found' => ['error' => 'conversation_not_found', 'status' => 404],
        'message_not_found' => ['error' => 'message_not_found', 'status' => 404],
        'user_not_found' => ['error' => 'user_not_found', 'status' => 404],
        'attachment_not_found' => ['error' => 'attachment_not_found', 'status' => 404],
        'cannot_chat_self' => ['error' => 'cannot_chat_self', 'status' => 400],
        'content_required' => ['error' => 'content_required', 'status' => 400],
        'content_too_long' => ['error' => 'content_too_long', 'status' => 400],
        'invalid_type' => ['error' => 'invalid_type', 'status' => 400],
        'invalid_payload' => ['error' => 'invalid_payload', 'status' => 400],
        'invalid_attachment' => ['error' => 'invalid_attachment', 'status' => 400],
        'invalid_attachment_type' => ['error' => 'invalid_attachment_type', 'status' => 400],
        'invalid_sticker' => ['error' => 'invalid_sticker', 'status' => 400],
        'sticker_not_editable' => ['error' => 'sticker_not_editable', 'status' => 400],
        'too_many_attachments' => ['error' => 'too_many_attachments', 'status' => 400],
        'invalid_image' => ['error' => 'invalid_image', 'status' => 400],
        'invalid_image_encoding' => ['error' => 'invalid_image_encoding', 'status' => 400],
        'invalid_image_format' => ['error' => 'invalid_image_format', 'status' => 400],
        'unsupported_image_format' => ['error' => 'unsupported_image_format', 'status' => 400],
        'image_too_large' => ['error' => 'image_too_large', 'status' => 400],
        'image_dimensions_too_large' => ['error' => 'image_dimensions_too_large', 'status' => 400],
        'invalid_image_aspect_ratio' => ['error' => 'invalid_image_aspect_ratio', 'status' => 400],
        'image_missing_alpha' => ['error' => 'image_missing_alpha', 'status' => 400],
        'animated_image_not_supported' => ['error' => 'animated_image_not_supported', 'status' => 400],
        'image_validation_unavailable' => ['error' => 'image_validation_unavailable', 'status' => 503],
        'reply_not_found' => ['error' => 'reply_not_found', 'status' => 400],
        'invalid_reply_target' => ['error' => 'invalid_reply_target', 'status' => 400],
        'reply_story_not_found' => ['error' => 'reply_story_not_found', 'status' => 400],
        'reply_story_expired' => ['error' => 'reply_story_expired', 'status' => 400],
        'reply_story_invalid' => ['error' => 'reply_story_invalid', 'status' => 400],
        'edit_window_expired' => ['error' => 'edit_window_expired', 'status' => 400],
        'message_deleted' => ['error' => 'message_deleted', 'status' => 400],
        'rate_limit_exceeded' => ['error' => 'rate_limit_exceeded', 'status' => 429],
        'forbidden' => ['error' => 'forbidden', 'status' => 403],
    ];

    public function __construct(
        private DirectMessageService $service,
        private DirectMessagePolicy $policy,
        private CentrifugoTokenService $tokenService,
        private string $centrifugoWsUrl,
    ) {}

    public function listConversations(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $params = $request->getQueryParams();

        $page = max(1, (int) ($params['page'] ?? 1));
        $limit = min(100, max(1, (int) ($params['limit'] ?? 20)));

        $result = $this->service->listConversations($user->id, $page, $limit);

        return ResponseFactory::paginated($result['data'], $result['meta'], $response);
    }

    /**
     * Get Centrifugo connection token for the authenticated user.
     * Used by SDK getToken callback and token refresh.
     */
    public function getCentrifugoToken(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        $token = $this->tokenService->generateConnectionToken($user->id);
        $expiresAt = time() + $this->tokenService->getTokenTtl();

        return ResponseFactory::json([
            'data' => [
                'token' => $token,
                'url' => $this->centrifugoWsUrl,
                'expiresAt' => date('Y-m-d H:i:s', $expiresAt),
            ],
        ], 200, $response);
    }

    public function openConversation(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();

        $otherUserId = trim((string) ($body['userId'] ?? ''));
        if ($otherUserId === '') {
            return ResponseFactory::json(['error' => 'user_not_found'], 400, $response);
        }

        try {
            $result = $this->service->openConversation($user->id, $otherUserId);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        $status = $result['created'] ? 201 : 200;
        return ResponseFactory::json(['data' => $result['conversation']], $status, $response);
    }

    public function getConversation(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $conversationId = $args['id'];

        if (!$this->policy->canAccess($user, $conversationId)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $result = $this->service->getConversation($user->id, $conversationId);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $result], 200, $response);
    }

    public function listMessages(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $conversationId = $args['id'];
        $params = $request->getQueryParams();

        if (!$this->policy->canAccess($user, $conversationId)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $beforeSeq = isset($params['before']) ? max(0, (int) $params['before']) : null;
        $limit = min(100, max(1, (int) ($params['limit'] ?? 50)));

        try {
            $result = $this->service->getMessages(
                $user->id,
                $conversationId,
                $beforeSeq,
                $limit,
                MediaQuality::isLowData($request),
            );
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json($result, 200, $response);
    }

    /**
     * Send a message via REST, optionally with image attachments.
     *
     * Text-only messages normally travel through the Centrifugo publish proxy;
     * this endpoint additionally supports up to five image attachments, which
     * are persisted and broadcast server-side.
     */
    public function sendMessage(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $conversationId = $args['id'];
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        if (!$this->policy->canAccess($user, $conversationId)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        try {
            $result = $this->service->sendMessageWithAttachments(
                $user->id,
                $conversationId,
                $body,
                MediaQuality::isLowData($request),
            );
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(
            ['data' => $result['message']],
            $result['created'] ? 201 : 200,
            $response,
        );
    }

    /**
     * Load the full-quality original of a chat attachment.
     *
     * Standard message/event payloads carry previews only, so clients fetch
     * the original here. Access is checked against the conversation.
     */
    public function getAttachmentFull(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $attachment = $this->service->findAttachmentFull($args['id']);

        if ($attachment === null) {
            return ResponseFactory::json(['error' => 'attachment_not_found'], 404, $response);
        }

        if (!$this->policy->canAccess($user, $attachment['conversationId'])) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $response = ResponseFactory::json([
            'data' => [
                'image' => $attachment['content'],
                'mimeType' => $attachment['mimeType'],
                'width' => (int) $attachment['width'],
                'height' => (int) $attachment['height'],
            ],
        ], 200, $response);

        return $response->withHeader('Cache-Control', 'private, max-age=31536000, immutable');
    }

    public function editMessage(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $messageId = $args['id'];
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $body = [];
        }

        // Empty captions are valid for image messages; the service decides
        // based on the presence of attachments.
        $newContent = trim((string) ($body['content'] ?? ''));

        try {
            $result = $this->service->editMessage($user->id, $messageId, $newContent);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $result], 200, $response);
    }

    public function deleteMessage(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $messageId = $args['id'];

        try {
            $this->service->deleteMessage($user->id, $messageId);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::noContent($response);
    }

    public function markRead(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $conversationId = $args['id'];
        $body = $request->getParsedBody();

        if (!$this->policy->canAccess($user, $conversationId)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $seq = (int) ($body['seq'] ?? 0);

        $this->service->markRead($user->id, $conversationId, $seq);

        return ResponseFactory::noContent($response);
    }

    private function errorResponse(string $message, ResponseInterface $response): ResponseInterface
    {
        $mapped = self::ERROR_MAP[$message] ?? null;
        if ($mapped !== null) {
            return ResponseFactory::json(['error' => $mapped['error']], $mapped['status'], $response);
        }
        return ResponseFactory::json(['error' => 'internal_error'], 500, $response);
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
