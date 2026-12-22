<?php

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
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
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\DirectMessagePolicy;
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
 * DB-dependent integration test for chat image attachments.
 *
 * Runs on server via update.sh (requires MySQL/MariaDB). Skips locally when the
 * DB or PDO extension is unavailable.
 */
class ChatMessageAttachmentTest extends TestCase
{
    private const string PNG_A =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private PDO $db;
    private DirectMessageService $service;
    private DirectMessageAttachmentRepository $attachmentRepo;
    private DirectMessageRepository $messageRepo;
    private FakeCentrifugoClient $fakeClient;

    private string $senderId;
    private string $receiverId;

    /** @var array<string, string> */
    private array $images;

    protected function setUp(): void
    {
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

        // Unique per test method: the file-backed RateLimiter is shared across
        // test classes in one PHPUnit process, so reusing fixed user IDs would
        // leak the 20-messages/minute chat limit into other tests.
        $this->senderId = 'att-sender-' . bin2hex(random_bytes(4));
        $this->receiverId = 'att-recv-' . bin2hex(random_bytes(4));

        $this->createSchema();
        $this->seed();

        $conversationRepo = new ChatConversationRepository($this->db);        $participantRepo = new ChatParticipantRepository($this->db);
        $this->messageRepo = new DirectMessageRepository($this->db);
        $this->attachmentRepo = new DirectMessageAttachmentRepository($this->db);
        $userRepo = new UserRepository($this->db);
        $this->fakeClient = new FakeCentrifugoClient();
        $media = new MediaService(new \Psr\Log\NullLogger());

        $this->service = new DirectMessageService(
            conversationRepo: $conversationRepo,
            participantRepo: $participantRepo,
            messageRepo: $this->messageRepo,
            attachmentRepo: $this->attachmentRepo,
            storyRepo: new StoryRepository($this->db),
            userRepo: $userRepo,
            notificationService: new NotificationService(
                notificationRepo: new NotificationRepository($this->db),
                pushSubRepo: new PushSubscriptionRepository($this->db),
                preferenceService: new NotificationPreferenceService(
                    new NotificationPreferenceRepository($this->db)
                ),
                logger: new \Psr\Log\NullLogger(),
            ),
            rateLimiter: new RateLimiter(),
            centrifugoClient: $this->fakeClient,
            eventPublisher: new ChatEventPublisher(
                client: $this->fakeClient,
                logger: new \Psr\Log\NullLogger(),
            ),
            reactionService: new MessageReactionService(
                new MessageReactionRepository($this->db),
                $this->messageRepo,
            ),
            imageService: new ImageService(new \Psr\Log\NullLogger(), $media),
            mediaService: $media,
        );

        // A second, byte-wise distinct image without needing GD.
        $decoded = base64_decode(self::PNG_A, true);
        $this->images = [
            'a' => self::PNG_A,
            'b' => base64_encode($decoded . "\x01"),
        ];
    }

