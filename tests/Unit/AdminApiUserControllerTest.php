<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Controllers\AdminApi\AdminApiUserController;
use Sinclear\Api\Repository\AdminAuditLogRepository;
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
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\AdminUserService;
use Sinclear\Api\Services\UserPreferenceService;
use Slim\Psr7\Response;

final class AdminApiUserControllerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        if (!class_exists(PDO::class)) {
            $this->markTestSkipped('ext-pdo ist in dieser Umgebung nicht verfuegbar');
        }

        $this->pdo = $this->createStub(PDO::class);
    }

    public function testCreateWithEmailOnlyReturns201AndDerivesDisplayName(): void
    {
        $insertedParams = null;
        $auditParams = null;

        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql) use (&$insertedParams, &$auditParams): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                if (str_starts_with($sql, 'INSERT INTO User')) {
                    $stmt->method('execute')->willReturnCallback(
                        static function (array $params) use (&$insertedParams): bool {
                            $insertedParams = $params;
                            return true;
                        }
                    );
                } elseif (str_starts_with($sql, 'INSERT INTO AdminAuditLog')) {
                    $stmt->method('execute')->willReturnCallback(
                        static function (array $params) use (&$auditParams): bool {
                            $auditParams = $params;
                            return true;
                        }
                    );
                } else {
                    $stmt->method('execute')->willReturn(true);
                }

                if (str_contains($sql, 'WHERE email = ?')) {
                    $stmt->method('fetch')->willReturn(false);
                } elseif (str_contains($sql, 'WHERE id = ?')) {
                    $stmt->method('fetch')->willReturnCallback(
                        static function () use (&$insertedParams): array|false {
                            if ($insertedParams === null) {
                                return false;
                            }
                            return [
                                'id' => $insertedParams[0],
                                'email' => $insertedParams[1],
                                'displayName' => $insertedParams[3],
                                'discordId' => $insertedParams[4],
                                'isAdmin' => 0,
                                'image' => null,
                                'discordAvatarHash' => null,
                                'createdAt' => '2026-12-26 21:00:00.000',
                                'birthday' => null,
                            ];
                        }
                    );
                }

                return $stmt;
            }
        );

        $res = $this->createController()->create(
            $this->createRequest(['email' => '  Max.Muster@Example.COM  ']),
            new Response(),
        );

        self::assertSame(201, $res->getStatusCode());
        $data = json_decode((string) $res->getBody(), true)['data'];
        self::assertSame('max.muster@example.com', $data['email']);
        self::assertSame('max.muster', $data['displayName']);
        self::assertNull($data['discordId']);
        self::assertFalse($data['isAdmin']);
        self::assertNull($data['lastActiveAt']);
        self::assertNotNull($insertedParams);
        self::assertSame('max.muster@example.com', $insertedParams[1]);
        self::assertSame('max.muster', $insertedParams[3]);
        self::assertNull($insertedParams[4]);
        self::assertNotNull($auditParams);
        self::assertSame('create', $auditParams[2]);
        self::assertSame('user', $auditParams[3]);
    }

    public function testCreateWithDiscordIdPersistsTrimmedDiscordId(): void
    {
        $insertedParams = null;

        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql) use (&$insertedParams): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                if (str_starts_with($sql, 'INSERT INTO User')) {
                    $stmt->method('execute')->willReturnCallback(
                        static function (array $params) use (&$insertedParams): bool {
                            $insertedParams = $params;
                            return true;
                        }
                    );
                } else {
                    $stmt->method('execute')->willReturn(true);
                }

                if (str_contains($sql, 'WHERE email = ?') || str_contains($sql, 'WHERE discordId = ?')) {
                    $stmt->method('fetch')->willReturn(false);
                } elseif (str_contains($sql, 'WHERE id = ?')) {
                    $stmt->method('fetch')->willReturnCallback(
                        static function () use (&$insertedParams): array|false {
                            if ($insertedParams === null) {
                                return false;
                            }
                            return [
                                'id' => $insertedParams[0],
                                'email' => $insertedParams[1],
                                'displayName' => $insertedParams[3],
                                'discordId' => $insertedParams[4],
                                'isAdmin' => 0,
                                'image' => null,
                                'discordAvatarHash' => null,
                                'createdAt' => '2026-12-26 21:00:00.000',
                                'birthday' => null,
                            ];
                        }
                    );
                }

                return $stmt;
            }
        );

        $res = $this->createController()->create(
            $this->createRequest([
                'email' => 'ada@example.org',
                'discordId' => ' 123456789012345678 ',
            ]),
            new Response(),
        );

        self::assertSame(201, $res->getStatusCode());
        $data = json_decode((string) $res->getBody(), true)['data'];
        self::assertSame('ada@example.org', $data['email']);
        self::assertSame('123456789012345678', $data['discordId']);
        self::assertSame('123456789012345678', $insertedParams[4]);
    }

    public function testCreateRejectsMissingOrInvalidEmail(): void
    {
        $controller = $this->createController();

        $missing = $controller->create($this->createRequest([]), new Response());
        self::assertSame(400, $missing->getStatusCode());
        self::assertSame('email_required', json_decode((string) $missing->getBody(), true)['error']);

        $empty = $controller->create($this->createRequest(['email' => '   ']), new Response());
        self::assertSame(400, $empty->getStatusCode());
        self::assertSame('email_required', json_decode((string) $empty->getBody(), true)['error']);

        $invalid = $controller->create($this->createRequest(['email' => 'not-an-email']), new Response());
        self::assertSame(400, $invalid->getStatusCode());
        self::assertSame('invalid_email', json_decode((string) $invalid->getBody(), true)['error']);

        $nonString = $controller->create($this->createRequest(['email' => 12345]), new Response());
        self::assertSame(400, $nonString->getStatusCode());
        self::assertSame('invalid_email', json_decode((string) $nonString->getBody(), true)['error']);
    }

    public function testCreateRejectsInvalidDiscordId(): void
    {
        $controller = $this->createController();

        $short = $controller->create(
            $this->createRequest(['email' => 'ada@example.org', 'discordId' => '12345']),
            new Response(),
        );
        self::assertSame(400, $short->getStatusCode());
        self::assertSame('invalid_discord_id', json_decode((string) $short->getBody(), true)['error']);

        $handle = $controller->create(
            $this->createRequest(['email' => 'ada@example.org', 'discordId' => 'ada#1234']),
            new Response(),
        );
        self::assertSame(400, $handle->getStatusCode());
        self::assertSame('invalid_discord_id', json_decode((string) $handle->getBody(), true)['error']);

        $nonString = $controller->create(
            $this->createRequest(['email' => 'ada@example.org', 'discordId' => 123456789012345678]),
            new Response(),
        );
        self::assertSame(400, $nonString->getStatusCode());
        self::assertSame('invalid_discord_id', json_decode((string) $nonString->getBody(), true)['error']);
    }

    public function testCreateReturns409WhenEmailAlreadyExists(): void
    {
        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                $stmt->method('execute')->willReturn(true);
                if (str_contains($sql, 'WHERE email = ?')) {
                    $stmt->method('fetch')->willReturn(['id' => 'existing-1', 'email' => 'ada@example.org']);
                }
                return $stmt;
            }
        );

        $res = $this->createController()->create(
            $this->createRequest(['email' => 'ada@example.org']),
            new Response(),
        );

        self::assertSame(409, $res->getStatusCode());
        self::assertSame('email_already_exists', json_decode((string) $res->getBody(), true)['error']);
    }

    public function testCreateReturns409WhenDiscordIdAlreadyExists(): void
    {
        $this->pdo->method('prepare')->willReturnCallback(
            function (string $sql): PDOStatement {
                $stmt = $this->createStub(PDOStatement::class);
                $stmt->method('execute')->willReturn(true);
                if (str_contains($sql, 'WHERE email = ?')) {
                    $stmt->method('fetch')->willReturn(false);
                } elseif (str_contains($sql, 'WHERE discordId = ?')) {
                    $stmt->method('fetch')->willReturn(['id' => 'existing-2', 'discordId' => '123456789012345678']);
                }
                return $stmt;
            }
        );

        $res = $this->createController()->create(
            $this->createRequest([
                'email' => 'new@example.org',
                'discordId' => '123456789012345678',
            ]),
            new Response(),
        );

        self::assertSame(409, $res->getStatusCode());
        self::assertSame('discord_id_already_exists', json_decode((string) $res->getBody(), true)['error']);
    }

    private function createController(): AdminApiUserController
    {
        $adminUserService = new AdminUserService(
            new UserRepository($this->pdo),
            new UserPreferenceService(new UserPreferenceRepository($this->pdo)),
            new SocialInfoRepository($this->pdo),
            new ContactInfoRepository($this->pdo),
            new UserActivityRepository($this->pdo),
            new GameAccountRepository($this->pdo),
            new RefreshTokenRepository($this->pdo),
            new DavTokenRepository($this->pdo),
            new LaMetricTokenRepository($this->pdo),
            new McpApiKeyRepository($this->pdo),
            new PushSubscriptionRepository($this->pdo),
        );
        $auditService = new AdminAuditService(new AdminAuditLogRepository($this->pdo));

        return new AdminApiUserController($adminUserService, $auditService);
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
