<?php

namespace Sinclear\Api\Services;

use Sinclear\Api\Repository\ChatConversationRepository;
use Sinclear\Api\Repository\ChatParticipantRepository;
use Sinclear\Api\Repository\DirectMessageAttachmentRepository;
use Sinclear\Api\Repository\DirectMessageRepository;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Services\Centrifugo\CentrifugoClientInterface;
use Sinclear\Api\Services\Centrifugo\ChatEventPublisher;

final readonly class DirectMessageService
{
    private const int MAX_CONTENT_LENGTH = 2000;
    private const int MAX_ATTACHMENTS = 5;
    private const int ATTACHMENT_MAX_SIZE = 1024 * 1024;
    private const int ATTACHMENT_MAX_DIMENSION = 2000;
    private const int STICKER_MAX_SIZE = 200 * 1024;
    private const int STICKER_MAX_DIMENSION = 1000;
    private const int DUPLICATE_WINDOW_MINUTES = 10;
    private const int EDIT_WINDOW_SECONDS = 600; // 10 minutes
    private const int MESSAGES_PER_PAGE = 50;
    private const int SEND_RATE_LIMIT = 20;       // Nachrichten pro Minute
    private const int SEND_RATE_WINDOW = 60;
    private const int NOTIFICATION_PREVIEW_LENGTH = 160;
    private const int REPLY_PREVIEW_LENGTH = 150;

    private const array VALID_TYPES = ['text'];
    private const array VALID_ATTACHMENT_KINDS = ['image', 'sticker'];

    public function __construct(
        private ChatConversationRepository $conversationRepo,
        private ChatParticipantRepository $participantRepo,
        private DirectMessageRepository $messageRepo,
        private DirectMessageAttachmentRepository $attachmentRepo,
        private StoryRepository $storyRepo,
        private UserRepository $userRepo,
        private NotificationService $notificationService,
        private RateLimiter $rateLimiter,
        private CentrifugoClientInterface $centrifugoClient,
        private ChatEventPublisher $eventPublisher,
        private MessageReactionService $reactionService,
        private ImageService $imageService,
        private MediaService $mediaService,
        private ?OnFireService $onFireService = null,
    ) {}

    /**
     * List conversations for the current user.
     */
    public function listConversations(string $userId, int $page = 1, int $limit = 20): array
    {
        $limit = min(100, max(1, $limit));
        $offset = max(0, ($page - 1) * $limit);
        $total = $this->conversationRepo->countForUser($userId);
        $conversations = $this->conversationRepo->listForUser($userId, $limit, $offset);

        $data = array_map(function (array $row) {
            $lastMessage = null;
            if ($row['lastMessageCreatedAt'] !== null) {
                $deleted = $row['lastMessageDeletedAt'] !== null;
                $lastMessage = [
                    'content' => $deleted ? '' : $row['lastMessageContent'],
                    'type' => $row['lastMessageType'] ?? 'text',
                    'attachmentCount' => $deleted ? 0 : (int) ($row['lastMessageAttachmentCount'] ?? 0),
                    'senderId' => $row['lastMessageSenderId'],
                    'createdAt' => self::stripFractionalSeconds($row['lastMessageCreatedAt']),
                    'deleted' => $deleted,
                ];
            }

            $isGroup = $row['type'] === 'group';

            return [
                'id' => $row['id'],
                'type' => $row['type'],
                'name' => $row['name'],
                'image' => $isGroup ? ($row['image'] ?? null) : null,
                'otherUser' => !$isGroup && $row['otherUserId'] !== null ? [
                    'id' => $row['otherUserId'],
                    'displayName' => $row['otherUserDisplayName'] ?? null,
                    'avatar' => $row['otherUserImage'] ?? null,
                ] : null,
                'lastMessage' => $lastMessage,
                'unreadCount' => (int) $row['unreadCount'],
                'lastSeenAt' => !$isGroup && $row['lastSeenAt'] !== null ? self::stripFractionalSeconds($row['lastSeenAt']) : null,
                'lastReadSeq' => (int) $row['lastReadSeq'],
                'otherLastReadSeq' => !$isGroup ? (int) ($row['otherLastReadSeq'] ?? 0) : null,
                'memberCount' => $isGroup ? $this->conversationRepo->countParticipants($row['id']) : null,
                'createdAt' => self::stripFractionalSeconds($row['createdAt']),
                'updatedAt' => self::stripFractionalSeconds($row['updatedAt']),
            ];
        }, $conversations);

        $totalPages = (int) ceil($total / $limit);

        return [
            'data' => $data,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => $totalPages,
            ],
        ];
    }

    /**
     * Open (get-or-create) a 1:1 conversation with another user.
     *
     * @return array{conversation: array, created: bool}
     */
    public function openConversation(string $userId, string $otherUserId): array
    {
        if ($userId === $otherUserId) {
            throw new \RuntimeException('cannot_chat_self');
        }

        $otherUser = $this->userRepo->findById($otherUserId);
        if ($otherUser === null) {
            throw new \RuntimeException('user_not_found');
        }

        // Check for existing conversation
        $existing = $this->conversationRepo->findDirectConversation($userId, $otherUserId);
        if ($existing !== null) {
            return [
                'conversation' => $this->formatConversation($existing, $userId),
                'created' => false,
            ];
        }

        // Create new conversation
        $conversationId = $this->conversationRepo->create('direct');
        $this->participantRepo->add($conversationId, $userId);
        $this->participantRepo->add($conversationId, $otherUserId);

        $conversation = $this->conversationRepo->findById($conversationId);
        return [
            'conversation' => $this->formatConversation($conversation, $userId),
            'created' => true,
        ];
    }

    /**
     * Get a single conversation with details.
     */
    public function getConversation(string $userId, string $conversationId): array
    {
        $conversation = $this->conversationRepo->findById($conversationId);
        if ($conversation === null) {
            throw new \RuntimeException('conversation_not_found');
        }

        return $this->formatConversation($conversation, $userId);
    }

    /**
     * Get messages for a conversation (cursor-based pagination).
     */
    public function getMessages(
        string $userId,
        string $conversationId,
        ?int $beforeSeq = null,
        int $limit = self::MESSAGES_PER_PAGE,
        bool $lowData = false,
    ): array {
        $limit = min(100, max(1, $limit));
        $before = $beforeSeq ?? 0;
        $messages = $this->messageRepo->findByConversation($conversationId, $before, $limit);

        $reactionsByMessage = $this->reactionService->forMessages(array_column($messages, 'id'));
        $repliesByMessage = $this->messageRepo->findByIds(
            array_column($messages, 'replyToMessageId')
        );
        $storiesById = $this->storyRepo->findByIds(
            array_column($messages, 'replyToStoryId')
        );
        $attachmentsByMessage = $this->attachmentRepo->findByMessageIds(
            array_column($messages, 'id')
        );

        $data = array_map(function (array $row) use ($reactionsByMessage, $repliesByMessage, $storiesById, $attachmentsByMessage, $lowData) {
            $replyTo = $row['replyToMessageId'] !== null
                ? ($repliesByMessage[$row['replyToMessageId']] ?? null)
                : null;
            $replyToStory = $row['replyToStoryId'] !== null
                ? ($storiesById[$row['replyToStoryId']] ?? null)
                : null;
            return $this->formatMessage(
                $row,
                $reactionsByMessage[$row['id']] ?? [],
                $replyTo,
                $lowData,
                $attachmentsByMessage[$row['id']] ?? [],
                $replyToStory,
            );
        }, $messages);

        // Update lastSeenAt
        $this->participantRepo->updateLastSeenAt($conversationId, $userId);

        return [
            'data' => $data,
            'meta' => [
                'hasMore' => count($data) === $limit,
            ],
        ];
    }

    /**
     * Send a new text message via the Centrifugo publish proxy.
     *
     * When invoked through the Centrifugo publish proxy, the caller sets
     * [$publishToCentrifugo] to false: the proxy broadcasts the returned
     * formatted message itself, so a second server-API publish would produce
     * a duplicate event. The REST send path keeps the default (true).
     */
    public function sendMessage(
        string $userId,
        string $conversationId,
        array $body,
        bool $publishToCentrifugo = true,
        bool $lowData = false,
        ?string $source = null,
    ): array {
        $conversation = $this->conversationRepo->findById($conversationId);
        if ($conversation === null) {
            throw new \RuntimeException('conversation_not_found');
        }

        $content = trim((string) ($body['content'] ?? ''));
        if ($content === '') {
            throw new \RuntimeException('content_required');
        }
        if (mb_strlen($content) > self::MAX_CONTENT_LENGTH) {
            throw new \RuntimeException('content_too_long');
        }

        $type = $body['type'] ?? 'text';
        if (!in_array($type, self::VALID_TYPES, true)) {
            throw new \RuntimeException('invalid_type');
        }

        if (isset($body['payload'])) {
            throw new \RuntimeException('invalid_payload');
        }
        if (isset($body['attachments'])) {
            throw new \RuntimeException('invalid_payload');
        }
        if ($source !== null && $source !== 'minecraft') {
            throw new \RuntimeException('invalid_source');
        }
        $payload = $source !== null ? ['source' => $source] : null;

        $replyToMessageId = $this->resolveReplyTarget($conversationId, $body['replyToMessageId'] ?? null);
        $storyReply = $this->resolveStoryReplyTarget($conversation, $userId, $body['replyToStoryId'] ?? null);
        if ($replyToMessageId !== null && $storyReply !== null) {
            throw new \RuntimeException('invalid_reply_target');
        }
        $replyToStoryId = $storyReply['id'] ?? null;
        $replyToStoryRow = $storyReply['story'] ?? null;

        if (!$this->rateLimiter->isAllowed('chat_send:' . $userId, self::SEND_RATE_LIMIT, self::SEND_RATE_WINDOW)) {
            throw new \RuntimeException('rate_limit_exceeded');
        }

        $clientId = $this->normalizeClientId($body['clientId'] ?? null);

        // Idempotency check
        if ($clientId !== null) {
            $existing = $this->messageRepo->findByClientId($conversationId, $userId, $clientId);
            if ($existing !== null) {
                $msg = $this->messageRepo->findById($existing['id']);
                return $this->formatMessage($msg, null, null, $lowData);
            }
        }

        try {
            $result = $this->messageRepo->create([
                'conversationId' => $conversationId,
                'senderId' => $userId,
                'type' => $type,
                'content' => $content,
                'payload' => $payload,
                'clientId' => $clientId,
                'replyToMessageId' => $replyToMessageId,
                'replyToStoryId' => $replyToStoryId,
                'isStoryReply' => $replyToStoryId !== null,
            ]);
        } catch (\PDOException $e) {
            // Unique (senderId, clientId): concurrent duplicate → return existing
            if ($clientId !== null && $e->getCode() === '23000') {
                $existing = $this->messageRepo->findByClientId($conversationId, $userId, $clientId);
                if ($existing !== null) {
                    $msg = $this->messageRepo->findById($existing['id']);
                    return $this->formatMessage($msg, null, null, $lowData);
                }
            }
            throw $e;
        }

        $this->conversationRepo->updateTimestamp($conversationId);

        $message = $this->messageRepo->findById($result['id']);
        $formatted = $this->formatMessage($message, null, null, $lowData, null, $replyToStoryRow);

        // Publish event to Centrifugo (skipped for the proxy path, which
        // broadcasts the returned message itself).
        if ($publishToCentrifugo) {
            $this->eventPublisher->publishMessageCreated($formatted);
        }

        // Send notification to other participants
        $this->notifyParticipants($userId, $conversationId, $formatted);
        $this->onFireService?->recordChatInteraction($userId, $conversationId, 'chat_message');

        return $formatted;
    }

    /**
     * Send a message with optional image attachments via REST.
     *
     * Retry protection is two-layered:
     * 1. `clientId` idempotency (shared with the text path).
     * 2. Attachment hash dedupe: the same ordered attachment-hash set from the
     *    same sender in the same conversation within 10 minutes returns the
     *    existing message (200), without a second broadcast/notification.
     *
     * @return array{message: array, created: bool}
     */
    public function sendMessageWithAttachments(
        string $userId,
        string $conversationId,
        array $body,
        bool $lowData = false,
    ): array {
        $conversation = $this->conversationRepo->findById($conversationId);
        if ($conversation === null) {
            throw new \RuntimeException('conversation_not_found');
        }

        // Sending requires actual participation (admins may read, but not send
        // as a non-participant). Checked before validating costly images.
        if ($this->participantRepo->find($conversationId, $userId) === null) {
            throw new \RuntimeException('forbidden');
        }

        if (isset($body['payload'])) {
            throw new \RuntimeException('invalid_payload');
        }
        if (isset($body['type'])) {
            throw new \RuntimeException('invalid_type');
        }

        $content = trim((string) ($body['content'] ?? ''));
        if (mb_strlen($content) > self::MAX_CONTENT_LENGTH) {
            throw new \RuntimeException('content_too_long');
        }

        $attachments = $this->validateAttachments($body['attachments'] ?? []);
        if ($attachments === [] && $content === '') {
            throw new \RuntimeException('content_required');
        }

        $isSticker = $attachments !== [] && $attachments[0]['kind'] === 'sticker';
        if ($isSticker && $content !== '') {
            throw new \RuntimeException('invalid_sticker');
        }

        $replyToMessageId = $this->resolveReplyTarget($conversationId, $body['replyToMessageId'] ?? null);
        $hasRawStoryReply = isset($body['replyToStoryId'])
            && is_scalar($body['replyToStoryId'])
            && trim((string) $body['replyToStoryId']) !== '';
        if ($hasRawStoryReply && $attachments !== [] && !$isSticker) {
            throw new \RuntimeException('invalid_payload');
        }
        $storyReply = $this->resolveStoryReplyTarget($conversation, $userId, $body['replyToStoryId'] ?? null);
        if ($replyToMessageId !== null && $storyReply !== null) {
            throw new \RuntimeException('invalid_reply_target');
        }
        $replyToStoryId = $storyReply['id'] ?? null;
        $replyToStoryRow = $storyReply['story'] ?? null;

        if (!$this->rateLimiter->isAllowed('chat_send:' . $userId, self::SEND_RATE_LIMIT, self::SEND_RATE_WINDOW)) {
            throw new \RuntimeException('rate_limit_exceeded');
        }

        $clientId = $this->normalizeClientId($body['clientId'] ?? null);
        $type = $attachments === [] ? 'text' : ($isSticker ? 'sticker' : 'image');
        $hashes = array_column($attachments, 'contentHash');

        // Fast path: duplicate clientId already persisted.
        if ($clientId !== null) {
            $existing = $this->messageRepo->findByClientId($conversationId, $userId, $clientId);
            if ($existing !== null) {
                $msg = $this->messageRepo->findById($existing['id']);
                return [
                    'message' => $this->formatMessage($msg, null, null, $lowData),
                    'created' => false,
                ];
            }
        }

        try {
            $result = $this->messageRepo->transactional(function () use (
                $conversationId,
                $userId,
                $type,
                $content,
                $clientId,
                $replyToMessageId,
                $replyToStoryId,
                $attachments,
                $hashes,
            ): array {
                // Serializes sends of this sender in this conversation so
                // concurrent retries cannot both pass the dedupe check.
                if ($this->participantRepo->lockForUpdate($conversationId, $userId) === null) {
                    throw new \RuntimeException('forbidden');
                }

                if ($clientId !== null) {
                    $existing = $this->messageRepo->findByClientId($conversationId, $userId, $clientId);
                    if ($existing !== null) {
                        return ['existingId' => $existing['id']];
                    }
                }

                if ($hashes !== []) {
                    $recentSets = $this->attachmentRepo->findRecentHashSets(
                        $conversationId,
                        $userId,
                        self::DUPLICATE_WINDOW_MINUTES,
                    );
                    foreach ($recentSets as $messageId => $candidateHashes) {
                        if ($candidateHashes === $hashes) {
                            return ['existingId' => $messageId];
                        }
                    }
                }

                $created = $this->messageRepo->create([
                    'conversationId' => $conversationId,
                    'senderId' => $userId,
                    'type' => $type,
                    'content' => $content,
                    'payload' => null,
                    'clientId' => $clientId,
                    'replyToMessageId' => $replyToMessageId,
                    'replyToStoryId' => $replyToStoryId,
                    'isStoryReply' => $replyToStoryId !== null,
                ]);

                $this->attachmentRepo->createMany($created['id'], $attachments);

                return ['createdId' => $created['id']];
            });
        } catch (\PDOException $e) {
            // Unique (senderId, clientId) race across conversations.
            if ($clientId !== null && $e->getCode() === '23000') {
                $existing = $this->messageRepo->findByClientId($conversationId, $userId, $clientId);
                if ($existing !== null) {
                    $msg = $this->messageRepo->findById($existing['id']);
                    return [
                        'message' => $this->formatMessage($msg, null, null, $lowData),
                        'created' => false,
                    ];
                }
            }
            throw $e;
        }

        if (isset($result['existingId'])) {
            $msg = $this->messageRepo->findById($result['existingId']);
            return [
                'message' => $this->formatMessage($msg, null, null, $lowData),
                'created' => false,
            ];
        }

        $this->conversationRepo->updateTimestamp($conversationId);

        $message = $this->messageRepo->findById($result['createdId']);
        $rawAttachments = $this->attachmentRepo->findByMessageId($result['createdId']);

        $formatted = $this->formatMessage($message, [], null, $lowData, $rawAttachments, $replyToStoryRow);
        // Realtime events always carry previews only: Centrifugo broadcasts
        // and stores them in its history, so full Base64 images must not be
        // embedded there.
        $eventMessage = $this->formatMessage($message, [], null, true, $rawAttachments, $replyToStoryRow);

        $this->eventPublisher->publishMessageCreated($eventMessage);
        $this->notifyParticipants($userId, $conversationId, $eventMessage);
        $this->onFireService?->recordChatInteraction($userId, $conversationId, 'chat_message');

        return [
            'message' => $formatted,
            'created' => true,
        ];
    }

    /**
     * Load an attachment's full-quality original together with its
     * conversation (for the participant check in the controller).
     *
     * Returns null for unknown attachments and for attachments belonging to
     * soft-deleted messages.
     *
     * @return array{id: string, messageId: string, conversationId: string, content: string, mimeType: string, width: int, height: int}|null
     */
    public function findAttachmentFull(string $attachmentId): ?array
    {
        $attachment = $this->attachmentRepo->findByIdWithConversation($attachmentId);
        if ($attachment === null || $attachment['deletedAt'] !== null) {
            return null;
        }

        return $attachment;
    }

    /**
     * Validate and normalize uploaded attachments.
     *
     * @return list<array{kind: string, content: string, contentHash: string, mimeType: string, width: int, height: int, sizeBytes: int, position: int}>
     */
    private function validateAttachments(mixed $rawAttachments): array
    {
        if ($rawAttachments === null) {
            return [];
        }
        if (!is_array($rawAttachments)) {
            throw new \RuntimeException('invalid_attachment');
        }
        if (count($rawAttachments) > self::MAX_ATTACHMENTS) {
            throw new \RuntimeException('too_many_attachments');
        }

        $values = array_values($rawAttachments);
        $kinds = [];
        foreach ($values as $item) {
            if (!is_array($item)) {
                throw new \RuntimeException('invalid_attachment');
            }
            $kind = $item['kind'] ?? 'image';
            if (!is_string($kind) || !in_array($kind, self::VALID_ATTACHMENT_KINDS, true)) {
                throw new \RuntimeException('invalid_attachment_type');
            }
            $kinds[$kind] = true;
        }

        if (isset($kinds['sticker'])) {
            if (count($kinds) > 1 || count($values) !== 1) {
                throw new \RuntimeException('invalid_sticker');
            }
        }

        $attachments = [];
        foreach ($values as $position => $item) {
            $kind = (string) ($item['kind'] ?? 'image');

            $image = $item['image'] ?? null;
            if (!is_string($image) || $image === '') {
                throw new \RuntimeException('invalid_attachment');
            }

            try {
                if ($kind === 'sticker') {
                    $meta = $this->imageService->validateStickerWithMetadata(
                        $image,
                        self::STICKER_MAX_SIZE,
                        self::STICKER_MAX_DIMENSION,
                    );
                } else {
                    $meta = $this->imageService->validateWithMetadata(
                        $image,
                        self::ATTACHMENT_MAX_SIZE,
                        self::ATTACHMENT_MAX_DIMENSION,
                    );
                }
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException($e->getMessage());
            }

            $attachments[] = [
                'kind' => $kind,
                'content' => $meta['image'],
                'contentHash' => $meta['contentHash'],
                'mimeType' => $meta['mimeType'],
                'width' => $meta['width'],
                'height' => $meta['height'],
                'sizeBytes' => $meta['sizeBytes'],
                'position' => $position,
            ];
        }

        return $attachments;
    }

    private function normalizeClientId(mixed $rawClientId): ?string
    {
        if ($rawClientId === null) {
            return null;
        }
        $clientId = trim((string) $rawClientId);
        return $clientId === '' ? null : $clientId;
    }

    /**
     * Validate an optional reply target and return its ID (or null).
     *
     * The target must exist and belong to the same conversation. A message
     * deleted between compose and send is accepted; its quote renders as
     * "deleted".
     */
    private function resolveReplyTarget(string $conversationId, mixed $rawReplyToMessageId): ?string
    {
        if ($rawReplyToMessageId === null) {
            return null;
        }
        if (!is_scalar($rawReplyToMessageId)) {
            throw new \RuntimeException('reply_not_found');
        }
        $replyToMessageId = trim((string) $rawReplyToMessageId);
        if ($replyToMessageId === '') {
            return null;
        }

        $parent = $this->messageRepo->findById($replyToMessageId);
        if ($parent === null || $parent['conversationId'] !== $conversationId) {
            throw new \RuntimeException('reply_not_found');
        }
        return $replyToMessageId;
    }

    /**
     * Validate an optional story reply target.
     *
     * Story replies are allowed only in 1:1 direct conversations with the
     * story's author, while the story is still active (not expired/deleted).
     *
     * @param array<string, mixed> $conversation
     * @return array{id: string, story: array<string, mixed>}|null
     */
    private function resolveStoryReplyTarget(array $conversation, string $senderId, mixed $rawStoryId): ?array
    {
        if ($rawStoryId === null) {
            return null;
        }
        if (!is_scalar($rawStoryId)) {
            throw new \RuntimeException('reply_story_not_found');
        }
        $storyId = trim((string) $rawStoryId);
        if ($storyId === '') {
            return null;
        }

        if (($conversation['type'] ?? null) !== 'direct') {
            throw new \RuntimeException('reply_story_invalid');
        }

        $story = $this->storyRepo->findById($storyId);
        if ($story === null) {
            throw new \RuntimeException('reply_story_not_found');
        }

        if (self::isStoryExpired((string) $story['expiresAt'])) {
            throw new \RuntimeException('reply_story_expired');
        }

        if (($story['userId'] ?? null) === $senderId) {
            throw new \RuntimeException('reply_story_invalid');
        }

        $other = $this->participantRepo->findOtherParticipant((string) $conversation['id'], $senderId);
        if ($other === null || ($other['userId'] ?? null) !== ($story['userId'] ?? null)) {
            throw new \RuntimeException('reply_story_invalid');
        }

        return [
            'id' => $storyId,
            'story' => $story,
        ];
    }

    private static function isStoryExpired(string $expiresAt): bool
    {
        $utc = new \DateTimeZone('UTC');
        $expiry = new \DateTimeImmutable($expiresAt, $utc);
        $now = new \DateTimeImmutable('now', $utc);
        return $expiry <= $now;
    }

    /**
     * Edit a message (within 10-minute window).
     *
     * Text-only messages require non-empty content. For image messages an
     * empty caption is allowed; attachments themselves are immutable.
     */
    public function editMessage(string $userId, string $messageId, string $newContent): array
    {
        $message = $this->messageRepo->findById($messageId);
        if ($message === null) {
            throw new \RuntimeException('message_not_found');
        }

        if ($message['senderId'] !== $userId) {
            throw new \RuntimeException('forbidden');
        }

        if ($message['deletedAt'] !== null) {
            throw new \RuntimeException('message_deleted');
        }

        if (($message['type'] ?? 'text') === 'sticker') {
            throw new \RuntimeException('sticker_not_editable');
        }

        $createdAt = new \DateTimeImmutable($message['createdAt'], new \DateTimeZone('UTC'));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $elapsed = $now->getTimestamp() - $createdAt->getTimestamp();
        if ($elapsed > self::EDIT_WINDOW_SECONDS) {
            throw new \RuntimeException('edit_window_expired');
        }

        $newContent = trim($newContent);
        $attachments = $this->attachmentRepo->findByMessageId($messageId);
        if ($newContent === '' && $attachments === []) {
            throw new \RuntimeException('content_required');
        }
        if (mb_strlen($newContent) > self::MAX_CONTENT_LENGTH) {
            throw new \RuntimeException('content_too_long');
        }

        $this->messageRepo->updateContent($messageId, $newContent);

        $updated = $this->messageRepo->findById($messageId);
        $formatted = $this->formatMessage($updated, null, null, false, $attachments);

        // Publish event to Centrifugo
        $this->eventPublisher->publishMessageEdited($formatted);

        return $formatted;
    }

    /**
     * Admin-Hard-Delete: entfernt die Nachricht endgueltig (inkl. Reaktionen
     * und Anhaengen) und publiziert das Loesch-Event fuer alle Chat-Teilnehmer.
     */
    public function hardDeleteMessageAsAdmin(string $messageId): bool
    {
        $message = $this->messageRepo->findById($messageId);
        if ($message === null) {
            return false;
        }

        $this->reactionService->clearMessage($messageId);
        $this->messageRepo->hardDelete($messageId);

        $this->eventPublisher->publishMessageDeleted(
            (string) $message['conversationId'],
            $messageId,
            (int) $message['seq'],
        );

        return true;
    }

    public function deleteMessage(string $userId, string $messageId): void
    {
        $message = $this->messageRepo->findById($messageId);
        if ($message === null) {
            throw new \RuntimeException('message_not_found');
        }

        if ($message['senderId'] !== $userId) {
            throw new \RuntimeException('forbidden');
        }

        if ($message['deletedAt'] !== null) {
            return; // Already deleted, idempotent
        }

        $this->messageRepo->transactional(function () use ($messageId, $userId): void {
            // Soft-deleted messages must not retain attachment content.
            $this->attachmentRepo->deleteByMessageId($messageId);
            $this->messageRepo->markDeleted($messageId, $userId);
            $this->reactionService->clearMessage($messageId);
        });

        // Publish event to Centrifugo (need seq from the deleted message)
        $deletedMessage = $this->messageRepo->findById($messageId);
        $this->eventPublisher->publishMessageDeleted(
            $message['conversationId'],
            $messageId,
            (int) $deletedMessage['seq'],
        );
    }

    /**
     * Set read status for a conversation.
     */
    public function markRead(string $userId, string $conversationId, int $seq): void
    {
        $maxSeq = $this->messageRepo->getMaxSeq($conversationId);
        $seq = min(max($seq, 0), $maxSeq);
        $this->participantRepo->updateLastReadSeq($conversationId, $userId, $seq);

        // Publish read event to Centrifugo
        $this->eventPublisher->publishRead($conversationId, $seq, $seq, $userId);
    }

    private function formatConversation(array $conversation, string $userId): array
    {
        $participant = $this->participantRepo->find($conversation['id'], $userId);

        $lastMessage = null;
        $dm = $this->messageRepo->findLastMessage($conversation['id']);
        if ($dm !== null) {
            $deleted = $dm['deletedAt'] !== null;
            $lastMessage = [
                'content' => $deleted ? '' : $dm['content'],
                'type' => $dm['type'] ?? 'text',
                'attachmentCount' => $deleted ? 0 : (int) ($dm['attachmentCount'] ?? 0),
                'senderId' => $dm['senderId'],
                'createdAt' => self::stripFractionalSeconds($dm['createdAt']),
                'deleted' => $deleted,
            ];
        }

        $isGroup = $conversation['type'] === 'group';
        $otherParticipant = null;
        if (!$isGroup) {
            $otherParticipant = $this->participantRepo->findOtherParticipant($conversation['id'], $userId);
        }

        return [
            'id' => $conversation['id'],
            'type' => $conversation['type'],
            'name' => $conversation['name'],
            'image' => $isGroup ? ($conversation['image'] ?? null) : null,
            'otherUser' => $otherParticipant !== null ? [
                'id' => $otherParticipant['userId'],
                'displayName' => $otherParticipant['displayName'] ?? null,
                'avatar' => $otherParticipant['userImage'] ?? null,
            ] : null,
            'lastMessage' => $lastMessage,
            'unreadCount' => $participant !== null ? (int) $this->messageRepo->countUnread($conversation['id'], $userId, $participant['lastReadSeq']) : 0,
            'lastSeenAt' => !$isGroup && $otherParticipant !== null && $otherParticipant['lastSeenAt'] !== null
                ? self::stripFractionalSeconds($otherParticipant['lastSeenAt']) : null,
            'lastReadSeq' => $participant !== null ? (int) $participant['lastReadSeq'] : 0,
            'otherLastReadSeq' => !$isGroup && $otherParticipant !== null ? (int) $otherParticipant['lastReadSeq'] : null,
            'memberCount' => $isGroup ? $this->conversationRepo->countParticipants($conversation['id']) : null,
            'createdAt' => self::stripFractionalSeconds($conversation['createdAt']),
            'updatedAt' => self::stripFractionalSeconds($conversation['updatedAt']),
        ];
    }

    private function formatMessage(
        array $message,
        ?array $reactions = null,
        ?array $replyTo = null,
        bool $previewAttachments = false,
        ?array $attachments = null,
        ?array $replyToStory = null,
    ): array {
        $payload = null;
        if (isset($message['payload'])) {
            $payload = is_string($message['payload'])
                ? json_decode($message['payload'], true)
                : $message['payload'];
        }

        $deleted = $message['deletedAt'] !== null;
        if ($deleted) {
            $reactions = [];
            $replyToMessageId = null;
            $replyTo = null;
            $replyToStoryId = null;
            $formattedStoryReply = null;
            $attachments = [];
        } else {
            if ($reactions === null) {
                $reactions = $this->reactionService->forMessage($message['id']);
            }
            $replyToMessageId = $message['replyToMessageId'] ?? null;
            if ($replyToMessageId !== null && $replyTo === null) {
                $replyTo = $this->messageRepo->findById($replyToMessageId);
            }
            $replyTo = $replyTo !== null ? $this->formatReplyTo($replyTo) : null;

            $replyToStoryId = $message['replyToStoryId'] ?? null;
            $isStoryReply = !empty($message['isStoryReply']) || $replyToStoryId !== null;
            if ($isStoryReply) {
                if ($replyToStoryId !== null && $replyToStory === null) {
                    $replyToStory = $this->storyRepo->findById($replyToStoryId);
                }
                $formattedStoryReply = $this->formatReplyToStory($replyToStory);
            } else {
                $formattedStoryReply = null;
            }

            if ($attachments === null) {
                $attachments = $this->attachmentRepo->findByMessageId($message['id']);
            }
            $attachments = array_map(
                fn (array $attachment): array => $this->formatAttachment($attachment, $previewAttachments),
                $attachments,
            );
        }

        return [
            'id' => $message['id'],
            'seq' => (int) $message['seq'],
            'conversationId' => $message['conversationId'],
            'senderId' => $message['senderId'],
            'sender' => [
                'id' => $message['senderId'],
                'displayName' => $message['senderDisplayName'] ?? null,
                'avatar' => $message['senderImage'] ?? null,
            ],
            'type' => $message['type'],
            'content' => $deleted ? '' : $message['content'],
            'attachments' => $deleted ? [] : $attachments,
            'payload' => $deleted ? null : $payload,
            'clientId' => $message['clientId'],
            'replyToMessageId' => $replyToMessageId,
            'replyTo' => $replyTo,
            'replyToStoryId' => $replyToStoryId,
            'replyToStory' => $formattedStoryReply,
            'editedAt' => $message['editedAt'] !== null ? self::stripFractionalSeconds($message['editedAt']) : null,
            'deleted' => $deleted,
            'reactions' => $reactions,
            'createdAt' => self::stripFractionalSeconds($message['createdAt']),
        ];
    }

    /**
     * @param array<string, mixed> $attachment
     * @return array{id: string, kind: string, image: string|null, mimeType: string, width: int, height: int, sizeBytes: int, position: int}
     */
    private function formatAttachment(array $attachment, bool $preview): array
    {
        $image = (string) $attachment['content'];

        if ($preview) {
            $preserveAlpha = ($attachment['kind'] ?? 'image') === 'sticker';
            $thumb = $this->mediaService->thumbnail($image, preserveAlpha: $preserveAlpha);
            $image = $thumb !== null ? MediaService::previewDataUri($thumb) : null;
        }

        return [
            'id' => $attachment['id'],
            'kind' => $attachment['kind'],
            'image' => $image,
            'mimeType' => $attachment['mimeType'],
            'width' => (int) $attachment['width'],
            'height' => (int) $attachment['height'],
            'sizeBytes' => (int) $attachment['sizeBytes'],
            'position' => (int) $attachment['position'],
        ];
    }

    /**
     * Build the embedded quote preview for a reply.
     *
     * Content is truncated to [REPLY_PREVIEW_LENGTH]; a soft-deleted parent
     * yields `deleted: true` with empty content (client shows a placeholder).
     *
     * @param array<string, mixed> $parent
     * @return array{id: string, seq: int, senderId: string, sender: array{id: string, displayName: string|null, avatar: string|null}, type: string, content: string, attachmentCount: int, deleted: bool}
     */
    private function formatReplyTo(array $parent): array
    {
        $deleted = $parent['deletedAt'] !== null;
        return [
            'id' => $parent['id'],
            'seq' => (int) $parent['seq'],
            'senderId' => $parent['senderId'],
            'sender' => [
                'id' => $parent['senderId'],
                'displayName' => $parent['senderDisplayName'] ?? null,
                'avatar' => $parent['senderImage'] ?? null,
            ],
            'type' => $parent['type'],
            'content' => $deleted ? '' : self::truncateReplyPreview($parent['content']),
            'attachmentCount' => $deleted ? 0 : (int) ($parent['attachmentCount'] ?? 0),
            'deleted' => $deleted,
        ];
    }

    private static function truncateReplyPreview(string $content): string
    {
        $preview = trim(preg_replace('/\s+/', ' ', $content) ?? '');
        if (mb_strlen($preview) > self::REPLY_PREVIEW_LENGTH) {
            return mb_substr($preview, 0, self::REPLY_PREVIEW_LENGTH) . '…';
        }
        return $preview;
    }

    /**
     * Build the embedded quote preview for a story reply.
     *
     * Deleted or expired stories yield `available: false` without image or
     * caption so the client renders „Story nicht mehr verfügbar“.
     *
     * @param array<string, mixed>|null $story
     * @return array{id: string|null, authorId: string|null, author: array{id: string, displayName: string|null, avatar: string|null}|null, caption: string, thumbnail: string|null, available: bool}
     */
    private function formatReplyToStory(?array $story): array
    {
        if ($story === null || self::isStoryExpired((string) ($story['expiresAt'] ?? ''))) {
            return [
                'id' => null,
                'authorId' => null,
                'author' => null,
                'caption' => '',
                'thumbnail' => null,
                'available' => false,
            ];
        }

        $thumb = isset($story['image']) && is_string($story['image'])
            ? $this->mediaService->thumbnail($story['image'], persistFull: false)
            : null;
        $caption = is_string($story['caption'] ?? null)
            ? self::truncateReplyPreview($story['caption'])
            : '';

        return [
            'id' => $story['id'],
            'authorId' => $story['userId'],
            'author' => [
                'id' => $story['userId'],
                'displayName' => $story['userDisplayName'] ?? null,
                'avatar' => $story['userImage'] ?? null,
            ],
            'caption' => $caption,
            'thumbnail' => $thumb !== null ? MediaService::previewDataUri($thumb) : null,
            'available' => true,
        ];
    }

    private function notifyParticipants(string $senderId, string $conversationId, array $formattedMessage): void
    {
        $participants = $this->participantRepo->findByConversation($conversationId);

        $sender = $this->userRepo->findById($senderId);
        $senderName = $sender['displayName'] ?? 'Jemand';
        $attachmentCount = count($formattedMessage['attachments'] ?? []);
        $isStoryReply = ($formattedMessage['replyToStory'] ?? null) !== null;
        $body = self::buildNotificationBody(
            $senderName,
            $formattedMessage['content'] ?? '',
            $attachmentCount,
            $isStoryReply,
            (string) ($formattedMessage['type'] ?? 'text'),
        );

        // Check Centrifugo presence for push suppression
        $channel = "chat:{$conversationId}";
        $presence = $this->centrifugoClient->presence($channel);
        $onlineUserIds = array_keys($presence);

        foreach ($participants as $participant) {
            if ($participant['userId'] === $senderId) {
                continue;
            }

            // Push suppression: skip push if recipient is connected to Centrifugo channel
            $suppressPush = in_array($participant['userId'], $onlineUserIds, true);

            $this->notificationService->create(
                userId: $participant['userId'],
                type: 'direct_message',
                title: '',
                body: $body,
                data: [
                    ['relation' => 'sender', 'object' => 'User', 'identifier' => $senderId],
                    ['relation' => 'conversation', 'object' => 'ChatConversation', 'identifier' => $conversationId],
                    ['relation' => 'message', 'object' => 'DirectMessage', 'identifier' => $formattedMessage['id']],
                ],
                dedupeKey: 'chat:' . $conversationId,
                suppressPush: $suppressPush,
            );
        }
    }

    public static function buildNotificationBody(
        string $senderName,
        string $content,
        int $attachmentCount,
        bool $isStoryReply = false,
        string $messageType = 'text',
    ): string {
        $preview = trim(preg_replace('/\s+/', ' ', $content) ?? '');
        if ($preview === '') {
            if ($messageType === 'sticker') {
                if ($isStoryReply) {
                    return $senderName . ' hat mit einem Sticker auf deine Story geantwortet.';
                }
                return $senderName . ' hat dir einen Sticker geschickt.';
            }
            if ($isStoryReply) {
                return $senderName . ' hat auf deine Story geantwortet.';
            }
            if ($attachmentCount === 1) {
                return $senderName . ' hat dir ein Bild geschickt.';
            }
            if ($attachmentCount > 1) {
                return $senderName . ' hat dir ' . $attachmentCount . ' Bilder geschickt.';
            }
            return $senderName . ' hat dir eine Nachricht geschickt.';
        }
        if (mb_strlen($preview) > self::NOTIFICATION_PREVIEW_LENGTH) {
            $preview = mb_substr($preview, 0, self::NOTIFICATION_PREVIEW_LENGTH) . '…';
        }
        if ($isStoryReply) {
            return $senderName . ' hat auf deine Story geantwortet: ' . $preview;
        }
        return $senderName . ': ' . $preview;
    }

    private static function stripFractionalSeconds(string $datetime): string
    {
        $dot = strpos($datetime, '.');
        return $dot !== false ? substr($datetime, 0, $dot) : $datetime;
    }
}
