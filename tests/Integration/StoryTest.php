<?php

namespace Sinclear\Api\Tests\Integration;

use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Sinclear\Api\Controllers\StoryController;
use Sinclear\Api\Repository\DiscoverPlaceRepository;
use Sinclear\Api\Repository\FeedPostRepository;
use Sinclear\Api\Repository\ForumRepository;
use Sinclear\Api\Repository\NotificationRepository;
use Sinclear\Api\Repository\PushSubscriptionRepository;
use Sinclear\Api\Repository\RecipeRepository;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Repository\StoryOverlayRepository;
use Sinclear\Api\Repository\StoryReactionRepository;
use Sinclear\Api\Repository\TravelRelationRepository;
use Sinclear\Api\Repository\TravelTripRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\StoryPolicy;
use Sinclear\Api\Security\Policy\TravelPolicy;
use Sinclear\Api\Services\ImageService;
use Sinclear\Api\Services\MediaService;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Services\StoryOverlayService;
use Sinclear\Api\Services\StoryReactionService;
use Sinclear\Api\Services\TripMemoryService;

class StoryTest extends TestCase
{
    private const IMAGE_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    private const IMAGE_BASE64_ALT = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAYAAABytg0kAAAAFklEQVR4nGNgYGhIYWhgYEhpSElpAAAT3gOR5XXs+wAAAABJRU5ErkJggg==';

    private PDO $db;
    private StoryController $controller;
    private StoryRepository $repo;

    protected function setUp(): void
    {
        $this->db = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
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

        $this->db->exec("SET FOREIGN_KEY_CHECKS = 0");
        $this->db->exec("DROP TABLE IF EXISTS DirectMessage");
        $this->db->exec("DROP TABLE IF EXISTS StoryOverlay");
        $this->db->exec("DROP TABLE IF EXISTS StoryReaction");
        $this->db->exec("DROP TABLE IF EXISTS StoryView");
        $this->db->exec("DROP TABLE IF EXISTS Story");
        $this->db->exec("DROP TABLE IF EXISTS TravelRelation");
        $this->db->exec("DROP TABLE IF EXISTS TravelTrip");
        $this->db->exec("DROP TABLE IF EXISTS Notification");
        $this->db->exec("DROP TABLE IF EXISTS PushSubscription");
        $this->db->exec("DROP TABLE IF EXISTS NotificationPreference");
        $this->db->exec("DROP TABLE IF EXISTS UserActivity");
        $this->db->exec("DROP TABLE IF EXISTS User");
        $this->db->exec("SET FOREIGN_KEY_CHECKS = 1");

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
                description text DEFAULT NULL,
                allDay tinyint(1) NOT NULL DEFAULT 1,
                timezone varchar(64) NOT NULL DEFAULT 'Europe/Berlin',
                startDate date DEFAULT NULL,
                endDate date DEFAULT NULL,
                startAt datetime(3) DEFAULT NULL,
                endAt datetime(3) DEFAULT NULL,
                state varchar(32) NOT NULL DEFAULT 'active'
            )
        ");

