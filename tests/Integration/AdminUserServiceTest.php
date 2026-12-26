<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Repository\ContactInfoRepository;
use Sinclear\Api\Repository\DavTokenRepository;
use Sinclear\Api\Repository\GameAccountRepository;
use Sinclear\Api\Repository\LaMetricTokenRepository;
use Sinclear\Api\Repository\McpApiKeyRepository;
use Sinclear\Api\Repository\PushSubscriptionRepository;
use Sinclear\Api\Repository\RefreshTokenRepository;
use Sinclear\Api\Repository\SocialInfoRepository;
use Sinclear\Api\Repository\UserActivityRepository;
use Sinclear\Api\Repository\UserPreferenceRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Services\AdminUserService;
use Sinclear\Api\Services\UserPreferenceService;

/**
 * Vollstaendige, ungefilterte Admin-Nutzerdetails inkl. Secret-Ausschluss.
 *
 * Benoetigt eine MySQL-Testdatenbank und laeuft daher nur auf dem Server.
 */
final class AdminUserServiceTest extends TestCase
{
    private PDO $db;
    private AdminUserService $service;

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

        $tables = [
            'PushSubscription', 'McpApiKey', 'LaMetricToken', 'DavToken',
            'RefreshToken', 'GameAccount', 'UserActivity', 'ContactInfo',
            'SocialInfo', 'UserPreferences', 'User',
        ];
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->createSchema();
        $this->insertFixtures();

