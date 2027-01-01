<?php

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Sinclear\Api\Services\Cron\Tasks\CleanupForumPostsTask;

/**
 * Integrationstests fuer die 3-Jahres-Aufbewahrung von Forum-Posts.
 *
 * Benoetigen eine MySQL-Datenbank und laufen daher nur auf dem Server
 * (siehe AGENTS.md).
 */
final class ForumPostRetentionIntegrationTest extends TestCase
{
    private PDO $db;
    private CleanupForumPostsTask $task;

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
        $this->task = new CleanupForumPostsTask();
    }

    protected function tearDown(): void
    {
        foreach (['FeedPostComment', 'FeedPostVote', 'FeedPosts'] as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }
    }

    private function createSchema(): void
    {
        foreach (['FeedPostComment', 'FeedPostVote', 'FeedPosts'] as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }

        $this->db->exec("CREATE TABLE FeedPosts (
            id varchar(191) NOT NULL PRIMARY KEY,
            forumId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            type varchar(16) NOT NULL DEFAULT 'text',
            content text DEFAULT NULL,
            isDraft tinyint NOT NULL DEFAULT 0,
            keepForever tinyint(1) NOT NULL DEFAULT 0,
            createdAt datetime(3) NOT NULL,
            updatedAt datetime(3) NOT NULL,
            KEY idx_feed_posts_created (createdAt),
            KEY idx_feed_posts_retention (keepForever, createdAt)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE FeedPostComment (
            id varchar(191) NOT NULL PRIMARY KEY,
            postId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            parentId varchar(191) DEFAULT NULL,
            text text DEFAULT NULL,
            createdAt datetime(3) NOT NULL,
            updatedAt datetime(3) NOT NULL,
            KEY idx_feed_comment_post (postId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE FeedPostVote (
            id varchar(191) NOT NULL PRIMARY KEY,
            postId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            createdAt datetime(3) NOT NULL,
            UNIQUE KEY idx_feed_vote_user (postId, userId)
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

    private function insertPost(
        string $id,
        \DateTimeImmutable $createdAt,
        int $isDraft = 0,
        int $keepForever = 0,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO FeedPosts (id, forumId, userId, type, content, isDraft, keepForever, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $id,
            'forum-1',
            'user-1',
            'text',
            '{}',
            $isDraft,
            $keepForever,
            $createdAt->format('Y-m-d H:i:s.v'),
            $createdAt->format('Y-m-d H:i:s.v'),
        ]);
    }

    private function insertComment(string $id, string $postId, string $text): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO FeedPostComment (id, postId, userId, parentId, text, createdAt, updatedAt)
             VALUES (?, ?, ?, NULL, ?, NOW(3), NOW(3))'
        );
        $stmt->execute([$id, $postId, 'user-2', $text]);
    }

    private function insertVote(string $id, string $postId): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO FeedPostVote (id, postId, userId, createdAt)
             VALUES (?, ?, ?, NOW(3))'
        );
        $stmt->execute([$id, $postId, 'user-3']);
    }

    private function countRows(string $table, string $where): int
    {
        $stmt = $this->db->query("SELECT COUNT(*) FROM `$table` WHERE $where");
        return (int) $stmt->fetchColumn();
    }

    public function testDeletesExpiredPostsWithCommentsVotesAndDrafts(): void
    {
        $old = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-4 years');
        $recent = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-1 day');

        $this->insertPost('p-old', $old);
        $this->insertPost('p-old-draft', $old, 1);
        $this->insertPost('p-old-kept', $old, 0, 1);
        $this->insertPost('p-recent', $recent);

        $this->insertComment('c-old', 'p-old', 'Alter Kommentar');
        $this->insertVote('v-old', 'p-old');
        $this->insertComment('c-old-kept', 'p-old-kept', 'Geschuetzter Kommentar');
        $this->insertVote('v-old-kept', 'p-old-kept');
        $this->insertComment('c-recent', 'p-recent', 'Neuer Kommentar');
        $this->insertVote('v-recent', 'p-recent');
        $this->insertComment('c-orphan', 'p-missing', 'Verwaist');
        $this->insertVote('v-orphan', 'p-missing');

        $this->task->execute($this->container(), new NullLogger());

        $this->assertSame(0, $this->countRows('FeedPosts', "id IN ('p-old','p-old-draft')"));
        $this->assertSame(1, $this->countRows('FeedPosts', "id = 'p-old-kept'"));
        $this->assertSame(1, $this->countRows('FeedPosts', "id = 'p-recent'"));
        $this->assertSame(0, $this->countRows('FeedPostComment', "id = 'c-old'"));
        $this->assertSame(0, $this->countRows('FeedPostVote', "id = 'v-old'"));
        $this->assertSame(1, $this->countRows('FeedPostComment', "id = 'c-old-kept'"));
        $this->assertSame(1, $this->countRows('FeedPostVote', "id = 'v-old-kept'"));
        $this->assertSame(1, $this->countRows('FeedPostComment', "id = 'c-recent'"));
        $this->assertSame(1, $this->countRows('FeedPostVote', "id = 'v-recent'"));
        $this->assertSame(0, $this->countRows('FeedPostComment', "id = 'c-orphan'"));
        $this->assertSame(0, $this->countRows('FeedPostVote', "id = 'v-orphan'"));

        // Zweiter Lauf muss idempotent sein.
        $this->task->execute($this->container(), new NullLogger());
        $this->assertSame(1, $this->countRows('FeedPosts', "id = 'p-old-kept'"));
        $this->assertSame(1, $this->countRows('FeedPosts', "id = 'p-recent'"));
    }

    public function testDeletesBacklogAcrossMultipleBatches(): void
    {
        $old = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-4 years');

        $this->db->beginTransaction();
        for ($i = 1; $i <= 501; $i++) {
            $this->insertPost(sprintf('bulk-%03d', $i), $old);
        }
        $this->db->commit();

        $this->task->execute($this->container(), new NullLogger());

        $this->assertSame(0, $this->countRows('FeedPosts', "id LIKE 'bulk-%'"));
    }
}
