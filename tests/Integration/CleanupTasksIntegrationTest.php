<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Sinclear\Api\Repository\TravelPlanEventRepository;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredOtpTokensTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredStoriesTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupExpiredTokensTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupOldDirectMessagesTask;
use Sinclear\Api\Services\Cron\Tasks\CleanupOldNotificationsTask;

/**
 * Integrationstests fuer Datenbank-Cleanup-Tasks und Loesch-Konsistenz.
 *
 * Benoetigen eine MySQL-Datenbank und laufen daher auf dem Server (AGENTS.md).
 */
final class CleanupTasksIntegrationTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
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

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->tables() as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** @return list<string> */
    private function tables(): array
    {
        return [
            'WebauthnChallenge',
            'DavToken',
            'LaMetricToken',
            'McpApiKey',
            'OtpToken',
            'StoryView',
            'StoryReaction',
            'StoryOverlay',
            'Story',
            'Notification',
            'TravelChat',
            'DirectMessage',
            'ChatConversation',
            'TravelPlanEvent',
        ];
    }

    private function createSchema(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->tables() as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->db->exec("CREATE TABLE WebauthnChallenge (
            id varchar(191) NOT NULL PRIMARY KEY,
            challenge varchar(191) NOT NULL,
            userId varchar(191) DEFAULT NULL,
            expiresAt datetime(3) NOT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE DavToken (
            id varchar(191) NOT NULL PRIMARY KEY,
            userId varchar(191) NOT NULL,
            label varchar(255) NOT NULL,
            keyHash varchar(64) NOT NULL,
            expiresAt datetime NOT NULL,
            lastUsedAt datetime DEFAULT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE LaMetricToken (
            id varchar(191) NOT NULL PRIMARY KEY,
            userId varchar(191) NOT NULL,
            label varchar(100) NOT NULL DEFAULT 'LaMetric Time',
            token varchar(64) NOT NULL,
            expiresAt datetime NOT NULL,
            lastUsedAt datetime(3) DEFAULT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE McpApiKey (
            id varchar(191) NOT NULL PRIMARY KEY,
            userId varchar(191) NOT NULL,
            label varchar(100) NOT NULL,
            keyHash varchar(64) NOT NULL,
            expiresAt datetime NOT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE OtpToken (
            id varchar(191) NOT NULL PRIMARY KEY,
            email varchar(191) NOT NULL,
            code varchar(6) NOT NULL,
            attempts int NOT NULL DEFAULT 0,
            type varchar(20) NOT NULL DEFAULT 'email_otp',
            sessionId varchar(191) DEFAULT NULL,
            expiresAt datetime(3) NOT NULL,
            usedAt datetime(3) DEFAULT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE Story (
            id varchar(191) NOT NULL PRIMARY KEY,
            userId varchar(191) NOT NULL,
            tripId varchar(191) DEFAULT NULL,
            image longtext NOT NULL,
            caption text DEFAULT NULL,
            createdAt datetime(3) NOT NULL,
            expiresAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE StoryView (
            id varchar(191) NOT NULL PRIMARY KEY,
            storyId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            viewedAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE StoryReaction (
            id varchar(191) NOT NULL PRIMARY KEY,
            storyId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            emoji varchar(32) NOT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE StoryOverlay (
            id varchar(191) NOT NULL PRIMARY KEY,
            storyId varchar(191) NOT NULL,
            type varchar(32) NOT NULL,
            targetId varchar(191) NOT NULL,
            parentId varchar(191) DEFAULT NULL,
            label varchar(255) NOT NULL,
            x double NOT NULL,
            y double NOT NULL,
            width double NOT NULL,
            height double NOT NULL,
            rotation double NOT NULL DEFAULT 0,
            position int NOT NULL DEFAULT 0,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE Notification (
            id varchar(191) NOT NULL PRIMARY KEY,
            userId varchar(191) NOT NULL,
            type varchar(64) NOT NULL,
            title varchar(255) NOT NULL DEFAULT '',
            body text NOT NULL,
            isRead tinyint(1) NOT NULL DEFAULT 0,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE ChatConversation (
            id varchar(191) NOT NULL PRIMARY KEY,
            type enum('direct','group') NOT NULL DEFAULT 'direct',
            name varchar(255) DEFAULT NULL,
            createdAt datetime(3) NOT NULL,
            updatedAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE DirectMessage (
            id varchar(191) NOT NULL PRIMARY KEY,
            conversationId varchar(191) NOT NULL,
            senderId varchar(191) NOT NULL,
            content text NOT NULL,
            replyToStoryId varchar(191) DEFAULT NULL,
            isStoryReply tinyint(1) NOT NULL DEFAULT 0,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE TravelChat (
            id varchar(191) NOT NULL PRIMARY KEY,
            conversationId varchar(191) NOT NULL,
            tripId varchar(191) DEFAULT NULL,
            eventId varchar(191) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE TravelPlanEvent (
            id varchar(191) NOT NULL PRIMARY KEY,
            tripId varchar(191) NOT NULL,
            name varchar(255) NOT NULL,
            isConfirmed tinyint NOT NULL DEFAULT 0,
            confirmedEventId varchar(191) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function container(): ContainerInterface
    {
        return new class ($this->db) implements ContainerInterface {
            public function __construct(private readonly PDO $pdo) {}

            public function get(string $id)
            {
                return $this->pdo;
            }

            public function has(string $id): bool
            {
                return $id === PDO::class;
            }
        };
    }

    private function countRows(string $table, string $where = '1'): int
    {
        $stmt = $this->db->query("SELECT COUNT(*) FROM `$table` WHERE $where");
        return (int) $stmt->fetchColumn();
    }

    public function testCleanupExpiredTokensDeletesExpiredAndKeepsActive(): void
    {
        $this->db->exec("INSERT INTO WebauthnChallenge (id, challenge, expiresAt, createdAt)
                         VALUES ('ch-old', 'v', DATE_SUB(NOW(3), INTERVAL 1 MINUTE), NOW(3)),
                                ('ch-ok',  'v', DATE_ADD(NOW(3), INTERVAL 10 MINUTE), NOW(3))");

        $this->db->exec("INSERT INTO DavToken (id, userId, label, keyHash, expiresAt, createdAt)
                         VALUES ('dav-old', 'u1', 'old', 'h1', DATE_SUB(NOW(), INTERVAL 1 DAY), NOW(3)),
                                ('dav-ok',  'u1', 'ok',  'h2', DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(3))");

        $this->db->exec("INSERT INTO LaMetricToken (id, userId, token, expiresAt, createdAt)
                         VALUES ('lm-old', 'u1', 't1', DATE_SUB(NOW(), INTERVAL 1 DAY), NOW(3)),
                                ('lm-ok',  'u2', 't2', DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(3))");

        $this->db->exec("INSERT INTO McpApiKey (id, userId, label, keyHash, expiresAt, createdAt)
                         VALUES ('mcp-old', 'u1', 'old', 'k1', DATE_SUB(NOW(), INTERVAL 1 DAY), NOW(3)),
                                ('mcp-ok',  'u1', 'ok',  'k2', DATE_ADD(NOW(), INTERVAL 30 DAY), NOW(3))");

        (new CleanupExpiredTokensTask())->execute($this->container(), new NullLogger());

        $this->assertSame(0, $this->countRows('WebauthnChallenge', "id = 'ch-old'"));
        $this->assertSame(1, $this->countRows('WebauthnChallenge', "id = 'ch-ok'"));
        $this->assertSame(0, $this->countRows('DavToken', "id = 'dav-old'"));
        $this->assertSame(1, $this->countRows('DavToken', "id = 'dav-ok'"));
        $this->assertSame(0, $this->countRows('LaMetricToken', "id = 'lm-old'"));
        $this->assertSame(1, $this->countRows('LaMetricToken', "id = 'lm-ok'"));
        $this->assertSame(0, $this->countRows('McpApiKey', "id = 'mcp-old'"));
        $this->assertSame(1, $this->countRows('McpApiKey', "id = 'mcp-ok'"));
    }

    public function testCleanupExpiredStoriesRespectsGracePeriod(): void
    {
        $this->db->exec("INSERT INTO Story (id, userId, image, createdAt, expiresAt)
                         VALUES ('s-old',   'u1', 'img', DATE_SUB(NOW(3), INTERVAL 40 DAY), DATE_SUB(NOW(3), INTERVAL 33 DAY)),
                                ('s-grace', 'u1', 'img', DATE_SUB(NOW(3), INTERVAL 15 DAY), DATE_SUB(NOW(3), INTERVAL 8 DAY)),
                                ('s-live',  'u1', 'img', NOW(3), DATE_ADD(NOW(3), INTERVAL 7 DAY))");

        $this->db->exec("INSERT INTO StoryView (id, storyId, userId, viewedAt)
                         VALUES ('sv-old', 's-old', 'u2', NOW(3)),
                                ('sv-grace', 's-grace', 'u2', NOW(3))");

        $this->db->exec("INSERT INTO StoryReaction (id, storyId, userId, emoji, createdAt)
                         VALUES ('sr-old', 's-old', 'u2', '🔥', NOW(3)),
                                ('sr-grace', 's-grace', 'u2', '🔥', NOW(3))");

        $this->db->exec("INSERT INTO StoryOverlay (id, storyId, type, targetId, label, x, y, width, height, createdAt)
                         VALUES ('so-old', 's-old', 'forum_post', 'fp-1', 'Beitrag', 0.1, 0.1, 0.2, 0.1, NOW(3)),
                                ('so-grace', 's-grace', 'forum_post', 'fp-2', 'Beitrag', 0.1, 0.1, 0.2, 0.1, NOW(3))");

        (new CleanupExpiredStoriesTask())->execute($this->container(), new NullLogger());

        $this->assertSame(0, $this->countRows('Story', "id = 's-old'"));
        $this->assertSame(0, $this->countRows('StoryView', "storyId = 's-old'"));
        $this->assertSame(0, $this->countRows('StoryReaction', "storyId = 's-old'"));
        $this->assertSame(0, $this->countRows('StoryOverlay', "storyId = 's-old'"));
        $this->assertSame(1, $this->countRows('Story', "id = 's-grace'"));
        $this->assertSame(1, $this->countRows('StoryView', "storyId = 's-grace'"));
        $this->assertSame(1, $this->countRows('StoryReaction', "storyId = 's-grace'"));
        $this->assertSame(1, $this->countRows('StoryOverlay', "storyId = 's-grace'"));
        $this->assertSame(1, $this->countRows('Story', "id = 's-live'"));
    }

    public function testCleanupOldNotificationsRespectsReadAndUnreadRetention(): void
    {
        $this->db->exec("INSERT INTO Notification (id, userId, type, title, body, isRead, createdAt)
                         VALUES ('n-read-old',   'u1', 'test', 't', 'b', 1, DATE_SUB(NOW(3), INTERVAL 95 DAY)),
                                ('n-read-new',   'u1', 'test', 't', 'b', 1, DATE_SUB(NOW(3), INTERVAL 30 DAY)),
                                ('n-unread-old', 'u1', 'test', 't', 'b', 0, DATE_SUB(NOW(3), INTERVAL 185 DAY)),
                                ('n-unread-new', 'u1', 'test', 't', 'b', 0, DATE_SUB(NOW(3), INTERVAL 120 DAY))");

        (new CleanupOldNotificationsTask())->execute($this->container(), new NullLogger());

        $this->assertSame(0, $this->countRows('Notification', "id = 'n-read-old'"));
        $this->assertSame(1, $this->countRows('Notification', "id = 'n-read-new'"));
        $this->assertSame(0, $this->countRows('Notification', "id = 'n-unread-old'"));
        $this->assertSame(1, $this->countRows('Notification', "id = 'n-unread-new'"));
    }

    public function testCleanupDirectMessagesPreservesEmptyTravelChatConversations(): void
    {
        $this->db->exec("INSERT INTO ChatConversation (id, type, name, createdAt, updatedAt)
                         VALUES ('conv-orphan', 'direct', NULL, DATE_SUB(NOW(3), INTERVAL 5 DAY), DATE_SUB(NOW(3), INTERVAL 5 DAY)),
                                ('conv-travel', 'group', 'Reise', DATE_SUB(NOW(3), INTERVAL 5 DAY), DATE_SUB(NOW(3), INTERVAL 5 DAY)),
                                ('conv-active', 'direct', NULL, DATE_SUB(NOW(3), INTERVAL 5 DAY), NOW(3))");

        $this->db->exec("INSERT INTO TravelChat (id, conversationId, tripId) VALUES ('tc-1', 'conv-travel', 'trip-1')");
        $this->db->exec("INSERT INTO DirectMessage (id, conversationId, senderId, content, createdAt)
                         VALUES ('dm-new', 'conv-active', 'u1', 'Hi', NOW(3)),
                                ('dm-old', 'conv-orphan', 'u1', 'Alt', DATE_SUB(NOW(3), INTERVAL 95 DAY))");

        (new CleanupOldDirectMessagesTask())->execute($this->container(), new NullLogger());

        $this->assertSame(0, $this->countRows('DirectMessage', "id = 'dm-old'"));
        $this->assertSame(1, $this->countRows('DirectMessage', "id = 'dm-new'"));
        $this->assertSame(0, $this->countRows('ChatConversation', "id = 'conv-orphan'"));
        $this->assertSame(1, $this->countRows('ChatConversation', "id = 'conv-travel'"));
        $this->assertSame(1, $this->countRows('ChatConversation', "id = 'conv-active'"));
    }

    public function testCleanupExpiredOtpTokensKeepsRecentUsedForRateLimiting(): void
    {
        $this->db->exec("INSERT INTO OtpToken (id, email, code, expiresAt, usedAt, createdAt)
                         VALUES ('otp-expired',  'a@b.de', '111111', DATE_SUB(NOW(3), INTERVAL 1 MINUTE), NULL, DATE_SUB(NOW(3), INTERVAL 20 MINUTE)),
                                ('otp-used-old', 'a@b.de', '222222', DATE_ADD(NOW(3), INTERVAL 10 MINUTE), DATE_SUB(NOW(3), INTERVAL 2 DAY), DATE_SUB(NOW(3), INTERVAL 2 DAY)),
                                ('otp-used-new', 'a@b.de', '333333', DATE_ADD(NOW(3), INTERVAL 10 MINUTE), NOW(3), NOW(3)),
                                ('otp-active',   'a@b.de', '444444', DATE_ADD(NOW(3), INTERVAL 10 MINUTE), NULL, NOW(3))");

        (new CleanupExpiredOtpTokensTask())->execute($this->container(), new NullLogger());

        $this->assertSame(0, $this->countRows('OtpToken', "id = 'otp-expired'"));
        $this->assertSame(0, $this->countRows('OtpToken', "id = 'otp-used-old'"));
        $this->assertSame(1, $this->countRows('OtpToken', "id = 'otp-used-new'"));
        $this->assertSame(1, $this->countRows('OtpToken', "id = 'otp-active'"));
    }

    public function testClearConfirmedEventNullsTravelPlanEventReference(): void
    {
        $this->db->exec("INSERT INTO TravelPlanEvent (id, tripId, name, isConfirmed, confirmedEventId)
                         VALUES ('tpe-1', 'trip-1', 'Museum', 1, 'ev-1'),
                                ('tpe-2', 'trip-1', 'Park',   1, 'ev-2')");

        (new TravelPlanEventRepository($this->db))->clearConfirmedEvent('ev-1');

        $this->assertSame(1, $this->countRows('TravelPlanEvent', "id = 'tpe-1' AND confirmedEventId IS NULL"));
        $this->assertSame(1, $this->countRows('TravelPlanEvent', "id = 'tpe-2' AND confirmedEventId = 'ev-2'"));
    }
}
