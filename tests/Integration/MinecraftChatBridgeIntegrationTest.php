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
use Sinclear\Api\Repository\GameAccountRepository;
use Sinclear\Api\Repository\MessageReactionRepository;
use Sinclear\Api\Repository\NotificationPreferenceRepository;
use Sinclear\Api\Repository\NotificationRepository;
use Sinclear\Api\Repository\PushSubscriptionRepository;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Repository\UserPreferenceRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Services\Centrifugo\CentrifugoTokenService;
use Sinclear\Api\Services\Centrifugo\ChatEventPublisher;
use Sinclear\Api\Services\DirectMessageService;
use Sinclear\Api\Services\ImageService;
use Sinclear\Api\Services\MediaService;
use Sinclear\Api\Services\MessageReactionService;
use Sinclear\Api\Services\Minecraft\MinecraftChatService;
use Sinclear\Api\Services\NotificationPreferenceService;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Services\RateLimiter;
use Sinclear\Api\Services\UserPreferenceService;
use Sinclear\Api\Tests\Unit\FakeCentrifugoClient;

/**
 * DB-dependent integration test for the Minecraft chat bridge service.
 *
 * Runs on server via update.sh (requires MySQL/MariaDB).
 * Skips automatically when DB is unavailable.
 */
final class MinecraftChatBridgeIntegrationTest extends TestCase
{
    private const string PLAYER_UUID = 'ca48cfb5-bfcb-4f25-bbbf-966cb5892c80';

