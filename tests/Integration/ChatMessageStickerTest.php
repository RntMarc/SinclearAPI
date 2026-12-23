<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Repository\ChatConversationRepository;
use Sinclear\Api\Repository\ChatParticipantRepository;
use Sinclear\Api\Repository\DirectMessageAttachmentRepository;
use Sinclear\Api\Repository\DirectMessageRepository;
use Sinclear\Api\Repository\MessageReactionRepository;
use Sinclear\Api\Repository\NotificationPreferenceRepository;
use Sinclear\Api\Repository\NotificationRepository;
use Sinclear\Api\Repository\PushSubscriptionRepository;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Services\Centrifugo\ChatEventPublisher;
use Sinclear\Api\Services\DirectMessageService;
use Sinclear\Api\Services\ImageService;
use Sinclear\Api\Services\MediaService;
use Sinclear\Api\Services\MessageReactionService;
use Sinclear\Api\Services\NotificationPreferenceService;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Services\RateLimiter;
use Sinclear\Api\Tests\Unit\FakeCentrifugoClient;

/**
 * DB-dependent integration test for chat stickers.
 *
 * Runs on server via update.sh (requires MySQL/MariaDB and GD).
 */
final class ChatMessageStickerTest extends TestCase
{
    private const string TRANSPARENT_PNG =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /** 1x1 opaque PNG (RGBA, alpha = 255). */
    private const string OPAQUE_PNG =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==';

