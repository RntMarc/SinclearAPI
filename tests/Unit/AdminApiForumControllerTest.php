<?php

namespace Sinclear\Api\Tests\Unit;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Controllers\AdminApi\AdminApiForumController;
use Sinclear\Api\Repository\AdminAuditLogRepository;
use Sinclear\Api\Repository\FeedPostCommentRepository;
use Sinclear\Api\Repository\FeedPostRepository;
use Sinclear\Api\Repository\FeedPostVoteRepository;
use Sinclear\Api\Repository\ForumMemberRepository;
use Sinclear\Api\Repository\ForumRepository;
use Sinclear\Api\Repository\NotificationPreferenceRepository;
use Sinclear\Api\Repository\NotificationRepository;
use Sinclear\Api\Repository\PushSubscriptionRepository;
use Sinclear\Api\Repository\TravelRelationRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\ForumService;
use Sinclear\Api\Services\ImageService;
use Sinclear\Api\Services\MediaService;
use Sinclear\Api\Services\NotificationPreferenceService;
use Sinclear\Api\Services\NotificationService;
use Slim\Psr7\Response;

final class AdminApiForumControllerTest extends TestCase
{
    private PDO $pdo;
    private LoggerInterface $logger;

    protected function setUp(): void
    {
        if (!class_exists(PDO::class)) {
            $this->markTestSkipped('ext-pdo ist in dieser Umgebung nicht verfuegbar');
        }

        $this->pdo = $this->createStub(PDO::class);
        $this->logger = $this->createStub(LoggerInterface::class);
    }