    private PDO $db;
    private UserPreferenceService $preferenceService;
    private MinecraftChatService $service;
    private FakeCentrifugoClient $fakeClient;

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
        } catch (\PDOException) {
            $this->markTestSkipped('Database not available');
        }

        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([
            'NotificationPreference', 'Notification', 'PushSubscription',
            'MessageReaction', 'DirectMessageAttachment', 'DirectMessage',
            'ChatParticipant', 'ChatConversation', 'GameAccount', 'UserPreferences', 'User',
        ] as $table) {
            $this->db->exec("DROP TABLE IF EXISTS {$table}");
        }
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
            CREATE TABLE UserPreferences (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL UNIQUE,
                language varchar(10) NOT NULL DEFAULT 'de',
                theme enum('light','dark') NOT NULL DEFAULT 'dark',
                primaryColor varchar(20) NOT NULL DEFAULT 'var(--primary)',
                timezone varchar(191) DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                updatedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                emailVisibility tinyint(1) NOT NULL DEFAULT 1,
                birthdayVisibility tinyint(1) NOT NULL DEFAULT 1,
                syncAvatarFromDiscord tinyint(1) NOT NULL DEFAULT 1,
                onboardingCompleted tinyint(1) NOT NULL DEFAULT 0,
                discordVisibility tinyint(1) NOT NULL DEFAULT 1,
                fluxerVisibility tinyint(1) NOT NULL DEFAULT 1,
                matrixVisibility tinyint(1) NOT NULL DEFAULT 1,
                signalVisibility tinyint(1) NOT NULL DEFAULT 1,
                whatsappVisibility tinyint(1) NOT NULL DEFAULT 1,
                unsplashVisibility tinyint(1) NOT NULL DEFAULT 1,
                instagramVisibility tinyint(1) NOT NULL DEFAULT 1,
                mastodonVisibility tinyint(1) NOT NULL DEFAULT 1,
                pixelfedVisibility tinyint(1) NOT NULL DEFAULT 1,
                blueskyVisibility tinyint(1) NOT NULL DEFAULT 1,
                youtubeVisibility tinyint(1) NOT NULL DEFAULT 1,
                twitchVisibility tinyint(1) NOT NULL DEFAULT 1,
                minecraftChatEnabled tinyint(1) NOT NULL DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $this->db->exec("
            CREATE TABLE GameAccount (
                id varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                game varchar(50) NOT NULL,
                accountId varchar(191) NOT NULL,
                displayName varchar(191) DEFAULT NULL,
                avatarUrl varchar(1024) DEFAULT NULL,
                profile JSON DEFAULT NULL,
                lastSyncedAt datetime(3) DEFAULT NULL,
                createdAt datetime(3) NOT NULL,
                updatedAt datetime(3) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY GameAccount_user_game_key (userId, game),
                UNIQUE KEY GameAccount_game_accountId_unique (game, accountId)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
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
                PRIMARY KEY (conversationId, userId)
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
                UNIQUE KEY uk_dm_seq (seq)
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
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
            )
        ");

        $this->db->exec("
            CREATE TABLE MessageReaction (
                id varchar(191) NOT NULL PRIMARY KEY,
                messageId varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                emoji varchar(32) NOT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                UNIQUE KEY uk_reaction_msg_user_emoji (messageId, userId, emoji)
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
                PRIMARY KEY (id)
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
                UNIQUE KEY idx_pushsub_endpoint_hash (endpointHash)
            )
        ");

        foreach ([
            'alice' => 'Alice',
            'bob' => 'Bob',
            'carol' => 'Carol',
        ] as $id => $name) {
            $this->db->prepare(
                "INSERT INTO User (id, email, passwordHash, displayName) VALUES (?, ?, 'x', ?)"
            )->execute([$id, $id . '@test.de', $name]);
        }

        $gameAccountRepo = new GameAccountRepository($this->db);
        $gameAccountRepo->upsert('alice', 'minecraft', self::PLAYER_UUID, 'AliceMC', null, null);

        $this->db->exec("INSERT INTO ChatConversation (id, type) VALUES ('conv-bob', 'direct')");
        $this->db->exec("INSERT INTO ChatConversation (id, type) VALUES ('conv-carol', 'direct')");
        $this->db->exec("INSERT INTO ChatConversation (id, type) VALUES ('group-1', 'group')");
        $this->db->exec("INSERT INTO ChatConversation (id, type) VALUES ('conv-other', 'direct')");

        foreach ([
            ['conv-bob', 'alice'],
            ['conv-bob', 'bob'],
            ['conv-carol', 'alice'],
            ['conv-carol', 'carol'],
            ['group-1', 'alice'],
            ['group-1', 'bob'],
            ['conv-other', 'bob'],
            ['conv-other', 'carol'],
        ] as [$conversationId, $userId]) {
            $this->db->prepare(
                'INSERT INTO ChatParticipant (conversationId, userId, lastReadSeq) VALUES (?, ?, 0)'
            )->execute([$conversationId, $userId]);
        }

        $messageRepo = new DirectMessageRepository($this->db);
        for ($i = 1; $i <= 6; $i++) {
            $messageRepo->create([
                'conversationId' => 'conv-bob',
                'senderId' => 'bob',
                'content' => 'Bob Nachricht ' . $i,
            ]);
        }
        $messageRepo->create([
            'conversationId' => 'conv-bob',
            'senderId' => 'alice',
            'content' => 'Alice eigene Nachricht',
        ]);
        $messageRepo->create([
            'conversationId' => 'conv-carol',
            'senderId' => 'carol',
            'content' => 'Carol Nachricht',
        ]);
        $messageRepo->create([
            'conversationId' => 'group-1',
            'senderId' => 'bob',
            'content' => 'Gruppen Nachricht',
        ]);

        $userRepo = new UserRepository($this->db);
        $this->preferenceService = new UserPreferenceService(new UserPreferenceRepository($this->db));
        $conversationRepo = new ChatConversationRepository($this->db);
        $participantRepo = new ChatParticipantRepository($this->db);
        $this->fakeClient = new FakeCentrifugoClient();
        $eventPublisher = new ChatEventPublisher(client: $this->fakeClient, logger: new NullLogger());
        $notificationService = new NotificationService(
            notificationRepo: new NotificationRepository($this->db),
            pushSubRepo: new PushSubscriptionRepository($this->db),
            preferenceService: new NotificationPreferenceService(
                new NotificationPreferenceRepository($this->db),
            ),
            logger: new NullLogger(),
        );
        $directMessageService = new DirectMessageService(
            conversationRepo: $conversationRepo,
            participantRepo: $participantRepo,
            messageRepo: $messageRepo,
            attachmentRepo: new DirectMessageAttachmentRepository($this->db),
            storyRepo: new StoryRepository($this->db),
            userRepo: $userRepo,
            notificationService: $notificationService,
            rateLimiter: new RateLimiter(),
            centrifugoClient: $this->fakeClient,
            eventPublisher: $eventPublisher,
            reactionService: new MessageReactionService(
                new MessageReactionRepository($this->db),
                $messageRepo,
            ),
            imageService: new ImageService(new NullLogger(), new MediaService(new NullLogger())),
            mediaService: new MediaService(new NullLogger()),
        );

        $this->service = new MinecraftChatService(
            gameAccountRepo: $gameAccountRepo,
            userRepo: $userRepo,
            preferenceService: $this->preferenceService,
            tokenService: new CentrifugoTokenService('test-secret', 900, 'sinclear-api', 'centrifugo'),
            conversationRepo: $conversationRepo,
            participantRepo: $participantRepo,
            messageRepo: $messageRepo,
            messageService: $directMessageService,
            rateLimiter: new RateLimiter(),
            centrifugoAvailable: true,
            centrifugoWsUrl: 'wss://chat.test/connection/websocket',
            tokenTtl: 300,
            sessionRateLimitPerMinute: 30,
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([
            'NotificationPreference', 'Notification', 'PushSubscription',
            'MessageReaction', 'DirectMessageAttachment', 'DirectMessage',
            'ChatParticipant', 'ChatConversation', 'GameAccount', 'UserPreferences', 'User',
        ] as $table) {
            $this->db->exec("DROP TABLE IF EXISTS {$table}");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function testSessionReturnsMinecraftTokenAndDirectConversationsWithUnread(): void
    {
        $result = $this->service->session(self::PLAYER_UUID);

        $this->assertSame('alice', $result['userId']);
        $this->assertSame('Alice', $result['displayName']);
        $this->assertSame('wss://chat.test/connection/websocket', $result['url']);
        $this->assertArrayHasKey('expiresAt', $result);

        $tokenPayload = (new CentrifugoTokenService('test-secret', 900, 'sinclear-api', 'centrifugo'))
            ->parseToken($result['token']);
        $this->assertNotNull($tokenPayload);
        $this->assertSame('alice', $tokenPayload->sub);
        $this->assertSame('minecraft', $tokenPayload->info->source);
        $this->assertSame('minecraft', $tokenPayload->meta->source);

        $conversations = $result['conversations'];
        $this->assertCount(2, $conversations, 'Group conversations must be excluded');

        $byId = [];
        foreach ($conversations as $conversation) {
            $byId[$conversation['id']] = $conversation;
        }
        $this->assertArrayNotHasKey('group-1', $byId);
        $this->assertArrayHasKey('conv-bob', $byId);
        $this->assertArrayHasKey('conv-carol', $byId);

        $bob = $byId['conv-bob'];
        $this->assertSame('bob', $bob['otherUser']['id']);
        $this->assertSame('Bob', $bob['otherUser']['displayName']);
        $this->assertSame(6, $bob['unreadCount']);
        $this->assertSame(0, $bob['lastReadSeq']);
        $this->assertSame(7, $bob['lastSeq']);
        $this->assertCount(5, $bob['unreadMessages']);
        $this->assertSame([2, 3, 4, 5, 6], array_column($bob['unreadMessages'], 'seq'));
        $this->assertSame('Bob Nachricht 6', $bob['unreadMessages'][4]['content']);
        $this->assertSame('Bob', $bob['unreadMessages'][4]['senderName']);

        $carol = $byId['conv-carol'];
        $this->assertSame(1, $carol['unreadCount']);
        $this->assertCount(1, $carol['unreadMessages']);
    }

    public function testSessionRejectsUnlinkedPlayer(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not_linked');

        $this->service->session('00000000-0000-4000-8000-000000000000');
    }

    public function testSessionRejectsInvalidUuid(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('invalid_uuid');

        $this->service->session('not-a-uuid');
    }

    public function testSessionRejectsDisabledChat(): void
    {
        $this->preferenceService->update('alice', ['minecraftChatEnabled' => false]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('chat_disabled');

        $this->service->session(self::PLAYER_UUID);
    }

    public function testMarkReadUpdatesLastReadSeqAndPublishesReadEvent(): void
    {
        $this->service->markRead(self::PLAYER_UUID, 'conv-bob', 6);

        $stmt = $this->db->prepare(
            "SELECT lastReadSeq FROM ChatParticipant WHERE conversationId = 'conv-bob' AND userId = 'alice'"
        );
        $stmt->execute();
        $this->assertSame(6, (int) $stmt->fetchColumn());

        $this->assertSame('chat:conv-bob', $this->fakeClient->publishedChannel);
        $this->assertSame('read', $this->fakeClient->publishedData['type']);
        $this->assertSame(6, $this->fakeClient->publishedData['lastReadSeq']);
        $this->assertSame('alice', $this->fakeClient->publishedData['userId']);

        $conversations = $this->service->conversations(self::PLAYER_UUID);
        $bob = array_values(array_filter(
            $conversations,
            static fn (array $conversation): bool => $conversation['id'] === 'conv-bob',
        ))[0];
        $this->assertSame(0, $bob['unreadCount']);
        $this->assertSame([], $bob['unreadMessages']);
        $this->assertSame(6, $bob['lastReadSeq']);
    }

    public function testMarkReadForbiddenForNonParticipant(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('forbidden');

        $this->service->markRead(self::PLAYER_UUID, 'conv-other', 1);
    }

    public function testMarkReadRejectsGroupConversation(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('forbidden');

        $this->service->markRead(self::PLAYER_UUID, 'group-1', 1);
    }
}