        $this->service = new AdminUserService(
            new UserRepository($this->db),
            new UserPreferenceService(new UserPreferenceRepository($this->db)),
            new SocialInfoRepository($this->db),
            new ContactInfoRepository($this->db),
            new UserActivityRepository($this->db),
            new GameAccountRepository($this->db),
            new RefreshTokenRepository($this->db),
            new DavTokenRepository($this->db),
            new LaMetricTokenRepository($this->db),
            new McpApiKeyRepository($this->db),
            new PushSubscriptionRepository($this->db),
        );
    }

    protected function tearDown(): void
    {
        $tables = [
            'PushSubscription', 'McpApiKey', 'LaMetricToken', 'DavToken',
            'RefreshToken', 'GameAccount', 'UserActivity', 'ContactInfo',
            'SocialInfo', 'UserPreferences', 'User',
        ];
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $this->db->exec("DROP TABLE IF EXISTS `$table`");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function testDetailContainsAllStoredDataWithoutSecrets(): void
    {
        $detail = $this->service->getDetail('u1');

        self::assertNotNull($detail);
        self::assertSame('alice@example.com', $detail['email']);
        self::assertSame('1990-05-01', $detail['birthday']);

        self::assertSame(2, $detail['preferences']['emailVisibility']);
        self::assertSame('Europe/Berlin', $detail['preferences']['timezone']);

        self::assertSame('alice#1234', $detail['social']['mastodonHandle']);
        self::assertSame('+49123456', $detail['contact']['whatsappNumber']);

        self::assertSame('2026-02-01T10:00:00Z', $detail['activity']['lastActiveAt']);
        self::assertSame('/api/v2/notifications', $detail['activity']['lastActiveEndpoint']);

        self::assertCount(1, $detail['gameAccounts']);
        self::assertSame('minecraft', $detail['gameAccounts'][0]['game']);
        self::assertSame(['rank' => 'admin'], $detail['gameAccounts'][0]['profile']);

        self::assertSame(1, $detail['tokens']['refresh']['count']);
        self::assertSame(1, $detail['tokens']['dav']['count']);
        self::assertSame(1, $detail['tokens']['laMetric']['count']);
        self::assertSame(1, $detail['tokens']['mcp']['count']);
        self::assertSame(1, $detail['tokens']['pushSubscriptions']['count']);

        self::assertArrayNotHasKey('passwordHash', $detail);
        self::assertArrayNotHasKey('token', $detail['tokens']['laMetric']['items'][0]);
        self::assertArrayNotHasKey('keyHash', $detail['tokens']['dav']['items'][0]);
        self::assertArrayNotHasKey('endpoint', $detail['tokens']['pushSubscriptions']['items'][0]);
        self::assertArrayNotHasKey('auth', $detail['tokens']['pushSubscriptions']['items'][0]);
    }

    public function testCreateUserStoresEmailAndOptionalDiscordId(): void
    {
        $withoutDiscord = $this->service->createUser('  Bob.Tester@Example.COM ');
        self::assertSame('bob.tester@example.com', $withoutDiscord['email']);
        self::assertSame('bob.tester', $withoutDiscord['displayName']);
        self::assertNull($withoutDiscord['discordId']);
        self::assertFalse($withoutDiscord['isAdmin']);

        $withDiscord = $this->service->createUser('carol@example.com', '123456789012345678');
        self::assertSame('carol@example.com', $withDiscord['email']);
        self::assertSame('carol', $withDiscord['displayName']);
        self::assertSame('123456789012345678', $withDiscord['discordId']);

        $detail = $this->service->getDetail((string) $withDiscord['id']);
        self::assertNotNull($detail);
        self::assertSame('123456789012345678', $detail['discordId']);
        self::assertFalse($detail['preferences']['onboardingCompleted']);
    }

    public function testCreateUserRejectsDuplicateEmailAndDiscordId(): void
    {
        $this->service->createUser('dup@example.com', '223456789012345678');

        try {
            $this->service->createUser('DUP@example.com');
            self::fail('Expected duplicate email exception');
        } catch (\RuntimeException $e) {
            self::assertSame('email_already_exists', $e->getMessage());
        }

        try {
            $this->service->createUser('other@example.com', '223456789012345678');
            self::fail('Expected duplicate discordId exception');
        } catch (\RuntimeException $e) {
            self::assertSame('discord_id_already_exists', $e->getMessage());
        }
    }

    private function createSchema(): void
    {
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
                birthday date DEFAULT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE `UserPreferences` (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                language varchar(16) NOT NULL DEFAULT \'de\',
                theme varchar(16) NOT NULL DEFAULT \'light\',
                primaryColor varchar(16) NOT NULL DEFAULT \'#6366f1\',
                timezone varchar(64) DEFAULT NULL,
                emailVisibility tinyint NOT NULL DEFAULT 1,
                birthdayVisibility tinyint NOT NULL DEFAULT 1,
                syncAvatarFromDiscord tinyint NOT NULL DEFAULT 1,
                onboardingCompleted tinyint NOT NULL DEFAULT 0,
                discordVisibility tinyint NOT NULL DEFAULT 1,
                fluxerVisibility tinyint NOT NULL DEFAULT 1,
                matrixVisibility tinyint NOT NULL DEFAULT 1,
                signalVisibility tinyint NOT NULL DEFAULT 1,
                whatsappVisibility tinyint NOT NULL DEFAULT 1,
                unsplashVisibility tinyint NOT NULL DEFAULT 1,
                instagramVisibility tinyint NOT NULL DEFAULT 1,
                mastodonVisibility tinyint NOT NULL DEFAULT 1,
                pixelfedVisibility tinyint NOT NULL DEFAULT 1,
                blueskyVisibility tinyint NOT NULL DEFAULT 1,
                youtubeVisibility tinyint NOT NULL DEFAULT 1,
                twitchVisibility tinyint NOT NULL DEFAULT 1,
                minecraftChatEnabled tinyint NOT NULL DEFAULT 1,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                updatedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
            )'
        );
        $this->db->exec(
            'CREATE TABLE `SocialInfo` (
                userId varchar(191) NOT NULL PRIMARY KEY,
                unsplashHandle varchar(191) DEFAULT NULL,
                instagramHandle varchar(191) DEFAULT NULL,
                blueskyHandle varchar(191) DEFAULT NULL,
                youtubeHandle varchar(191) DEFAULT NULL,
                twitchHandle varchar(191) DEFAULT NULL,
                mastodonHandle varchar(191) DEFAULT NULL,
                pixelfedHandle varchar(191) DEFAULT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE `ContactInfo` (
                userId varchar(191) NOT NULL PRIMARY KEY,
                discordHandle varchar(191) DEFAULT NULL,
                fluxerHandle varchar(191) DEFAULT NULL,
                signalNumber varchar(191) DEFAULT NULL,
                whatsappNumber varchar(191) DEFAULT NULL,
                matrixUser varchar(191) DEFAULT NULL,
                matrixHomeserver varchar(191) DEFAULT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE `UserActivity` (
                userId varchar(191) NOT NULL PRIMARY KEY,
                lastActiveAt datetime(3) NOT NULL,
                lastActiveEndpoint varchar(255) DEFAULT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE `GameAccount` (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                game varchar(64) NOT NULL,
                accountId varchar(191) NOT NULL,
                displayName varchar(191) DEFAULT NULL,
                avatarUrl text DEFAULT NULL,
                profile json DEFAULT NULL,
                lastSyncedAt datetime(3) DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                updatedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
            )'
        );
        $this->db->exec(
            'CREATE TABLE `RefreshToken` (
                id varchar(191) NOT NULL PRIMARY KEY,
                familyId varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                tokenHash varchar(64) NOT NULL,
                previousTokenHash varchar(64) DEFAULT NULL,
                expiresAt datetime NOT NULL,
                graceUntil datetime DEFAULT NULL,
                revokedAt datetime DEFAULT NULL,
                createdAt datetime NOT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE `DavToken` (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                label varchar(100) NOT NULL,
                keyHash varchar(64) NOT NULL,
                expiresAt datetime NOT NULL,
                lastUsedAt datetime(3) DEFAULT NULL,
                createdAt datetime(3) NOT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE `LaMetricToken` (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                label varchar(100) NOT NULL,
                token varchar(191) NOT NULL,
                expiresAt datetime NOT NULL,
                lastUsedAt datetime(3) DEFAULT NULL,
                createdAt datetime(3) NOT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE `McpApiKey` (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                label varchar(100) NOT NULL,
                keyHash varchar(64) NOT NULL,
                expiresAt datetime NOT NULL,
                createdAt datetime(3) NOT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE `PushSubscription` (
                id varchar(191) NOT NULL PRIMARY KEY,
                userId varchar(191) NOT NULL,
                `type` varchar(32) NOT NULL,
                endpoint text NOT NULL,
                p256dh text DEFAULT NULL,
                auth text DEFAULT NULL,
                userAgent text DEFAULT NULL,
                createdAt datetime(3) NOT NULL,
                lastSeenAt datetime(3) DEFAULT NULL,
                lastSuccessAt datetime(3) DEFAULT NULL,
                consecutiveFailures int NOT NULL DEFAULT 0
            )'
        );
    }

    private function insertFixtures(): void
    {
        $this->db->exec(
            "INSERT INTO `User` (id, email, displayName, isAdmin, createdAt, birthday)
             VALUES ('u1', 'alice@example.com', 'Alice', 0, '2026-01-01 10:00:00', '1990-05-01')"
        );
        $this->db->exec(
            "INSERT INTO `UserPreferences` (id, userId, timezone, emailVisibility)
             VALUES ('p1', 'u1', 'Europe/Berlin', 2)"
        );
        $this->db->exec(
            "INSERT INTO `SocialInfo` (userId, mastodonHandle) VALUES ('u1', 'alice#1234')"
        );
        $this->db->exec(
            "INSERT INTO `ContactInfo` (userId, whatsappNumber) VALUES ('u1', '+49123456')"
        );
        $this->db->exec(
            "INSERT INTO `UserActivity` (userId, lastActiveAt, lastActiveEndpoint)
             VALUES ('u1', '2026-02-01 10:00:00', '/api/v2/notifications')"
        );
        $this->db->exec(
            "INSERT INTO `GameAccount` (id, userId, game, accountId, displayName, profile, lastSyncedAt, createdAt, updatedAt)
             VALUES ('g1', 'u1', 'minecraft', 'acc-1', 'Alice', '{\"rank\":\"admin\"}', '2026-02-01 10:00:00', '2026-01-01 10:00:00', '2026-02-01 10:00:00')"
        );
        $this->db->exec(
            "INSERT INTO `RefreshToken` (id, familyId, userId, tokenHash, expiresAt, createdAt)
             VALUES ('rt1', 'fam1', 'u1', 'secret-hash', '2026-12-31 10:00:00', '2026-01-01 10:00:00')"
        );
        $this->db->exec(
            "INSERT INTO `DavToken` (id, userId, label, keyHash, expiresAt, createdAt)
             VALUES ('d1', 'u1', 'Thunderbird', 'secret-hash', '2026-12-31 10:00:00', '2026-01-01 10:00:00')"
        );
        $this->db->exec(
            "INSERT INTO `LaMetricToken` (id, userId, label, token, expiresAt, createdAt)
             VALUES ('l1', 'u1', 'LaMetric', 'secret-token', '2026-12-31 10:00:00', '2026-01-01 10:00:00')"
        );
        $this->db->exec(
            "INSERT INTO `McpApiKey` (id, userId, label, keyHash, expiresAt, createdAt)
             VALUES ('m1', 'u1', 'MCP', 'secret-hash', '2026-12-31 10:00:00', '2026-01-01 10:00:00')"
        );
        $this->db->exec(
            "INSERT INTO `PushSubscription` (id, userId, `type`, endpoint, p256dh, auth, userAgent, createdAt, lastSeenAt, lastSuccessAt)
             VALUES ('s1', 'u1', 'webpush', 'https://push.example/secret', 'p256dh-secret', 'auth-secret', 'TestAgent', '2026-01-01 10:00:00', '2026-02-01 10:00:00', '2026-02-01 10:00:00')"
        );
    }
}
