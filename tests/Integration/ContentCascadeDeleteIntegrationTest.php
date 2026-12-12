<?php

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Repository\DiscoverPlaceRepository;
use Sinclear\Api\Repository\FeedbackSuggestionRepository;

/**
 * Integrationstests fuer die projektweite Loeschregel:
 * abhaengige Content-Zeilen ohne eigenstaendigen Mehrwert werden mitgeloescht.
 *
 * Die Test-Schemata enthalten bewusst keine FKs, damit die Anwendungs-
 * Loeschpfade in den Repositories geprueft werden. Die DB-Level-Absicherung
 * liegt zusaetzlich in der Cascade-Migration.
 */
final class ContentCascadeDeleteIntegrationTest extends TestCase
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
        foreach ($this->tables() as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        return [
            'FeedbackSuggestion', 'FeedbackVote', 'FeedbackComment',
            'DiscoverPlace', 'DiscoverReview', 'DiscoverBookmark',
            'DiscoverGastronomy', 'DiscoverPlaceSubmission',
        ];
    }

    private function createSchema(): void
    {
        foreach ($this->tables() as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }

        $this->db->exec("CREATE TABLE FeedbackSuggestion (
            id varchar(191) NOT NULL PRIMARY KEY,
            userId varchar(191) NOT NULL,
            title varchar(255) NOT NULL,
            description text DEFAULT NULL,
            createdAt datetime(3) NOT NULL,
            updatedAt datetime(3) NOT NULL,
            status varchar(32) NOT NULL DEFAULT 'submitted'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE FeedbackVote (
            id varchar(191) NOT NULL PRIMARY KEY,
            suggestionId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE FeedbackComment (
            id varchar(191) NOT NULL PRIMARY KEY,
            suggestionId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            parentId varchar(191) DEFAULT NULL,
            text text DEFAULT NULL,
            createdAt datetime(3) NOT NULL,
            updatedAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE DiscoverPlace (
            id varchar(191) NOT NULL PRIMARY KEY
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE DiscoverReview (
            id varchar(191) NOT NULL PRIMARY KEY,
            placeId varchar(191) NOT NULL,
            userId varchar(191) NOT NULL,
            rating tinyint NOT NULL,
            comment text DEFAULT NULL,
            photo text DEFAULT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE DiscoverBookmark (
            id varchar(191) NOT NULL PRIMARY KEY,
            userId varchar(191) NOT NULL,
            placeId varchar(191) NOT NULL,
            createdAt datetime(3) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE DiscoverGastronomy (
            id varchar(191) NOT NULL PRIMARY KEY,
            placeId varchar(191) NOT NULL,
            cuisine varchar(191) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->db->exec("CREATE TABLE DiscoverPlaceSubmission (
            id varchar(191) NOT NULL PRIMARY KEY,
            userId varchar(191) NOT NULL,
            name varchar(255) NOT NULL,
            targetPlaceId varchar(191) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function countRows(string $table, string $where): int
    {
        $stmt = $this->db->query("SELECT COUNT(*) FROM `$table` WHERE $where");
        return (int) $stmt->fetchColumn();
    }

    public function testDeletingFeedbackSuggestionRemovesVotesAndComments(): void
    {
        $this->db->exec("INSERT INTO FeedbackSuggestion (id, userId, title, createdAt, updatedAt)
                         VALUES ('s-1', 'user-1', 'Idee', NOW(3), NOW(3))");
        $this->db->exec("INSERT INTO FeedbackVote (id, suggestionId, userId, createdAt)
                         VALUES ('v-1', 's-1', 'user-2', NOW(3))");
        $this->db->exec("INSERT INTO FeedbackComment (id, suggestionId, userId, parentId, text, createdAt, updatedAt)
                         VALUES ('c-1', 's-1', 'user-2', NULL, 'Kommentar', NOW(3), NOW(3))");
        $this->db->exec("INSERT INTO FeedbackComment (id, suggestionId, userId, parentId, text, createdAt, updatedAt)
                         VALUES ('c-2', 's-1', 'user-3', 'c-1', 'Antwort', NOW(3), NOW(3))");

        (new FeedbackSuggestionRepository($this->db))->delete('s-1');

        $this->assertSame(0, $this->countRows('FeedbackSuggestion', "id = 's-1'"));
        $this->assertSame(0, $this->countRows('FeedbackVote', "suggestionId = 's-1'"));
        $this->assertSame(0, $this->countRows('FeedbackComment', "suggestionId = 's-1'"));
    }

    public function testDeletingDiscoverPlaceRemovesReviewsBookmarksAndGastronomy(): void
    {
        $this->db->exec("INSERT INTO DiscoverPlace (id) VALUES ('place-1')");
        $this->db->exec("INSERT INTO DiscoverReview (id, placeId, userId, rating, createdAt)
                         VALUES ('r-1', 'place-1', 'user-1', 5, NOW(3))");
        $this->db->exec("INSERT INTO DiscoverBookmark (id, userId, placeId, createdAt)
                         VALUES ('b-1', 'user-1', 'place-1', NOW(3))");
        $this->db->exec("INSERT INTO DiscoverGastronomy (id, placeId, cuisine)
                         VALUES ('g-1', 'place-1', 'italienisch')");
        $this->db->exec("INSERT INTO DiscoverPlaceSubmission (id, userId, name, targetPlaceId)
                         VALUES ('sub-1', 'user-1', 'Einsendung', 'place-1')");

        (new DiscoverPlaceRepository($this->db))->delete('place-1');

        $this->assertSame(0, $this->countRows('DiscoverPlace', "id = 'place-1'"));
        $this->assertSame(0, $this->countRows('DiscoverReview', "placeId = 'place-1'"));
        $this->assertSame(0, $this->countRows('DiscoverBookmark', "placeId = 'place-1'"));
        $this->assertSame(0, $this->countRows('DiscoverGastronomy', "placeId = 'place-1'"));
        $this->assertSame(1, $this->countRows('DiscoverPlaceSubmission', "id = 'sub-1'"));
        $this->assertSame(0, $this->countRows('DiscoverPlaceSubmission', "id = 'sub-1' AND targetPlaceId IS NOT NULL"));
    }
}
