<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Repository\UserRepository;

/**
 * Paginierung/Suche/Rollenfilter der Admin-Nutzerliste.
 *
 * Benoetigt eine MySQL-Testdatenbank und laeuft daher nur auf dem Server.
 */
final class AdminUserRepositoryTest extends TestCase
{
    private PDO $db;
    private UserRepository $repo;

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
        $this->db->exec('DROP TABLE IF EXISTS `User`');
        $this->db->exec(
            'CREATE TABLE `User` (
                id varchar(191) NOT NULL PRIMARY KEY,
                email varchar(191) NOT NULL,
                passwordHash varchar(191) NOT NULL DEFAULT \'\',
                displayName varchar(191) NOT NULL,
                discordId varchar(191) DEFAULT NULL,
                isAdmin tinyint NOT NULL DEFAULT 0,
                image text DEFAULT NULL,
                discordAvatarHash varchar(255) DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                birthday datetime(3) DEFAULT NULL
            )'
        );

        $this->db->exec(
            "INSERT INTO `User` (id, email, displayName, isAdmin, createdAt) VALUES
             ('u1', 'alice@example.com', 'Alice', 0, '2026-01-01 10:00:00'),
             ('u2', 'bob@example.com', 'Bob', 1, '2026-01-02 10:00:00'),
             ('u3', 'carol@example.com', 'Carol', 0, '2026-01-03 10:00:00')"
        );

        $this->repo = new UserRepository($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->exec('DROP TABLE IF EXISTS `User`');
    }

    public function testPaginationOrdersByCreatedAtDescending(): void
    {
        $result = $this->repo->listPaginated(1, 2);

        self::assertSame(3, $result['meta']['total']);
        self::assertSame(2, $result['meta']['totalPages']);
        self::assertSame(['u3', 'u2'], array_column($result['data'], 'id'));
    }

    public function testSearchMatchesDisplayNameAndEmail(): void
    {
        $byName = $this->repo->listPaginated(1, 20, 'bob');
        self::assertSame(['u2'], array_column($byName['data'], 'id'));

        $byEmail = $this->repo->listPaginated(1, 20, 'carol@example.com');
        self::assertSame(['u3'], array_column($byEmail['data'], 'id'));
    }

    public function testAdminFilter(): void
    {
        $admins = $this->repo->listPaginated(1, 20, null, true);
        self::assertSame(['u2'], array_column($admins['data'], 'id'));

        $nonAdmins = $this->repo->listPaginated(1, 20, null, false);
        self::assertSame(['u3', 'u1'], array_column($nonAdmins['data'], 'id'));
    }
}
