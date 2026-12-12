<?php

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Repository\FeedPostRepository;

/**
 * Integrationstests fuer den Foren-Feed (Filter, Sortierung, Zaehler).
 *
 * Benoetigen eine MySQL-Datenbank und laufen daher nur auf dem Server
 * (siehe AGENTS.md).
 */
final class ForumFeedIntegrationTest extends TestCase
{
    private PDO $db;
    private FeedPostRepository $repo;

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
        $this->seedData();
        $this->repo = new FeedPostRepository($this->db);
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
            'FeedPostComment', 'FeedPostVote', 'FeedPosts', 'ForumMember',
            'TravelTrip', 'Forum', 'User',
        ];
    }

    private function createSchema(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->tables() as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->db->exec("CREATE TABLE User (
            id varchar(191) NOT NULL PRIMARY KEY,
            displayName varchar(191) DEFAULT NULL,
            image varchar(255) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE Forum (
            id varchar(191) NOT NULL PRIMARY KEY,
            name varchar(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE TravelTrip (
            id varchar(191) NOT NULL PRIMARY KEY,
            forumId varchar(191) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE ForumMember (
            id varchar(191) NOT NULL PRIMARY KEY,
            forumId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            notificationsEnabled tinyint NOT NULL DEFAULT 1,
            createdAt datetime(3) NOT NULL,
            UNIQUE KEY idx_forum_member_user (forumId, userId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE FeedPosts (
            id varchar(191) NOT NULL PRIMARY KEY,
            forumId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            type varchar(16) NOT NULL DEFAULT 'text',
            content text DEFAULT NULL,
            isDraft tinyint NOT NULL DEFAULT 0,
            createdAt datetime(3) NOT NULL,
            updatedAt datetime(3) NOT NULL,
            KEY idx_feed_posts_forum (forumId),
            KEY idx_feed_posts_user (userId)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE FeedPostVote (
            id varchar(191) NOT NULL PRIMARY KEY,
            postId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            createdAt datetime(3) NOT NULL,
            UNIQUE KEY idx_feed_vote_user (postId, userId)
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
    }

    private function seedData(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $this->db->exec("INSERT INTO User (id, displayName) VALUES ('user-1', 'Feed-Nutzer')");
        $this->db->exec("INSERT INTO User (id, displayName) VALUES ('author-1', 'Autor')");

        foreach ([
            'forum-public' => 'Oeffentlich',
            'forum-member' => 'Mitglied',
            'forum-other-public' => 'Anderes Oeffentliches',
            'forum-trip-member' => 'Reise-Mitglied',
            'forum-trip-other' => 'Reise-Fremd',
        ] as $id => $name) {
            $stmt = $this->db->prepare('INSERT INTO Forum (id, name) VALUES (?, ?)');
            $stmt->execute([$id, $name]);
        }

        $this->db->exec("INSERT INTO ForumMember (id, forumId, userId, createdAt) VALUES ('fm-1', 'forum-member', 'user-1', NOW(3))");
        $this->db->exec("INSERT INTO ForumMember (id, forumId, userId, createdAt) VALUES ('fm-2', 'forum-trip-member', 'user-1', NOW(3))");
        $this->db->exec("INSERT INTO TravelTrip (id, forumId) VALUES ('trip-1', 'forum-trip-member')");
        $this->db->exec("INSERT INTO TravelTrip (id, forumId) VALUES ('trip-2', 'forum-trip-other')");

        $this->insertPost('p-new', 'forum-public', $now);
        $this->insertPost('p-with-interactions', 'forum-member', $now->modify('-2 days'));
        $this->insertPost('p-old-interactions', 'forum-public', $now->modify('-10 days'));
        $this->insertPost('p-trip-member', 'forum-trip-member', $now->modify('-1 day'));
        $this->insertPost('p-trip-other', 'forum-trip-other', $now->modify('-1 day'));
        $this->insertPost('p-other-public', 'forum-other-public', $now->modify('-3 days'));
        $this->insertPost('p-orphan', 'forum-missing', $now);

        $this->insertVote('v-1', 'p-with-interactions', 'user-1', $now->modify('-1 day'));
        foreach (['v-2' => 'user-2', 'v-3' => 'user-3', 'v-4' => 'user-4'] as $id => $voter) {
            $this->insertVote($id, 'p-old-interactions', $voter, $now->modify('-9 days'));
        }

        $this->insertComment('c-1', 'p-with-interactions', 'user-2', 'Kommentar 1', $now->modify('-1 day'));
        $this->insertComment('c-2', 'p-with-interactions', 'user-3', 'Kommentar 2', $now->modify('-2 hours'));
    }

    private function insertPost(
        string $id,
        string $forumId,
        \DateTimeImmutable $createdAt,
        int $isDraft = 0,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO FeedPosts (id, forumId, userId, type, content, isDraft, createdAt, updatedAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $id,
            $forumId,
            'author-1',
            'text',
            '{}',
            $isDraft,
            $createdAt->format('Y-m-d H:i:s.v'),
            $createdAt->format('Y-m-d H:i:s.v'),
        ]);
    }

    private function insertVote(
        string $id,
        string $postId,
        string $userId,
        \DateTimeImmutable $createdAt,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO FeedPostVote (id, postId, userId, createdAt) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$id, $postId, $userId, $createdAt->format('Y-m-d H:i:s.v')]);
    }

    private function insertComment(
        string $id,
        string $postId,
        string $userId,
        string $text,
        \DateTimeImmutable $createdAt,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO FeedPostComment (id, postId, userId, parentId, text, createdAt, updatedAt)
             VALUES (?, ?, ?, NULL, ?, ?, ?)'
        );
        $stmt->execute([
            $id,
            $postId,
            $userId,
            $text,
            $createdAt->format('Y-m-d H:i:s.v'),
            $createdAt->format('Y-m-d H:i:s.v'),
        ]);
    }

    /**
     * @param array{data: list<array<string, mixed>>, meta: array<string, mixed>} $result
     * @return list<string>
     */
    private function postIds(array $result): array
    {
        return array_map(static fn(array $row): string => (string) $row['id'], $result['data']);
    }

    public function testDefaultFeedIncludesVisibleForumsAndUsesNewestOrder(): void
    {
        $result = $this->repo->listFeedPosts(1, 20, 'user-1');

        self::assertSame(
            ['p-new', 'p-trip-member', 'p-with-interactions', 'p-other-public', 'p-old-interactions'],
            $this->postIds($result),
        );
        self::assertSame(5, $result['meta']['total']);
    }

    public function testMembersOnlyFiltersToJoinedForums(): void
    {
        $result = $this->repo->listFeedPosts(1, 20, 'user-1', membersOnly: true);

        self::assertSame(['p-trip-member', 'p-with-interactions'], $this->postIds($result));
        self::assertSame(2, $result['meta']['total']);
    }

    public function testInteractionsSortUsesWeightedScore(): void
    {
        $result = $this->repo->listFeedPosts(
            1,
            20,
            'user-1',
            sort: 'interactions',
        );

        self::assertSame(
            ['p-with-interactions', 'p-old-interactions', 'p-new', 'p-trip-member', 'p-other-public'],
            $this->postIds($result),
        );
        self::assertSame(5, (int) $result['data'][0]['interactionScore']);
        self::assertSame(3, (int) $result['data'][1]['interactionScore']);
    }

    public function testInteractionWindowKeepsZeroScorePostsAtTheBottom(): void
    {
        $result = $this->repo->listFeedPosts(
            1,
            20,
            'user-1',
            sort: 'interactions',
            interactionDays: 7,
        );

        self::assertSame(
            ['p-with-interactions', 'p-new', 'p-trip-member', 'p-other-public', 'p-old-interactions'],
            $this->postIds($result),
        );
        self::assertSame(5, $result['meta']['total']);

        $oldPost = $result['data'][4];
        self::assertSame('p-old-interactions', $oldPost['id']);
        self::assertSame(3, (int) $oldPost['upvoteCount']);
        self::assertSame(0, (int) $oldPost['commentCount']);
        self::assertSame(0, (int) $oldPost['interactionScore']);
    }

    public function testOnlyWithInteractionsFiltersZeroScorePosts(): void
    {
        $allTime = $this->repo->listFeedPosts(
            1,
            20,
            'user-1',
            sort: 'interactions',
            onlyWithInteractions: true,
        );
        self::assertSame(['p-with-interactions', 'p-old-interactions'], $this->postIds($allTime));
        self::assertSame(2, $allTime['meta']['total']);

        $windowed = $this->repo->listFeedPosts(
            1,
            20,
            'user-1',
            sort: 'interactions',
            interactionDays: 7,
            onlyWithInteractions: true,
        );
        self::assertSame(['p-with-interactions'], $this->postIds($windowed));
        self::assertSame(1, $windowed['meta']['total']);
    }

    public function testCountsAreNotMultipliedByJoins(): void
    {
        $result = $this->repo->listFeedPosts(
            1,
            20,
            'user-1',
            sort: 'interactions',
            onlyWithInteractions: true,
        );

        $post = $result['data'][0];
        self::assertSame('p-with-interactions', $post['id']);
        self::assertSame(1, (int) $post['upvoteCount']);
        self::assertSame(2, (int) $post['commentCount']);
        self::assertSame(5, (int) $post['interactionScore']);
        self::assertSame(1, (int) $post['hasVoted']);
    }

    public function testMembersOnlyCombinesWithInteractionWindow(): void
    {
        $result = $this->repo->listFeedPosts(
            1,
            20,
            'user-1',
            membersOnly: true,
            sort: 'interactions',
            interactionDays: 7,
            onlyWithInteractions: true,
        );

        self::assertSame(['p-with-interactions'], $this->postIds($result));
        self::assertSame(1, $result['meta']['total']);
    }
}