    private PDO $db;
    private DirectMessageService $service;
    private string $senderId;
    private string $receiverId;
    private string $conversationId;
    private string $storyId;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not available');
        }

        try {
            $this->db = new PDO(
                sprintf(
                    'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                    $_ENV['DB_HOST'] ?? '127.0.0.1',
                    $_ENV['DB_PORT'] ?? '3306',
                    $_ENV['DB_NAME'] ?? 'sinclear_test',
                ),
                $_ENV['DB_USER'] ?? 'root',
                $_ENV['DB_PASSWORD'] ?? '',
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ],
            );
            $this->db->exec("SET time_zone = '+00:00'");
        } catch (\Throwable) {
            $this->markTestSkipped('Database not available');
        }

        $this->senderId = 'stk-sender-' . bin2hex(random_bytes(4));
        $this->receiverId = 'stk-recv-' . bin2hex(random_bytes(4));
        $this->storyId = 'stk-story-' . bin2hex(random_bytes(4));

        $this->createSchema();
        $this->seed();

        $conversationRepo = new ChatConversationRepository($this->db);
        $participantRepo = new ChatParticipantRepository($this->db);
        $messageRepo = new DirectMessageRepository($this->db);
        $attachmentRepo = new DirectMessageAttachmentRepository($this->db);
        $userRepo = new UserRepository($this->db);
        $fakeClient = new FakeCentrifugoClient();
        $logger = new NullLogger();
        $media = new MediaService($logger);

        $this->service = new DirectMessageService(
            conversationRepo: $conversationRepo,
            participantRepo: $participantRepo,
            messageRepo: $messageRepo,
            attachmentRepo: $attachmentRepo,
            storyRepo: new StoryRepository($this->db),
            userRepo: $userRepo,
            notificationService: new NotificationService(
                notificationRepo: new NotificationRepository($this->db),
                pushSubRepo: new PushSubscriptionRepository($this->db),
                preferenceService: new NotificationPreferenceService(
                    new NotificationPreferenceRepository($this->db),
                ),
                logger: $logger,
            ),
            rateLimiter: new RateLimiter(),
            centrifugoClient: $fakeClient,
            eventPublisher: new ChatEventPublisher($fakeClient, $logger),
            reactionService: new MessageReactionService(
                new MessageReactionRepository($this->db),
                $messageRepo,
            ),
            imageService: new ImageService($logger, $media),
            mediaService: $media,
        );

        $this->conversationId = $this->service->openConversation($this->senderId, $this->receiverId)['conversation']['id'];
    }

    public function testSendStickerAndDisallowEdit(): void
    {
        $result = $this->service->sendMessageWithAttachments($this->senderId, $this->conversationId, [
            'attachments' => [
                ['kind' => 'sticker', 'image' => self::TRANSPARENT_PNG],
            ],
        ]);

        self::assertTrue($result['created']);
        $msg = $result['message'];
        self::assertSame('sticker', $msg['type']);
        self::assertSame('', $msg['content']);
        self::assertCount(1, $msg['attachments']);
        self::assertSame('sticker', $msg['attachments'][0]['kind']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sticker_not_editable');
        $this->service->editMessage($this->senderId, $msg['id'], 'nope');
    }

    public function testSendStickerWithStoryReplyIsAllowed(): void
    {
        $result = $this->service->sendMessageWithAttachments($this->senderId, $this->conversationId, [
            'attachments' => [
                ['kind' => 'sticker', 'image' => self::TRANSPARENT_PNG],
            ],
            'replyToStoryId' => $this->storyId,
        ]);

        self::assertTrue($result['created']);
        self::assertSame('sticker', $result['message']['type']);
        self::assertSame($this->storyId, $result['message']['replyToStoryId']);
    }

    public function testRejectsStickerWithText(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid_sticker');
        $this->service->sendMessageWithAttachments($this->senderId, $this->conversationId, [
            'content' => 'Caption not allowed',
            'attachments' => [
                ['kind' => 'sticker', 'image' => self::TRANSPARENT_PNG],
            ],
        ]);
    }

    public function testRejectsMultipleStickers(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid_sticker');
        $this->service->sendMessageWithAttachments($this->senderId, $this->conversationId, [
            'attachments' => [
                ['kind' => 'sticker', 'image' => self::TRANSPARENT_PNG],
                ['kind' => 'sticker', 'image' => self::TRANSPARENT_PNG],
            ],
        ]);
    }

    public function testRejectsStickerWithoutAlpha(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('image_missing_alpha');
        $this->service->sendMessageWithAttachments($this->senderId, $this->conversationId, [
            'attachments' => [
                ['kind' => 'sticker', 'image' => self::OPAQUE_PNG],
            ],
        ]);
    }

    private function seed(): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO User (id, email, passwordHash, displayName) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$this->senderId, $this->senderId . '@example.test', 'x', 'Sender']);
        $stmt->execute([$this->receiverId, $this->receiverId . '@example.test', 'x', 'Receiver']);

        $storyStmt = $this->db->prepare(
            "INSERT INTO Story (id, userId, image, caption, expiresAt) VALUES (?, ?, ?, 'Hi', DATE_ADD(NOW(), INTERVAL 1 DAY))"
        );
        $storyStmt->execute([$this->storyId, $this->receiverId, self::OPAQUE_PNG]);
    }

    private function createSchema(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([
            'NotificationPreference',
            'Notification',
            'PushSubscription',
            'MessageReaction',
            'DirectMessageAttachment',
            'DirectMessage',
            'ChatParticipant',
            'ChatConversation',
            'Story',
            'TravelTrip',
            'User',
        ] as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->db->exec('
            CREATE TABLE User (
                id varchar(191) NOT NULL PRIMARY KEY,
                email varchar(191) NOT NULL UNIQUE,
                passwordHash varchar(191) NOT NULL,
                displayName varchar(191) NOT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                birthday datetime(3) DEFAULT NULL,
                isAdmin tinyint NOT NULL DEFAULT 0,
                discordId varchar(191) DEFAULT NULL,
                image text DEFAULT NULL,
                discordAvatarHash varchar(255) DEFAULT NULL
            )
        ');
        $this->db->exec('
            CREATE TABLE TravelTrip (
                id varchar(191) NOT NULL PRIMARY KEY,
                name varchar(255) NOT NULL,
                state varchar(32) NOT NULL DEFAULT \'active\'
            )
        ');
        $this->db->exec('
            CREATE TABLE Story (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                tripId varchar(191) DEFAULT NULL,
                image longtext NOT NULL,
                caption text DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                expiresAt datetime(3) NOT NULL,
                KEY idx_story_user_created (userId, createdAt),
                KEY idx_story_trip_created (tripId, createdAt),
                KEY idx_story_expires (expiresAt),
                CONSTRAINT fk_story_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE,
                CONSTRAINT fk_story_trip FOREIGN KEY (tripId) REFERENCES TravelTrip (id) ON DELETE CASCADE
            )
        ');
        $this->db->exec("
            CREATE TABLE ChatConversation (
                id varchar(191) NOT NULL PRIMARY KEY,
                type enum('direct','group') NOT NULL DEFAULT 'direct',
                name varchar(255) DEFAULT NULL,
                image text DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                updatedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3)
            )
        ");
        $this->db->exec('
            CREATE TABLE ChatParticipant (
                conversationId varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                joinedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                lastReadSeq bigint unsigned NOT NULL DEFAULT 0,
                lastSeenAt datetime(3) DEFAULT NULL,
                PRIMARY KEY (conversationId, userId),
                KEY idx_participant_user (userId),
                CONSTRAINT fk_participant_conversation FOREIGN KEY (conversationId) REFERENCES ChatConversation (id) ON DELETE CASCADE,
                CONSTRAINT fk_participant_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ');
        $this->db->exec("
            CREATE TABLE DirectMessage (
                id varchar(191) NOT NULL PRIMARY KEY,
                seq bigint unsigned NOT NULL AUTO_INCREMENT,
                conversationId varchar(191) NOT NULL,
                senderId varchar(191) NOT NULL,
                type enum('text','image','location','sticker') NOT NULL DEFAULT 'text',
                content text NOT NULL,
                payload json DEFAULT NULL,
                clientId varchar(64) DEFAULT NULL,
                replyToMessageId varchar(191) DEFAULT NULL,
                replyToStoryId varchar(191) DEFAULT NULL,
                isStoryReply tinyint(1) NOT NULL DEFAULT 0,
                editedAt datetime(3) DEFAULT NULL,
                deletedAt datetime(3) DEFAULT NULL,
                deletedBy varchar(191) DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                UNIQUE KEY uk_dm_seq (seq),
                KEY idx_dm_conversation_seq (conversationId, seq),
                KEY idx_dm_sender (senderId),
                KEY idx_dm_reply_to (replyToMessageId),
                KEY idx_dm_conv_sender_created (conversationId, senderId, createdAt),
                UNIQUE KEY uk_dm_sender_client (senderId, clientId),
                CONSTRAINT fk_dm_conversation FOREIGN KEY (conversationId) REFERENCES ChatConversation (id) ON DELETE CASCADE,
                CONSTRAINT fk_dm_sender FOREIGN KEY (senderId) REFERENCES User (id) ON DELETE CASCADE,
                CONSTRAINT fk_dm_reply_to FOREIGN KEY (replyToMessageId) REFERENCES DirectMessage (id) ON DELETE SET NULL,
                CONSTRAINT fk_dm_reply_to_story FOREIGN KEY (replyToStoryId) REFERENCES Story (id) ON DELETE SET NULL
            )
        ");
        $this->db->exec("
            CREATE TABLE DirectMessageAttachment (
                id varchar(191) NOT NULL PRIMARY KEY,
                messageId varchar(191) NOT NULL,
                kind enum('image','sticker') NOT NULL DEFAULT 'image',
                content longtext NOT NULL,
                contentHash char(64) NOT NULL,
                mimeType varchar(64) NOT NULL,
                width int unsigned NOT NULL,
                height int unsigned NOT NULL,
                sizeBytes int unsigned NOT NULL,
                position tinyint unsigned NOT NULL DEFAULT 0,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                KEY idx_dma_message_position (messageId, position),
                KEY idx_dma_hash (contentHash),
                CONSTRAINT fk_dma_message FOREIGN KEY (messageId) REFERENCES DirectMessage (id) ON DELETE CASCADE
            )
        ");
        $this->db->exec('
            CREATE TABLE MessageReaction (
                id varchar(191) NOT NULL PRIMARY KEY,
                messageId varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                emoji varchar(32) NOT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                UNIQUE KEY uk_reaction_msg_user_emoji (messageId, userId, emoji),
                KEY idx_reaction_message (messageId),
                CONSTRAINT fk_reaction_message FOREIGN KEY (messageId) REFERENCES DirectMessage (id) ON DELETE CASCADE,
                CONSTRAINT fk_reaction_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ');
        $this->db->exec('
            CREATE TABLE Notification (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                type varchar(64) NOT NULL,
                dedupeKey varchar(191) DEFAULT NULL,
                title varchar(255) NOT NULL,
                body text NOT NULL,
                data json DEFAULT NULL,
                isRead tinyint(1) NOT NULL DEFAULT 0,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                KEY idx_notification_user_read_created (userId, isRead, createdAt),
                KEY idx_notification_dedupe (userId, dedupeKey, isRead),
                CONSTRAINT fk_notification_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ');
        $this->db->exec("
            CREATE TABLE NotificationPreference (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                type varchar(64) NOT NULL,
                state varchar(16) NOT NULL DEFAULT 'enabled',
                data json DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                updatedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                UNIQUE KEY idx_notifpref_user_type (userId, type)
            )
        ");
        $this->db->exec("
            CREATE TABLE PushSubscription (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                type varchar(20) NOT NULL,
                endpoint text NOT NULL,
                endpointHash char(64) CHARACTER SET ascii COLLATE ascii_bin
                    GENERATED ALWAYS AS (SHA2(endpoint, 256)) STORED,
                p256dh text DEFAULT NULL,
                auth text DEFAULT NULL,
                userAgent varchar(255) DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                lastSeenAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                lastSuccessAt datetime(3) DEFAULT NULL,
                lastErrorAt datetime(3) DEFAULT NULL,
                lastError varchar(255) DEFAULT NULL,
                consecutiveFailures int NOT NULL DEFAULT 0,
                UNIQUE KEY idx_pushsub_endpoint_hash (endpointHash),
                KEY idx_pushsub_user (userId),
                KEY idx_pushsub_last_seen (lastSeenAt),
                KEY idx_pushsub_failures (consecutiveFailures),
                CONSTRAINT fk_push_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ");
    }
}
