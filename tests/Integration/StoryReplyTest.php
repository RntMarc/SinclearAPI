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

        $dsn = getenv('TEST_DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=sinclear_test;charset=utf8mb4';
        $user = getenv('TEST_DB_USER') ?: 'root';
        $pass = getenv('TEST_DB_PASS') ?: '';

        try {
            $this->db = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (\Throwable $e) {
            $this->markTestSkipped('Test database not available: ' . $e->getMessage());
        }

        $this->db->beginTransaction();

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

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    private function seedUsersAndConversations(): void
    {
        $this->db->exec(
            "INSERT INTO User (id, email, displayName) VALUES
             ('sr-alice', 'sr-alice@test.local', 'Alice'),
             ('sr-bob', 'sr-bob@test.local', 'Bob'),
             ('sr-charlie', 'sr-charlie@test.local', 'Charlie')"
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
