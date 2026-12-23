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
 * DB-dependent integration test for story replies in chat.
 *
 * Runs on server via update.sh (requires MySQL/MariaDB).
 * Skips automatically when DB is unavailable.
 */
final class StoryReplyTest extends TestCase
{
    private const string SAMPLE_PNG_BASE64 =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private PDO $db;
    private DirectMessageService $service;
    private StoryRepository $storyRepo;
    private FakeCentrifugoClient $fakeClient;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql extension not available');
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
        } catch (\PDOException $e) {
            $this->markTestSkipped('Database not available: ' . $e->getMessage());
        }

        $this->recreateSchema();
        $this->seedUsersAndConversations();

        $messageRepo = new DirectMessageRepository($this->db);
        $this->storyRepo = new StoryRepository($this->db);
        $this->fakeClient = new FakeCentrifugoClient();
        $media = new MediaService(new NullLogger());

        $this->service = new DirectMessageService(
            conversationRepo: new ChatConversationRepository($this->db),
            participantRepo: new ChatParticipantRepository($this->db),
            messageRepo: $messageRepo,
            attachmentRepo: new DirectMessageAttachmentRepository($this->db),
            storyRepo: $this->storyRepo,
            userRepo: new UserRepository($this->db),
            notificationService: new NotificationService(
                notificationRepo: new NotificationRepository($this->db),
                pushSubRepo: new PushSubscriptionRepository($this->db),
                preferenceService: new NotificationPreferenceService(
                    new NotificationPreferenceRepository($this->db),
                ),
                logger: new NullLogger(),
            ),
            rateLimiter: new RateLimiter(),
            centrifugoClient: $this->fakeClient,
            eventPublisher: new ChatEventPublisher($this->fakeClient, new NullLogger()),
            reactionService: new MessageReactionService(
                new MessageReactionRepository($this->db),
                $messageRepo,
            ),
            imageService: new ImageService(new NullLogger(), $media),
            mediaService: $media,
        );
    }

    private function recreateSchema(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->db->exec('DROP TABLE IF EXISTS NotificationPreference');
        $this->db->exec('DROP TABLE IF EXISTS Notification');
        $this->db->exec('DROP TABLE IF EXISTS PushSubscription');
        $this->db->exec('DROP TABLE IF EXISTS MessageReaction');
        $this->db->exec('DROP TABLE IF EXISTS DirectMessageAttachment');
        $this->db->exec('DROP TABLE IF EXISTS DirectMessage');
        $this->db->exec('DROP TABLE IF EXISTS ChatParticipant');
        $this->db->exec('DROP TABLE IF EXISTS ChatConversation');
        $this->db->exec('DROP TABLE IF EXISTS StoryReaction');
        $this->db->exec('DROP TABLE IF EXISTS StoryView');
        $this->db->exec('DROP TABLE IF EXISTS Story');
        $this->db->exec('DROP TABLE IF EXISTS TravelTrip');
        $this->db->exec('DROP TABLE IF EXISTS User');
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->db->exec("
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
        ");

        $this->db->exec("
            CREATE TABLE TravelTrip (
                id varchar(191) NOT NULL PRIMARY KEY,
                name varchar(255) NOT NULL,
                state varchar(32) NOT NULL DEFAULT 'active'
            )
        ");

        $this->db->exec("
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
        ");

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

        $this->db->exec("
            CREATE TABLE ChatParticipant (
                conversationId varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                joinedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                lastReadSeq bigint unsigned NOT NULL DEFAULT 0,
                lastSeenAt datetime(3) DEFAULT NULL,
                PRIMARY KEY (conversationId, userId),
                CONSTRAINT fk_participant_conversation FOREIGN KEY (conversationId) REFERENCES ChatConversation (id) ON DELETE CASCADE,
                CONSTRAINT fk_participant_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE DirectMessage (
                id varchar(191) NOT NULL PRIMARY KEY,
                seq bigint unsigned NOT NULL AUTO_INCREMENT,
                conversationId varchar(191) NOT NULL,
                senderId varchar(191) NOT NULL,
                type enum('text','image','location') NOT NULL DEFAULT 'text',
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
                KEY idx_dm_reply_to_story (replyToStoryId),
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
                kind enum('image') NOT NULL DEFAULT 'image',
                content longtext NOT NULL,
                contentHash char(64) NOT NULL,
                mimeType varchar(64) NOT NULL,
                width int unsigned NOT NULL,
                height int unsigned NOT NULL,
                sizeBytes int unsigned NOT NULL,
                position tinyint unsigned NOT NULL DEFAULT 0,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                KEY idx_dma_message (messageId, position),
                CONSTRAINT fk_dma_message FOREIGN KEY (messageId) REFERENCES DirectMessage (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE MessageReaction (
                id varchar(191) NOT NULL PRIMARY KEY,
                messageId varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                emoji varchar(32) NOT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                UNIQUE KEY uk_reaction_msg_user_emoji (messageId, userId, emoji),
                CONSTRAINT fk_reaction_message FOREIGN KEY (messageId) REFERENCES DirectMessage (id) ON DELETE CASCADE,
                CONSTRAINT fk_reaction_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE Notification (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                type varchar(64) NOT NULL,
                dedupeKey varchar(191) DEFAULT NULL,
                title varchar(255) NOT NULL DEFAULT '',
                body text NOT NULL,
                data json DEFAULT NULL,
                isRead tinyint(1) NOT NULL DEFAULT 0,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                KEY idx_notification_user_read_created (userId, isRead, createdAt),
                KEY idx_notification_dedupe (userId, dedupeKey, isRead),
                CONSTRAINT fk_notification_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE NotificationPreference (
                id varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                type varchar(64) NOT NULL,
                state varchar(16) NOT NULL DEFAULT 'enabled',
                data json DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                updatedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                PRIMARY KEY (id),
                UNIQUE KEY idx_notifpref_user_type (userId, type)
            )
        ");

        $this->db->exec("
            CREATE TABLE PushSubscription (
                id varchar(191) NOT NULL,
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
                PRIMARY KEY (id),
                UNIQUE KEY idx_pushsub_endpoint_hash (endpointHash),
                KEY idx_pushsub_user (userId),
                KEY idx_pushsub_last_seen (lastSeenAt),
                KEY idx_pushsub_failures (consecutiveFailures),
                CONSTRAINT fk_push_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ");
    }

    private function seedUsersAndConversations(): void
    {
        $this->db->exec(
            "INSERT INTO User (id, email, passwordHash, displayName) VALUES
             ('sr-alice', 'sr-alice@test.local', 'x', 'Alice'),
             ('sr-bob', 'sr-bob@test.local', 'x', 'Bob'),
             ('sr-charlie', 'sr-charlie@test.local', 'x', 'Charlie')"
        );

        $this->db->exec(
            "INSERT INTO ChatConversation (id, type, createdAt, updatedAt) VALUES
             ('sr-dm-ab', 'direct', NOW(3), NOW(3)),
             ('sr-group', 'group', NOW(3), NOW(3))"
        );

        $this->db->exec(
            "INSERT INTO ChatParticipant (conversationId, userId, joinedAt, lastReadSeq) VALUES
             ('sr-dm-ab', 'sr-alice', NOW(3), 0),
             ('sr-dm-ab', 'sr-bob', NOW(3), 0),
             ('sr-group', 'sr-alice', NOW(3), 0),
             ('sr-group', 'sr-bob', NOW(3), 0)"
        );
    }

    private function createStory(string $id, string $userId, ?string $caption = 'Urlaub!', int $offsetDays = 7): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO Story (id, userId, image, caption, createdAt, expiresAt)
             VALUES (?, ?, ?, ?, NOW(3), DATE_ADD(NOW(3), INTERVAL ? DAY))'
        );
        $stmt->execute([$id, $userId, self::SAMPLE_PNG_BASE64, $caption, $offsetDays]);
    }

    public function testReplyToActiveStoryEmbedsQuoteAndSendsCustomNotification(): void
    {
        $this->createStory('sr-story-1', 'sr-alice', 'Sonnenuntergang!');

        $msg = $this->service->sendMessage('sr-bob', 'sr-dm-ab', [
            'content' => 'Mega Bild!',
            'replyToStoryId' => 'sr-story-1',
        ]);

        $this->assertSame('sr-story-1', $msg['replyToStoryId']);
        $this->assertNotNull($msg['replyToStory']);
        $this->assertTrue($msg['replyToStory']['available']);
        $this->assertSame('sr-story-1', $msg['replyToStory']['id']);
        $this->assertSame('sr-alice', $msg['replyToStory']['authorId']);
        $this->assertSame('Sonnenuntergang!', $msg['replyToStory']['caption']);

        $stmt = $this->db->prepare(
            "SELECT body FROM Notification WHERE userId = 'sr-alice' AND type = 'direct_message' ORDER BY createdAt DESC LIMIT 1"
        );
        $stmt->execute();
        $this->assertSame('Bob hat auf deine Story geantwortet: Mega Bild!', $stmt->fetchColumn());
    }

    public function testReplyToStoryRejectsGroupChat(): void
    {
        $this->createStory('sr-story-group', 'sr-alice');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('reply_story_invalid');

        $this->service->sendMessage('sr-bob', 'sr-group', [
            'content' => 'Hi',
            'replyToStoryId' => 'sr-story-group',
        ]);
    }

    public function testReplyToStoryRejectsOwnStory(): void
    {
        $this->createStory('sr-story-own', 'sr-bob');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('reply_story_invalid');

        $this->service->sendMessage('sr-bob', 'sr-dm-ab', [
            'content' => 'Hi',
            'replyToStoryId' => 'sr-story-own',
        ]);
    }

    public function testReplyToStoryRejectsDifferentAuthor(): void
    {
        $this->createStory('sr-story-charlie', 'sr-charlie');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('reply_story_invalid');

        $this->service->sendMessage('sr-bob', 'sr-dm-ab', [
            'content' => 'Hi',
            'replyToStoryId' => 'sr-story-charlie',
        ]);
    }

    public function testReplyToStoryRejectsExpiredStory(): void
    {
        $this->createStory('sr-story-expired', 'sr-alice', 'Alt', -1);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('reply_story_expired');

        $this->service->sendMessage('sr-bob', 'sr-dm-ab', [
            'content' => 'Zu spät',
            'replyToStoryId' => 'sr-story-expired',
        ]);
    }

    public function testReplyToStoryRejectsMutualExclusionWithMessageReply(): void
    {
        $this->createStory('sr-story-both', 'sr-alice');
        $parent = $this->service->sendMessage('sr-alice', 'sr-dm-ab', ['content' => 'Basis']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid_reply_target');

        $this->service->sendMessage('sr-bob', 'sr-dm-ab', [
            'content' => 'Konflikt',
            'replyToMessageId' => $parent['id'],
            'replyToStoryId' => 'sr-story-both',
        ]);
    }

    public function testReplyToStoryRejectsAttachments(): void
    {
        $this->createStory('sr-story-att', 'sr-alice');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid_payload');

        $this->service->sendMessageWithAttachments('sr-bob', 'sr-dm-ab', [
            'content' => 'Mit Bild',
            'replyToStoryId' => 'sr-story-att',
            'attachments' => [
                ['kind' => 'image', 'image' => self::SAMPLE_PNG_BASE64],
            ],
        ]);
    }

    public function testDeletedAndExpiredStoriesRenderUnavailablePlaceholder(): void
    {
        $this->createStory('sr-story-del', 'sr-alice', 'Weg');
        $this->service->sendMessage('sr-bob', 'sr-dm-ab', [
            'content' => 'Cool!',
            'replyToStoryId' => 'sr-story-del',
        ]);

        // Expire first
        $this->db->exec("UPDATE Story SET expiresAt = DATE_SUB(NOW(3), INTERVAL 1 DAY) WHERE id = 'sr-story-del'");
        $messages = $this->service->getMessages('sr-bob', 'sr-dm-ab')['data'];
        $this->assertFalse($messages[0]['replyToStory']['available']);
        $this->assertNull($messages[0]['replyToStory']['id']);

        // Delete story row completely
        $this->storyRepo->delete('sr-story-del');
        $messages = $this->service->getMessages('sr-bob', 'sr-dm-ab')['data'];
        $this->assertNotNull($messages[0]['replyToStory']);
        $this->assertFalse($messages[0]['replyToStory']['available']);
        $this->assertNull($messages[0]['replyToStoryId']);
    }
}