    public function testDetailReturnsForumWithMembersAndLinkedTrip(): void
    {
        $forumRow = [
            'id' => 'forum-1',
            'name' => 'Sommerurlaub',
            'description' => 'Planung',
            'image' => null,
            'createdAt' => '2026-06-01 10:00:00',
            'updatedAt' => '2026-06-02 12:00:00',
        ];
        $members = [
            [
                'id' => 'fm-1',
                'forumId' => 'forum-1',
                'userId' => 'user-1',
                'displayName' => 'Ada',
                'email' => 'ada@example.org',
                'image' => null,
                'createdAt' => '2026-06-01 10:05:00',
            ],
        ];
        $tripRow = ['id' => 'trip-1', 'name' => 'Italien 2026'];

        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql) use ($forumRow, $members, $tripRow): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                $stmt->method('execute')->willReturn(true);
                if (str_contains($sql, 'FROM Forum WHERE id = ?')) {
                    $stmt->method('fetch')->willReturn($forumRow);
                } elseif (str_contains($sql, 'FROM ForumMember fm')) {
                    $stmt->method('fetchAll')->willReturn($members);
                } elseif (str_contains($sql, 'FROM TravelTrip WHERE forumId = ?')) {
                    $stmt->method('fetch')->willReturn($tripRow);
                }
                return $stmt;
            }
        );

        $res = $this->createController()->detail(
            $this->createRequest(),
            new Response(),
            ['id' => 'forum-1'],
        );

        $this->assertSame(200, $res->getStatusCode());
        $payload = json_decode((string) $res->getBody(), true)['data'];
        $this->assertSame('forum-1', $payload['id']);
        $this->assertTrue($payload['isTripLinked']);
        $this->assertSame(['id' => 'trip-1', 'name' => 'Italien 2026'], $payload['linkedTrip']);
        $this->assertSame(1, $payload['memberCount']);
        $this->assertSame('ada@example.org', $payload['members'][0]['email']);
    }

    public function testDetailReturns404WhenForumMissing(): void
    {
        $stmt = $this->createStub(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);
        $this->pdo->method('prepare')->willReturn($stmt);

        $res = $this->createController()->detail(
            $this->createRequest(),
            new Response(),
            ['id' => 'missing'],
        );

        $this->assertSame(404, $res->getStatusCode());
        $this->assertSame('forum_not_found', json_decode((string) $res->getBody(), true)['error']);
    }

    public function testAddMemberRequiresUserId(): void
    {
        $res = $this->createController()->addMember(
            $this->createRequest([]),
            new Response(),
            ['id' => 'forum-1'],
        );

        $this->assertSame(400, $res->getStatusCode());
        $this->assertSame('userId_required', json_decode((string) $res->getBody(), true)['error']);
    }

    public function testAddMemberReturns409WhenAlreadyMember(): void
    {
        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                $stmt->method('execute')->willReturn(true);
                if (str_contains($sql, 'FROM Forum WHERE id = ?')) {
                    $stmt->method('fetch')->willReturn(['id' => 'forum-1', 'name' => 'Test']);
                } elseif (str_contains($sql, 'FROM User WHERE id = ?')) {
                    $stmt->method('fetch')->willReturn([
                        'id' => 'user-1',
                        'displayName' => 'Ada',
                        'email' => 'ada@example.org',
                        'image' => null,
                    ]);
                } elseif (str_contains($sql, 'FROM ForumMember WHERE forumId = ? AND userId = ?')) {
                    $stmt->method('fetch')->willReturn(['id' => 'fm-1', 'forumId' => 'forum-1', 'userId' => 'user-1']);
                }
                return $stmt;
            }
        );

        $res = $this->createController()->addMember(
            $this->createRequest(['userId' => 'user-1']),
            new Response(),
            ['id' => 'forum-1'],
        );

        $this->assertSame(409, $res->getStatusCode());
        $this->assertSame('already_member', json_decode((string) $res->getBody(), true)['error']);
    }

    public function testAddMemberReturns201WithCreatedMember(): void
    {
        $memberChecks = 0;
        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql) use (&$memberChecks): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                $stmt->method('execute')->willReturn(true);
                if (str_contains($sql, 'FROM Forum WHERE id = ?')) {
                    $stmt->method('fetch')->willReturn(['id' => 'forum-1', 'name' => 'Test']);
                } elseif (str_contains($sql, 'FROM User WHERE id = ?')) {
                    $stmt->method('fetch')->willReturn([
                        'id' => 'user-2',
                        'displayName' => 'Grace',
                        'email' => 'grace@example.org',
                        'image' => null,
                    ]);
                } elseif (str_contains($sql, 'FROM ForumMember WHERE forumId = ? AND userId = ?')) {
                    $memberChecks++;
                    $stmt->method('fetch')->willReturn(
                        $memberChecks === 1
                            ? false
                            : ['id' => 'fm-2', 'forumId' => 'forum-1', 'userId' => 'user-2', 'createdAt' => '2026-06-05 12:00:00']
                    );
                }
                return $stmt;
            }
        );

        $res = $this->createController()->addMember(
            $this->createRequest(['userId' => 'user-2']),
            new Response(),
            ['id' => 'forum-1'],
        );

        $this->assertSame(201, $res->getStatusCode());
        $data = json_decode((string) $res->getBody(), true)['data'];
        $this->assertSame('user-2', $data['userId']);
        $this->assertSame('Grace', $data['displayName']);
        $this->assertSame('grace@example.org', $data['email']);
    }

    public function testRemoveMemberReturns204EvenForTripLinkedForum(): void
    {
        $deletedParams = null;
        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql) use (&$deletedParams): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                if (str_contains($sql, 'DELETE FROM ForumMember')) {
                    $stmt->method('execute')->willReturnCallback(function (array $params) use (&$deletedParams): bool {
                        $deletedParams = $params;
                        return true;
                    });
                } else {
                    $stmt->method('execute')->willReturn(true);
                }
                if (str_contains($sql, 'FROM Forum WHERE id = ?')) {
                    $stmt->method('fetch')->willReturn(['id' => 'forum-1', 'name' => 'Reise']);
                } elseif (str_contains($sql, 'FROM ForumMember WHERE forumId = ? AND userId = ?')) {
                    $stmt->method('fetch')->willReturn(['id' => 'fm-1', 'forumId' => 'forum-1', 'userId' => 'user-1']);
                }
                return $stmt;
            }
        );

        $res = $this->createController()->removeMember(
            $this->createRequest(),
            new Response(),
            ['id' => 'forum-1', 'userId' => 'user-1'],
        );

        $this->assertSame(204, $res->getStatusCode());
        $this->assertSame(['forum-1', 'user-1'], $deletedParams);
    }

    public function testRemoveMemberReturns404WhenNotMember(): void
    {
        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                $stmt->method('execute')->willReturn(true);
                if (str_contains($sql, 'FROM Forum WHERE id = ?')) {
                    $stmt->method('fetch')->willReturn(['id' => 'forum-1', 'name' => 'Test']);
                } elseif (str_contains($sql, 'FROM ForumMember WHERE forumId = ? AND userId = ?')) {
                    $stmt->method('fetch')->willReturn(false);
                }
                return $stmt;
            }
        );

        $res = $this->createController()->removeMember(
            $this->createRequest(),
            new Response(),
            ['id' => 'forum-1', 'userId' => 'user-99'],
        );

        $this->assertSame(404, $res->getStatusCode());
        $this->assertSame('not_member', json_decode((string) $res->getBody(), true)['error']);
    }

    public function testUpdateAllowsClearingDescriptionWithNull(): void
    {
        $updatedSql = null;
        $updatedParams = null;
        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql) use (&$updatedSql, &$updatedParams): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                if (str_starts_with($sql, 'UPDATE Forum SET')) {
                    $updatedSql = $sql;
                    $stmt->method('execute')->willReturnCallback(function (array $params) use (&$updatedParams): bool {
                        $updatedParams = $params;
                        return true;
                    });
                } else {
                    $stmt->method('execute')->willReturn(true);
                }
                if (str_contains($sql, 'FROM Forum WHERE id = ?')) {
                    $stmt->method('fetch')->willReturn([
                        'id' => 'forum-1',
                        'name' => 'Neu',
                        'description' => null,
                        'image' => null,
                        'createdAt' => '2026-06-01 10:00:00',
                        'updatedAt' => '2026-06-02 10:00:00',
                    ]);
                }
                return $stmt;
            }
        );

        $res = $this->createController()->update(
            $this->createRequest(['name' => 'Neu', 'description' => null]),
            new Response(),
            ['id' => 'forum-1'],
        );

        $this->assertSame(200, $res->getStatusCode());
        $this->assertNotNull($updatedSql);
        $this->assertStringContainsString('description = ?', $updatedSql);
        $this->assertSame(['Neu', null, 'forum-1'], $updatedParams);
    }

    public function testUpdatePostRetentionRequiresBooleanFlag(): void
    {
        $res = $this->createController()->updatePostRetention(
            $this->createRequest(['keepForever' => 'yes']),
            new Response(),
            ['forumId' => 'forum-1', 'postId' => 'post-1'],
        );

        $this->assertSame(400, $res->getStatusCode());
        $this->assertSame('keepForever_required', json_decode((string) $res->getBody(), true)['error']);
    }

    public function testUpdatePostRetentionReturns404WhenPostBelongsToOtherForum(): void
    {
        $stmt = $this->createStub(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn([
            'id' => 'post-1',
            'forumId' => 'other-forum',
            'userId' => 'user-1',
            'type' => 'text',
            'content' => '{"text":"Hi"}',
            'isDraft' => 0,
            'keepForever' => 0,
            'createdAt' => '2026-01-01 10:00:00',
            'updatedAt' => '2026-01-01 10:00:00',
        ]);
        $this->pdo->method('prepare')->willReturn($stmt);

        $res = $this->createController()->updatePostRetention(
            $this->createRequest(['keepForever' => true]),
            new Response(),
            ['forumId' => 'forum-1', 'postId' => 'post-1'],
        );

        $this->assertSame(404, $res->getStatusCode());
        $this->assertSame('post_not_found', json_decode((string) $res->getBody(), true)['error']);
    }

    public function testUpdatePostRetentionUpdatesFlagAndReturnsPost(): void
    {
        $findCalls = 0;
        $updatedSql = '';
        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql) use (&$findCalls, &$updatedSql): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                $stmt->method('execute')->willReturn(true);
                if (str_contains($sql, 'FROM FeedPosts p')) {
                    $findCalls++;
                    $stmt->method('fetch')->willReturn([
                        'id' => 'post-1',
                        'forumId' => 'forum-1',
                        'userId' => 'user-1',
                        'type' => 'text',
                        'content' => '{"text":"Hi"}',
                        'isDraft' => 0,
                        'keepForever' => $findCalls >= 2 ? 1 : 0,
                        'createdAt' => '2026-01-01 10:00:00',
                        'updatedAt' => '2026-01-01 10:00:00',
                    ]);
                } elseif (str_starts_with($sql, 'UPDATE FeedPosts SET')) {
                    $updatedSql = $sql;
                }
                return $stmt;
            }
        );

        $res = $this->createController()->updatePostRetention(
            $this->createRequest(['keepForever' => true]),
            new Response(),
            ['forumId' => 'forum-1', 'postId' => 'post-1'],
        );

        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('keepForever = ?', $updatedSql);
        $payload = json_decode((string) $res->getBody(), true)['data'];
        $this->assertTrue($payload['keepForever']);
    }

    private function createController(): AdminApiForumController
    {
        $forumRepo = new ForumRepository($this->pdo);
        $memberRepo = new ForumMemberRepository($this->pdo);
        $postRepo = new FeedPostRepository($this->pdo);
        $voteRepo = new FeedPostVoteRepository($this->pdo);
        $commentRepo = new FeedPostCommentRepository($this->pdo);
        $imageService = new ImageService($this->logger, new MediaService($this->logger));
        $travelRelationRepo = new TravelRelationRepository($this->pdo);
        $userRepo = new UserRepository($this->pdo);
        $notificationService = new NotificationService(
            new NotificationRepository($this->pdo),
            new PushSubscriptionRepository($this->pdo),
            new NotificationPreferenceService(new NotificationPreferenceRepository($this->pdo)),
        );
        $forumService = new ForumService(
            $forumRepo,
            $memberRepo,
            $postRepo,
            $voteRepo,
            $commentRepo,
            $imageService,
            $travelRelationRepo,
            $notificationService,
            $userRepo,
        );
        $auditService = new AdminAuditService(new AdminAuditLogRepository($this->pdo));

        return new AdminApiForumController(
            $forumRepo,
            $memberRepo,
            $postRepo,
            $commentRepo,
            $forumService,
            $auditService,
        );
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function createRequest(?array $body = null): ServerRequestInterface
    {
        $admin = new AuthenticatedUser(
            id: 'admin-1',
            email: 'admin@example.org',
            isAdmin: true,
            jti: 'jti-admin-1',
        );
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getAttribute')->willReturnCallback(
            static fn(string $name): mixed => $name === AuthenticatedUser::class ? $admin : null
        );
        $request->method('getParsedBody')->willReturn($body);
        $request->method('getHeaderLine')->willReturn('');
        $request->method('getServerParams')->willReturn(['REMOTE_ADDR' => '127.0.0.1']);
        return $request;
    }
}