        $this->db->exec("
            CREATE TABLE TravelRelation (
                ID varchar(191) NOT NULL PRIMARY KEY,
                userid varchar(191) NOT NULL,
                tripid varchar(191) NOT NULL,
                accommodation varchar(191) DEFAULT NULL,
                role enum('leader','participant') NOT NULL DEFAULT 'participant',
                UNIQUE KEY uniq_travelrelation_user_trip (userid, tripid),
                CONSTRAINT fk_travel_relation_trip FOREIGN KEY (tripid) REFERENCES TravelTrip (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE Story (
                id varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                tripId varchar(191) DEFAULT NULL,
                image longtext NOT NULL,
                caption text DEFAULT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                expiresAt datetime(3) NOT NULL,
                PRIMARY KEY (id),
                KEY idx_story_user_created (userId, createdAt),
                KEY idx_story_trip_created (tripId, createdAt),
                KEY idx_story_expires (expiresAt),
                CONSTRAINT fk_story_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE,
                CONSTRAINT fk_story_trip FOREIGN KEY (tripId) REFERENCES TravelTrip (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE StoryView (
                id varchar(191) NOT NULL,
                storyId varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                viewedAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                PRIMARY KEY (id),
                UNIQUE KEY uq_story_view_story_user (storyId, userId),
                KEY idx_story_view_user (userId),
                CONSTRAINT fk_story_view_story FOREIGN KEY (storyId) REFERENCES Story (id) ON DELETE CASCADE,
                CONSTRAINT fk_story_view_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE StoryReaction (
                id varchar(191) NOT NULL,
                storyId varchar(191) NOT NULL,
                userId varchar(191) NOT NULL,
                emoji varchar(32) NOT NULL,
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                PRIMARY KEY (id),
                UNIQUE KEY uk_story_reaction_user (storyId, userId),
                KEY idx_story_reaction_story (storyId),
                CONSTRAINT fk_story_reaction_story FOREIGN KEY (storyId) REFERENCES Story (id) ON DELETE CASCADE,
                CONSTRAINT fk_story_reaction_user FOREIGN KEY (userId) REFERENCES User (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE StoryOverlay (
                id varchar(191) NOT NULL,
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
                createdAt datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                PRIMARY KEY (id),
                KEY idx_story_overlay_story (storyId, position),
                CONSTRAINT fk_story_overlay_story FOREIGN KEY (storyId) REFERENCES Story (id) ON DELETE CASCADE
            )
        ");

        $this->db->exec("
            CREATE TABLE DirectMessage (
                id varchar(191) NOT NULL PRIMARY KEY,
                replyToStoryId varchar(191) DEFAULT NULL,
                isStoryReply tinyint(1) NOT NULL DEFAULT 0,
                KEY idx_dm_reply_to_story (replyToStoryId),
                CONSTRAINT fk_dm_reply_to_story FOREIGN KEY (replyToStoryId) REFERENCES Story (id) ON DELETE SET NULL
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

        $this->db->exec("INSERT INTO User (id, email, passwordHash, displayName, createdAt) VALUES ('user-1', 'a@test.com', 'hash', 'Alice', NOW(3))");
        $this->db->exec("INSERT INTO User (id, email, passwordHash, displayName, createdAt) VALUES ('user-2', 'b@test.com', 'hash', 'Bob', NOW(3))");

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

        $this->repo = new StoryRepository($this->db);
        $logger = new Logger('test', [new NullHandler()]);
        $prefRepo = new \Sinclear\Api\Repository\NotificationPreferenceRepository($this->db);
        $prefService = new \Sinclear\Api\Services\NotificationPreferenceService($prefRepo);
        $notificationService = new NotificationService(
            notificationRepo: new NotificationRepository($this->db),
            pushSubRepo: new PushSubscriptionRepository($this->db),
            preferenceService: $prefService,
        );
        $travelRelationRepo = new TravelRelationRepository($this->db);
        $travelTripRepo = new TravelTripRepository($this->db);
        $storyPolicy = new StoryPolicy();
        $overlayService = new StoryOverlayService(
            overlayRepo: new StoryOverlayRepository($this->db),
            userRepo: new UserRepository($this->db),
            postRepo: new FeedPostRepository($this->db),
            forumRepo: new ForumRepository($this->db),
            placeRepo: new DiscoverPlaceRepository($this->db),
            recipeRepo: new RecipeRepository($this->db),
        );
        $this->controller = new StoryController(
            storyRepo: $this->repo,
            policy: $storyPolicy,
            imageService: new ImageService($logger, new MediaService($logger)),
            userRepo: new UserRepository($this->db),
            notificationService: $notificationService,
            reactionService: new StoryReactionService(
                new StoryReactionRepository($this->db),
            ),
            travelRelationRepo: $travelRelationRepo,
            tripMemoryService: new TripMemoryService(
                tripRepo: $travelTripRepo,
                relationRepo: $travelRelationRepo,
                storyRepo: $this->repo,
                travelPolicy: new TravelPolicy(),
                storyPolicy: $storyPolicy,
                overlayService: $overlayService,
            ),
            overlayService: $overlayService,
        );
    }

    protected function tearDown(): void
    {
        $this->db->exec("SET FOREIGN_KEY_CHECKS = 0");
        $this->db->exec("DROP TABLE IF EXISTS DirectMessage");
        $this->db->exec("DROP TABLE IF EXISTS StoryOverlay");
        $this->db->exec("DROP TABLE IF EXISTS StoryReaction");
        $this->db->exec("DROP TABLE IF EXISTS StoryView");
        $this->db->exec("DROP TABLE IF EXISTS Story");
        $this->db->exec("DROP TABLE IF EXISTS TravelRelation");
        $this->db->exec("DROP TABLE IF EXISTS TravelTrip");
        $this->db->exec("DROP TABLE IF EXISTS Notification");
        $this->db->exec("DROP TABLE IF EXISTS PushSubscription");
        $this->db->exec("DROP TABLE IF EXISTS NotificationPreference");
        $this->db->exec("DROP TABLE IF EXISTS UserActivity");
        $this->db->exec("DROP TABLE IF EXISTS User");
        $this->db->exec("SET FOREIGN_KEY_CHECKS = 1");
    }

    private function requestWithUser(string $method, string $path, ?array $body = null, ?string $userId = 'user-1', bool $isAdmin = false): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        if ($userId !== null) {
            $user = new AuthenticatedUser(id: $userId, email: 'test@test.com', isAdmin: $isAdmin, jti: 'test-jti');
            $request = $request->withAttribute(AuthenticatedUser::class, $user);
        }
        return $request;
    }

    private function createStory(string $userId = 'user-1', ?string $caption = null, ?string $expiresAt = null): string
    {
        $id = $this->repo->create([
            'userId' => $userId,
            'image' => self::IMAGE_BASE64,
            'caption' => $caption,
        ]);

        if ($expiresAt !== null) {
            $stmt = $this->db->prepare('UPDATE Story SET expiresAt = ? WHERE id = ?');
            $stmt->execute([$expiresAt, $id]);
        }

        return $id;
    }

    private function setStoryCreatedAt(string $id, string $createdAt): void
    {
        $stmt = $this->db->prepare('UPDATE Story SET createdAt = ? WHERE id = ?');
        $stmt->execute([$createdAt, $id]);
    }

    // ── POST /stories ─────────────────────────────────────

    public function testCreateStoryReturns201(): void
    {
        $request = $this->requestWithUser('POST', '/stories', [
            'image' => self::IMAGE_BASE64,
            'caption' => 'Mein erster Tag',
        ]);
        $response = $this->controller->create($request, new Response());

        $this->assertSame(201, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertSame('Mein erster Tag', $data['data']['caption']);
        $this->assertFalse($data['data']['viewed']);
        $this->assertSame(0, $data['data']['viewCount']);
        $this->assertNotNull($data['data']['expiresAt']);
        $this->assertSame('user-1', $data['data']['user']['id']);
    }

    public function testCreateStoryNotifiesOtherUsers(): void
    {
        $request = $this->requestWithUser('POST', '/stories', ['image' => self::IMAGE_BASE64]);
        $response = $this->controller->create($request, new Response());
        $this->assertSame(201, $response->getStatusCode());

        $stmt = $this->db->prepare('SELECT userId, type, data FROM Notification ORDER BY userId');
        $stmt->execute();
        $notifications = $stmt->fetchAll();

        $this->assertCount(1, $notifications);
        $this->assertSame('user-2', $notifications[0]['userId']);
        $this->assertSame('story_post', $notifications[0]['type']);

        $data = json_decode($notifications[0]['data'], true);
        $relations = array_column($data, 'relation');
        $this->assertContains('story_author', $relations);
        $this->assertContains('story', $relations);
    }

    public function testCreateDuplicateImageReturnsExistingStory(): void
    {
        $first = $this->controller->create(
            $this->requestWithUser('POST', '/stories', [
                'image' => self::IMAGE_BASE64,
                'caption' => 'Erster Upload',
            ]),
            new Response(),
        );
        $this->assertSame(201, $first->getStatusCode());
        $firstId = json_decode((string) $first->getBody(), true)['data']['id'];

        $retry = $this->controller->create(
            $this->requestWithUser('POST', '/stories', [
                'image' => self::IMAGE_BASE64,
                'caption' => 'Erster Upload',
            ]),
            new Response(),
        );

        $this->assertSame(200, $retry->getStatusCode());
        $retryData = json_decode((string) $retry->getBody(), true);
        $this->assertSame($firstId, $retryData['data']['id']);
        $this->assertSame('Erster Upload', $retryData['data']['caption']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM Story')->fetchColumn());
    }

    public function testCreateDuplicateImageDoesNotNotifyAgain(): void
    {
        $body = ['image' => self::IMAGE_BASE64];

        $first = $this->controller->create($this->requestWithUser('POST', '/stories', $body), new Response());
        $this->assertSame(201, $first->getStatusCode());

        $countAfterFirst = (int) $this->db->query('SELECT COUNT(*) FROM Notification')->fetchColumn();
        $this->assertSame(1, $countAfterFirst);

        $retry = $this->controller->create($this->requestWithUser('POST', '/stories', $body), new Response());
        $this->assertSame(200, $retry->getStatusCode());

        $this->assertSame($countAfterFirst, (int) $this->db->query('SELECT COUNT(*) FROM Notification')->fetchColumn());
    }

    public function testCreateSameImageAfterDifferentStoryCreatesNewStory(): void
    {
        $this->controller->create($this->requestWithUser('POST', '/stories', ['image' => self::IMAGE_BASE64]), new Response());
        $this->controller->create($this->requestWithUser('POST', '/stories', ['image' => self::IMAGE_BASE64_ALT]), new Response());
        $third = $this->controller->create($this->requestWithUser('POST', '/stories', ['image' => self::IMAGE_BASE64]), new Response());

        $this->assertSame(201, $third->getStatusCode());
        $this->assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM Story')->fetchColumn());
    }

    public function testCreateDifferentImageCreatesNewStory(): void
    {
        $first = $this->controller->create($this->requestWithUser('POST', '/stories', ['image' => self::IMAGE_BASE64]), new Response());
        $second = $this->controller->create($this->requestWithUser('POST', '/stories', ['image' => self::IMAGE_BASE64_ALT]), new Response());

        $this->assertSame(201, $first->getStatusCode());
        $this->assertSame(201, $second->getStatusCode());

        $firstId = json_decode((string) $first->getBody(), true)['data']['id'];
        $secondId = json_decode((string) $second->getBody(), true)['data']['id'];
        $this->assertNotSame($firstId, $secondId);
    }

    public function testCreateStoryWithoutImageReturns400(): void
    {
        $request = $this->requestWithUser('POST', '/stories', ['caption' => 'ohne Bild']);
        $response = $this->controller->create($request, new Response());

        $this->assertSame(400, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertSame('invalid_image', $data['error']);
    }

    public function testCreateStoryWithInvalidImageReturns400(): void
    {
        $request = $this->requestWithUser('POST', '/stories', ['image' => 'not-base64!!']);
        $response = $this->controller->create($request, new Response());

        $this->assertSame(400, $response->getStatusCode());
    }

    public function testCreateStoryWithTooLongCaptionReturns400(): void
    {
        $request = $this->requestWithUser('POST', '/stories', [
            'image' => self::IMAGE_BASE64,
            'caption' => str_repeat('x', 1001),
        ]);
        $response = $this->controller->create($request, new Response());

        $this->assertSame(400, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertSame('invalid_caption', $data['error']);
    }

    // ── GET /stories ──────────────────────────────────────

    public function testFeedGroupsStoriesByUser(): void
    {
        $this->createStory('user-1', 'Story 1');
        $this->createStory('user-1', 'Story 2');
        $this->createStory('user-2', 'Story 3');

        $request = $this->requestWithUser('GET', '/stories');
        $response = $this->controller->feed($request, new Response());

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(2, $data['data']);

        $alice = $data['data'][0]['userId'] === 'user-1' ? $data['data'][0] : $data['data'][1];
        $this->assertSame('Alice', $alice['displayName']);
        $this->assertCount(2, $alice['stories']);
    }

    public function testFeedExcludesExpiredStories(): void
    {
        $this->createStory('user-1', 'aktiv');
        $this->createStory('user-2', 'abgelaufen', '2000-01-01 00:00:00.000');

        $request = $this->requestWithUser('GET', '/stories');
        $response = $this->controller->feed($request, new Response());

        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(1, $data['data']);
        $this->assertSame('user-1', $data['data'][0]['userId']);
    }

    public function testFeedMarksViewedStories(): void
    {
        $storyId = $this->createStory('user-1');
        $this->repo->markViewed($storyId, 'user-2');

        $request = $this->requestWithUser('GET', '/stories', userId: 'user-2');
        $response = $this->controller->feed($request, new Response());

        $data = json_decode((string) $response->getBody(), true);
        $this->assertTrue($data['data'][0]['stories'][0]['viewed']);

        $request = $this->requestWithUser('GET', '/stories', userId: 'user-1');
        $response = $this->controller->feed($request, new Response());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertFalse($data['data'][0]['stories'][0]['viewed']);
    }

    public function testFeedOrdersGroupsByMostRecentStory(): void
    {
        $aliceOld = $this->createStory('user-1', 'Alice alt');
        $this->setStoryCreatedAt($aliceOld, '2026-09-01 10:00:00.000');
        $bob = $this->createStory('user-2', 'Bob');
        $this->setStoryCreatedAt($bob, '2026-09-01 12:00:00.000');

        $request = $this->requestWithUser('GET', '/stories');
        $response = $this->controller->feed($request, new Response());
        $data = json_decode((string) $response->getBody(), true);

        $this->assertSame('user-2', $data['data'][0]['userId']);
        $this->assertSame('user-1', $data['data'][1]['userId']);

        $aliceNew = $this->createStory('user-1', 'Alice neu');
        $this->setStoryCreatedAt($aliceNew, '2026-09-01 13:00:00.000');

        $response = $this->controller->feed($request, new Response());
        $data = json_decode((string) $response->getBody(), true);

        $this->assertSame('user-1', $data['data'][0]['userId']);
        $this->assertSame('user-2', $data['data'][1]['userId']);
        $this->assertSame('Alice alt', $data['data'][0]['stories'][0]['caption']);
        $this->assertSame('Alice neu', $data['data'][0]['stories'][1]['caption']);
    }

    // ── GET /stories/{id} ─────────────────────────────────

    public function testGetStoryReturnsDetails(): void
    {
        $storyId = $this->createStory('user-1', 'Details');
        $this->repo->markViewed($storyId, 'user-2');

        $request = $this->requestWithUser('GET', '/stories/' . $storyId, userId: 'user-2');
        $response = $this->controller->get($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertTrue($data['data']['viewed']);
        $this->assertSame(1, $data['data']['viewCount']);
        $this->assertSame('Alice', $data['data']['user']['displayName']);
    }

    public function testGetUnknownStoryReturns404(): void
    {
        $request = $this->requestWithUser('GET', '/stories/unknown');
        $response = $this->controller->get($request, new Response(), ['id' => 'unknown']);

        $this->assertSame(404, $response->getStatusCode());
    }

    // ── DELETE /stories/{id} ──────────────────────────────

    public function testDeleteOwnStoryReturns204(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('DELETE', '/stories/' . $storyId);
        $response = $this->controller->delete($request, new Response(), ['id' => $storyId]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($this->repo->findById($storyId));
    }

    public function testDeleteForeignStoryReturns403(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('DELETE', '/stories/' . $storyId, userId: 'user-2');
        $response = $this->controller->delete($request, new Response(), ['id' => $storyId]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotNull($this->repo->findById($storyId));
    }

    public function testDeleteUnknownStoryReturns404(): void
    {
        $request = $this->requestWithUser('DELETE', '/stories/unknown');
        $response = $this->controller->delete($request, new Response(), ['id' => 'unknown']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDeleteStoryRemovesViews(): void
    {
        $storyId = $this->createStory('user-1');
        $this->repo->markViewed($storyId, 'user-2');

        $request = $this->requestWithUser('DELETE', '/stories/' . $storyId);
        $this->controller->delete($request, new Response(), ['id' => $storyId]);

        $stmt = $this->db->prepare('SELECT COUNT(*) FROM StoryView WHERE storyId = ?');
        $stmt->execute([$storyId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    // ── POST /stories/{id}/view ───────────────────────────

    public function testMarkViewedReturns200(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('POST', '/stories/' . $storyId . '/view', userId: 'user-2');
        $response = $this->controller->markViewed($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertTrue($data['data']['viewed']);
        $this->assertSame(['viewed'], array_keys($data['data']));
    }

    public function testMarkViewedIsIdempotent(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('POST', '/stories/' . $storyId . '/view', userId: 'user-2');
        $this->controller->markViewed($request, new Response(), ['id' => $storyId]);
        $this->controller->markViewed($request, new Response(), ['id' => $storyId]);

        $this->assertSame(1, $this->repo->countViews($storyId));
    }

    public function testMarkViewedUnknownStoryReturns404(): void
    {
        $request = $this->requestWithUser('POST', '/stories/unknown/view');
        $response = $this->controller->markViewed($request, new Response(), ['id' => 'unknown']);

        $this->assertSame(404, $response->getStatusCode());
    }

    // ── GET /stories/{id}/viewers ─────────────────────────

    public function testGetViewersReturns200(): void
    {
        $storyId = $this->createStory('user-1');
        $this->repo->markViewed($storyId, 'user-2');

        $request = $this->requestWithUser('GET', '/stories/' . $storyId . '/viewers');
        $response = $this->controller->getViewers($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(1, $data['data']);
        $this->assertSame('user-2', $data['data'][0]['userId']);
        $this->assertSame('Bob', $data['data'][0]['displayName']);
        $this->assertNotNull($data['data'][0]['viewedAt']);
    }

    public function testGetViewersExcludesAuthor(): void
    {
        $storyId = $this->createStory('user-1');
        $this->repo->markViewed($storyId, 'user-2');

        $request = $this->requestWithUser('GET', '/stories/' . $storyId . '/viewers');
        $response = $this->controller->getViewers($request, new Response(), ['id' => $storyId]);

        $data = json_decode((string) $response->getBody(), true);
        $userIds = array_column($data['data'], 'userId');
        $this->assertNotContains('user-1', $userIds);
    }

    public function testGetViewersEmptyReturnsEmptyArray(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('GET', '/stories/' . $storyId . '/viewers');
        $response = $this->controller->getViewers($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(0, $data['data']);
    }

    public function testGetViewersForeignStoryReturns403(): void
    {
        $storyId = $this->createStory('user-1');
        $this->repo->markViewed($storyId, 'user-2');

        $request = $this->requestWithUser('GET', '/stories/' . $storyId . '/viewers', userId: 'user-2');
        $response = $this->controller->getViewers($request, new Response(), ['id' => $storyId]);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testGetViewersUnknownStoryReturns404(): void
    {
        $request = $this->requestWithUser('GET', '/stories/unknown/viewers');
        $response = $this->controller->getViewers($request, new Response(), ['id' => 'unknown']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testGetViewersSortedByViewedAtDesc(): void
    {
        $storyId = $this->createStory('user-1');

        $this->db->exec("INSERT INTO User (id, email, passwordHash, displayName, createdAt) VALUES ('user-3', 'c@test.com', 'hash', 'Charlie', NOW(3))");
        $this->db->exec("INSERT INTO User (id, email, passwordHash, displayName, createdAt) VALUES ('user-4', 'd@test.com', 'hash', 'Diana', NOW(3))");

        $this->repo->markViewed($storyId, 'user-2');
        $this->db->prepare('UPDATE StoryView SET viewedAt = ? WHERE storyId = ? AND userId = ?')
            ->execute(['2026-09-01 10:00:00.000', $storyId, 'user-2']);

        $this->repo->markViewed($storyId, 'user-3');
        $this->db->prepare('UPDATE StoryView SET viewedAt = ? WHERE storyId = ? AND userId = ?')
            ->execute(['2026-09-01 12:00:00.000', $storyId, 'user-3']);

        $this->repo->markViewed($storyId, 'user-4');
        $this->db->prepare('UPDATE StoryView SET viewedAt = ? WHERE storyId = ? AND userId = ?')
            ->execute(['2026-09-01 11:00:00.000', $storyId, 'user-4']);

        $request = $this->requestWithUser('GET', '/stories/' . $storyId . '/viewers');
        $response = $this->controller->getViewers($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(3, $data['data']);
        $this->assertSame('user-3', $data['data'][0]['userId']);
        $this->assertSame('user-4', $data['data'][1]['userId']);
        $this->assertSame('user-2', $data['data'][2]['userId']);
    }

    public function testGetViewersAdminCanView(): void
    {
        $this->db->exec("INSERT INTO User (id, email, passwordHash, displayName, createdAt, isAdmin) VALUES ('admin-1', 'admin@test.com', 'hash', 'Admin', NOW(3), 1)");

        $storyId = $this->createStory('user-1');
        $this->repo->markViewed($storyId, 'user-2');

        $request = $this->requestWithUser('GET', '/stories/' . $storyId . '/viewers', userId: 'admin-1', isAdmin: true);
        $response = $this->controller->getViewers($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(1, $data['data']);
    }

    // ── PUT /stories/{id}/reaction ────────────────────────

    public function testReactSetsReaction(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('PUT', '/stories/' . $storyId . '/reaction', ['emoji' => '🔥'], userId: 'user-2');
        $response = $this->controller->react($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(1, $data['data']);
        $this->assertSame('user-2', $data['data'][0]['userId']);
        $this->assertSame('Bob', $data['data'][0]['displayName']);
        $this->assertSame('🔥', $data['data'][0]['emoji']);
        $this->assertNotNull($data['data'][0]['createdAt']);
    }

    public function testReactReplacesPreviousEmoji(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('PUT', '/stories/' . $storyId . '/reaction', ['emoji' => '🔥'], userId: 'user-2');
        $this->controller->react($request, new Response(), ['id' => $storyId]);

        $request = $this->requestWithUser('PUT', '/stories/' . $storyId . '/reaction', ['emoji' => '❤'], userId: 'user-2');
        $response = $this->controller->react($request, new Response(), ['id' => $storyId]);

        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(1, $data['data']);
        $this->assertSame('❤', $data['data'][0]['emoji']);
    }

    public function testAuthorCannotReactToOwnStory(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('PUT', '/stories/' . $storyId . '/reaction', ['emoji' => '🔥'], userId: 'user-1');
        $response = $this->controller->react($request, new Response(), ['id' => $storyId]);

        $this->assertSame(403, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertSame('forbidden', $data['error']);
    }

    public function testReactWithInvalidEmojiReturns400(): void
    {
        $storyId = $this->createStory('user-1');

        $request = $this->requestWithUser('PUT', '/stories/' . $storyId . '/reaction', ['emoji' => '🦄'], userId: 'user-2');
        $response = $this->controller->react($request, new Response(), ['id' => $storyId]);

        $this->assertSame(400, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertSame('invalid_emoji', $data['error']);
    }

    public function testReactUnknownStoryReturns404(): void
    {
        $request = $this->requestWithUser('PUT', '/stories/unknown/reaction', ['emoji' => '🔥'], userId: 'user-2');
        $response = $this->controller->react($request, new Response(), ['id' => 'unknown']);

        $this->assertSame(404, $response->getStatusCode());
    }

    // ── DELETE /stories/{id}/reaction ─────────────────────

    public function testUnreactRemovesReaction(): void
    {
        $storyId = $this->createStory('user-1');
        $this->db->prepare('INSERT INTO StoryReaction (id, storyId, userId, emoji) VALUES (?, ?, ?, ?)')
            ->execute(['r1', $storyId, 'user-2', '🔥']);

        $request = $this->requestWithUser('DELETE', '/stories/' . $storyId . '/reaction', userId: 'user-2');
        $response = $this->controller->unreact($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(0, $data['data']);
    }

    // ── GET /stories/{id}/reactions ───────────────────────

    public function testGetReactionsReturnsNewestFirst(): void
    {
        $this->db->exec("INSERT INTO User (id, email, passwordHash, displayName, createdAt) VALUES ('user-3', 'c@test.com', 'hash', 'Charlie', NOW(3))");
        $storyId = $this->createStory('user-1');

        $this->db->prepare('INSERT INTO StoryReaction (id, storyId, userId, emoji, createdAt) VALUES (?, ?, ?, ?, ?)')
            ->execute(['r1', $storyId, 'user-2', '🔥', '2026-09-01 10:00:00.000']);
        $this->db->prepare('INSERT INTO StoryReaction (id, storyId, userId, emoji, createdAt) VALUES (?, ?, ?, ?, ?)')
            ->execute(['r2', $storyId, 'user-3', '❤', '2026-09-01 12:00:00.000']);

        $request = $this->requestWithUser('GET', '/stories/' . $storyId . '/reactions');
        $response = $this->controller->getReactions($request, new Response(), ['id' => $storyId]);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode((string) $response->getBody(), true);
        $this->assertCount(2, $data['data']);
        $this->assertSame('user-3', $data['data'][0]['userId']);
        $this->assertSame('user-2', $data['data'][1]['userId']);
    }

    public function testGetReactionsUnknownStoryReturns404(): void
    {
        $request = $this->requestWithUser('GET', '/stories/unknown/reactions');
        $response = $this->controller->getReactions($request, new Response(), ['id' => 'unknown']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testDeleteStoryRemovesReactions(): void
    {
        $storyId = $this->createStory('user-1');
        $this->db->prepare('INSERT INTO StoryReaction (id, storyId, userId, emoji) VALUES (?, ?, ?, ?)')
            ->execute(['r1', $storyId, 'user-2', '🔥']);

        $request = $this->requestWithUser('DELETE', '/stories/' . $storyId);
        $this->controller->delete($request, new Response(), ['id' => $storyId]);

        $stmt = $this->db->prepare('SELECT COUNT(*) FROM StoryReaction WHERE storyId = ?');
        $stmt->execute([$storyId]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testCreateStoryWithMentionOverlaySendsStoryMentionInsteadOfStoryPost(): void
    {
        $this->db->exec("INSERT INTO User (id, email, passwordHash, displayName, createdAt) VALUES ('user-3', 'c@test.com', 'hash', 'Charlie', NOW(3))");

        $request = $this->requestWithUser('POST', '/stories', [
            'image' => self::IMAGE_BASE64,
            'overlays' => [
                [
                    'type' => 'mention',
                    'targetId' => 'user-2',
                    'x' => 0.5,
                    'y' => 0.4,
                    'width' => 0.28,
                    'height' => 0.08,
                    'rotation' => 0.0,
                ],
            ],
        ]);
        $response = $this->controller->create($request, new Response());

        $this->assertSame(201, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertCount(1, $payload['data']['overlays']);
        $this->assertSame('mention', $payload['data']['overlays'][0]['type']);
        $this->assertSame('Bob', $payload['data']['overlays'][0]['label']);
        $this->assertTrue($payload['data']['overlays'][0]['available']);

        $stmt = $this->db->query('SELECT userId, type FROM Notification ORDER BY userId ASC');
        $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([
            ['userId' => 'user-2', 'type' => 'story_mention'],
            ['userId' => 'user-3', 'type' => 'story_post'],
        ], $notifications);
    }
}