    public function testImageMessagePersistsAttachmentsInOrder(): void
    {
        $result = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'content' => 'Zwei Bilder',
            'attachments' => [
                ['kind' => 'image', 'image' => $this->images['a']],
                ['kind' => 'image', 'image' => $this->images['b']],
            ],
        ]);

        $this->assertTrue($result['created']);
        $message = $result['message'];
        $this->assertSame('image', $message['type']);
        $this->assertCount(2, $message['attachments']);
        $this->assertSame([0, 1], array_column($message['attachments'], 'position'));
        $this->assertSame($this->images['a'], $message['attachments'][0]['image']);
        $this->assertSame($this->images['b'], $message['attachments'][1]['image']);

        $rows = $this->attachmentRepo->findByMessageId($message['id']);
        $this->assertCount(2, $rows);
        $this->assertSame([0, 1], array_map(static fn (array $row) => (int) $row['position'], $rows));
    }

    public function testRealtimeEventContainsPreviewOnly(): void
    {
        $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);

        $event = $this->fakeClient->publishedData['message'] ?? [];
        $this->assertArrayHasKey('attachments', $event);
        $image = $event['attachments'][0]['image'] ?? null;

        $this->assertNotSame($this->images['a'], $image);
        $this->assertTrue(
            $image === null || str_contains((string) $image, 'preview=1'),
            'event attachment must be a preview data URI or null',
        );
    }

    public function testClientIdRetryReturnsExistingMessageWithoutDuplicate(): void
    {
        $first = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'clientId' => 'retry-1',
            'attachments' => [['image' => $this->images['a']]],
        ]);
        $second = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'clientId' => 'retry-1',
            'attachments' => [['image' => $this->images['a']]],
        ]);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['message']['id'], $second['message']['id']);
        $this->assertSame(1, $this->countMessages());
    }

    public function testHashDedupeWithinWindowReturnsExistingMessage(): void
    {
        $first = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'content' => 'Erster Versuch',
            'attachments' => [['image' => $this->images['a']]],
        ]);
        // Retry without clientId and with different caption: the ordered hash
        // set is identical, so it counts as a retry.
        $second = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'content' => 'Zweiter Versuch',
            'attachments' => [['image' => $this->images['a']]],
        ]);

        $this->assertFalse($second['created']);
        $this->assertSame($first['message']['id'], $second['message']['id']);
        $this->assertSame(1, $this->countMessages());
    }

    public function testSameImageInAnotherConversationCreatesNewMessage(): void
    {
        $this->db->exec("INSERT INTO ChatConversation (id, type) VALUES ('other-conv', 'direct')");
        $participantStmt = $this->db->prepare(
            'INSERT INTO ChatParticipant (conversationId, userId) VALUES (?, ?)'
        );
        $participantStmt->execute(['other-conv', $this->senderId]);
        $participantStmt->execute(['other-conv', $this->receiverId]);

        $first = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);
        $second = $this->service->sendMessageWithAttachments($this->senderId, 'other-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);

        $this->assertTrue($second['created']);
        $this->assertNotSame($first['message']['id'], $second['message']['id']);
        $this->assertSame(2, $this->countMessages());
    }

    public function testSameImageFromOtherSenderCreatesNewMessage(): void
    {
        $first = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);
        $second = $this->service->sendMessageWithAttachments($this->receiverId, 'test-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);

        $this->assertTrue($second['created']);
        $this->assertNotSame($first['message']['id'], $second['message']['id']);
    }

    public function testReorderedAttachmentSetCreatesNewMessage(): void
    {
        $first = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [
                ['image' => $this->images['a']],
                ['image' => $this->images['b']],
            ],
        ]);
        $second = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [
                ['image' => $this->images['b']],
                ['image' => $this->images['a']],
            ],
        ]);

        $this->assertTrue($second['created']);
        $this->assertNotSame($first['message']['id'], $second['message']['id']);
    }

    public function testDuplicateOutsideWindowCreatesNewMessage(): void
    {
        $first = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);

        $this->db->prepare(
            'UPDATE DirectMessage SET createdAt = DATE_SUB(NOW(3), INTERVAL 11 MINUTE) WHERE id = ?'
        )->execute([$first['message']['id']]);

        $second = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);

        $this->assertTrue($second['created']);
        $this->assertNotSame($first['message']['id'], $second['message']['id']);
    }

    public function testTooManyAttachmentsIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too_many_attachments');

        $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => array_fill(0, 6, ['image' => $this->images['a']]),
        ]);
    }

    public function testSoftDeleteRemovesAttachments(): void
    {
        $result = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);
        $messageId = $result['message']['id'];

        $this->service->deleteMessage($this->senderId, $messageId);

        $this->assertSame([], $this->attachmentRepo->findByMessageId($messageId));
        $this->assertNull(
            $this->service->findAttachmentFull($result['message']['attachments'][0]['id']),
        );
    }

    public function testFullAttachmentLookupAndPolicy(): void
    {
        $result = $this->service->sendMessageWithAttachments($this->senderId, 'test-conv', [
            'attachments' => [['image' => $this->images['a']]],
        ]);
        $attachmentId = $result['message']['attachments'][0]['id'];

        $full = $this->service->findAttachmentFull($attachmentId);
        $this->assertNotNull($full);
        $this->assertSame($this->images['a'], $full['content']);
        $this->assertSame('test-conv', $full['conversationId']);

        $policy = new DirectMessagePolicy(new ChatParticipantRepository($this->db));
        $sender = new AuthenticatedUser($this->senderId, 's1@test.de', false, 'jti');
        $stranger = new AuthenticatedUser('stranger-1', 'x@test.de', false, 'jti');
        $admin = new AuthenticatedUser('admin-1', 'a@test.de', true, 'jti');

        $this->assertTrue($policy->canAccess($sender, $full['conversationId']));
        $this->assertFalse($policy->canAccess($stranger, $full['conversationId']));
        $this->assertTrue($policy->canAccess($admin, $full['conversationId']));
    }

    private function countMessages(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM DirectMessage')->fetchColumn();
    }

    private function seed(): void
    {
        $userStmt = $this->db->prepare(
            'INSERT INTO User (id, email, passwordHash, displayName) VALUES (?, ?, ?, ?)'
        );
        $userStmt->execute([$this->senderId, $this->senderId . '@test.de', 'x', 'Alice']);
        $userStmt->execute([$this->receiverId, $this->receiverId . '@test.de', 'x', 'Bob']);

        $this->db->exec("INSERT INTO ChatConversation (id, type) VALUES ('test-conv', 'direct')");

        $participantStmt = $this->db->prepare(
            'INSERT INTO ChatParticipant (conversationId, userId) VALUES (?, ?)'
        );
        $participantStmt->execute(['test-conv', $this->senderId]);
        $participantStmt->execute(['test-conv', $this->receiverId]);
    }

    private function createSchema(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([
            'NotificationPreference', 'Notification', 'PushSubscription', 'MessageReaction',
            'DirectMessageAttachment', 'DirectMessage', 'ChatParticipant', 'ChatConversation', 'User',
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
                KEY idx_participant_user (userId),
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
                KEY idx_dm_conv_sender_created (conversationId, senderId, createdAt),
                CONSTRAINT fk_dm_conversation FOREIGN KEY (conversationId) REFERENCES ChatConversation (id) ON DELETE CASCADE,
                CONSTRAINT fk_dm_sender FOREIGN KEY (senderId) REFERENCES User (id) ON DELETE CASCADE,
                CONSTRAINT fk_dm_reply_to FOREIGN KEY (replyToMessageId) REFERENCES DirectMessage (id) ON DELETE SET NULL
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
                KEY idx_dma_message_position (messageId, position),
                KEY idx_dma_hash (contentHash),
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
                KEY idx_reaction_message (messageId),
                CONSTRAINT fk_reaction_message FOREIGN KEY (messageId) REFERENCES DirectMessage (id) ON DELETE CASCADE,
                CONSTRAINT fk_reaction_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE Notification (
                id varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                type varchar(64) NOT NULL,
                dedupeKey varchar(191) DEFAULT NULL,
                title varchar(255) NOT NULL,
                body text NOT NULL,
                data json DEFAULT NULL,
                isRead tinyint(1) NOT NULL DEFAULT 0,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                PRIMARY KEY (id),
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
}
