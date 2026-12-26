<?php

namespace Sinclear\Api\Services;

use DateTimeZone;
use Sinclear\Api\Repository\ContactInfoRepository;
use Sinclear\Api\Repository\DavTokenRepository;
use Sinclear\Api\Repository\GameAccountRepository;
use Sinclear\Api\Repository\LaMetricTokenRepository;
use Sinclear\Api\Repository\McpApiKeyRepository;
use Sinclear\Api\Repository\PushSubscriptionRepository;
use Sinclear\Api\Repository\RefreshTokenRepository;
use Sinclear\Api\Repository\SocialInfoRepository;
use Sinclear\Api\Repository\UserActivityRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Admin-Sicht und -Verwaltung von Nutzerdaten.
 *
 * Anders als die oeffentlichen Nutzer-Endpunkte werden hier keine
 * Sichtbarkeitsfilter angewendet. Secrets (Passwort-/Token-Hashes, Tokenwerte,
 * Push-Endpunkte und Push-Schluessel) werden bewusst nie ausgeliefert.
 */
final readonly class AdminUserService
{
    private const int TOKEN_LIST_LIMIT = 50;

    public function __construct(
        private UserRepository $userRepo,
        private UserPreferenceService $preferenceService,
        private SocialInfoRepository $socialInfoRepo,
        private ContactInfoRepository $contactInfoRepo,
        private UserActivityRepository $activityRepo,
        private GameAccountRepository $gameAccountRepo,
        private RefreshTokenRepository $refreshTokenRepo,
        private DavTokenRepository $davTokenRepo,
        private LaMetricTokenRepository $laMetricTokenRepo,
        private McpApiKeyRepository $mcpApiKeyRepo,
        private PushSubscriptionRepository $pushSubscriptionRepo,
    ) {}

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{page: int, limit: int, total: int, totalPages: int}}
     */
    public function listSummaries(int $page, int $limit, ?string $query = null, ?bool $isAdmin = null): array
    {
        $result = $this->userRepo->listPaginated($page, $limit, $query, $isAdmin);
        $userIds = array_map(static fn(array $u): string => (string) $u['id'], $result['data']);
        $activities = $this->activityRepo->getBulkLastActive($userIds);

        $result['data'] = array_map(
            static function (array $user) use ($activities): array {
                $activity = $activities[(string) $user['id']] ?? null;

                return [
                    'id' => $user['id'],
                    'email' => $user['email'],
                    'displayName' => $user['displayName'],
                    'image' => $user['image'] ?? null,
                    'discordId' => $user['discordId'] ?? null,
                    'isAdmin' => (bool) ($user['isAdmin'] ?? false),
                    'createdAt' => self::timestamp($user['createdAt'] ?? null),
                    'lastActiveAt' => $activity !== null
                        ? self::timestamp($activity['lastActiveAt'])
                        : null,
                ];
            },
            $result['data'],
        );

        return $result;
    }

    /**
     * Legt einen neuen Nutzer per Admin-Eingabe an.
     *
     * Der initiale Anzeigename wird aus dem Lokalteil der E-Mail-Adresse
     * abgeleitet; beim ersten Login durchlaeuft der Nutzer das Onboarding.
     *
     * @return array<string, mixed>
     */
    public function createUser(string $email, ?string $discordId = null): array
    {
        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail === '') {
            throw new \InvalidArgumentException('email_required');
        }
        if (strlen($normalizedEmail) > 191 || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('invalid_email');
        }

        $normalizedDiscordId = $discordId !== null ? trim($discordId) : null;
        if ($normalizedDiscordId === '') {
            $normalizedDiscordId = null;
        }
        if ($normalizedDiscordId !== null && preg_match('/^\d{17,20}$/', $normalizedDiscordId) !== 1) {
            throw new \InvalidArgumentException('invalid_discord_id');
        }

        if ($this->userRepo->findByEmail($normalizedEmail) !== null) {
            throw new \RuntimeException('email_already_exists');
        }
        if ($normalizedDiscordId !== null && $this->userRepo->findByDiscordId($normalizedDiscordId) !== null) {
            throw new \RuntimeException('discord_id_already_exists');
        }

        $localPart = strstr($normalizedEmail, '@', true);
        $displayName = is_string($localPart) && trim($localPart) !== ''
            ? substr(trim($localPart), 0, 191)
            : 'User';

        $created = $this->userRepo->create($normalizedEmail, $displayName, $normalizedDiscordId);

        return [
            'id' => $created['id'],
            'email' => $created['email'],
            'displayName' => $created['displayName'],
            'image' => $created['image'] ?? null,
            'discordId' => $created['discordId'] ?? null,
            'isAdmin' => (bool) ($created['isAdmin'] ?? false),
            'createdAt' => self::timestamp($created['createdAt'] ?? null),
            'lastActiveAt' => null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function getDetail(string $userId): ?array
    {
        $user = $this->userRepo->findById($userId);
        if ($user === null) {
            return null;
        }

        $preferences = $this->preferenceService->getAll($userId);
        $social = $this->socialInfoRepo->findByUserId($userId) ?? [];
        $contact = $this->contactInfoRepo->findByUserId($userId) ?? [];
        $activity = $this->activityRepo->getLastActive($userId);
        $gameAccounts = $this->gameAccountRepo->listByUserId($userId);

        $davTokens = $this->davTokenRepo->listByUser($userId, 1, self::TOKEN_LIST_LIMIT);
        $mcpKeys = $this->mcpApiKeyRepo->listByUser($userId, 1, self::TOKEN_LIST_LIMIT);
        $laMetricToken = $this->laMetricTokenRepo->findByUserId($userId);

        return [
            'id' => $user['id'],
            'email' => $user['email'],
            'displayName' => $user['displayName'],
            'image' => $user['image'] ?? null,
            'discordId' => $user['discordId'] ?? null,
            'discordAvatarHash' => $user['discordAvatarHash'] ?? null,
            'isAdmin' => (bool) ($user['isAdmin'] ?? false),
            'birthday' => $user['birthday'] ?? null,
            'createdAt' => self::timestamp($user['createdAt'] ?? null),
            'activity' => $activity !== null ? [
                'lastActiveAt' => self::timestamp($activity['lastActiveAt']),
                'lastActiveEndpoint' => $activity['lastActiveEndpoint'] ?? null,
            ] : null,
            'preferences' => $this->formatPreferences($preferences),
            'social' => $this->formatSocial($social),
            'contact' => $this->formatContact($contact),
            'gameAccounts' => array_map($this->formatGameAccount(...), $gameAccounts),
            'tokens' => [
                'refresh' => [
                    'count' => $this->refreshTokenRepo->countByUserId($userId),
                    'items' => array_map(
                        static fn(array $t): array => [
                            'id' => $t['id'],
                            'familyId' => $t['familyId'],
                            'expiresAt' => self::timestamp($t['expiresAt'] ?? null),
                            'revokedAt' => self::timestamp($t['revokedAt'] ?? null),
                            'createdAt' => self::timestamp($t['createdAt'] ?? null),
                        ],
                        $this->refreshTokenRepo->listByUserId($userId, self::TOKEN_LIST_LIMIT),
                    ),
                ],
                'dav' => [
                    'count' => $this->davTokenRepo->countByUser($userId),
                    'items' => array_map(
                        static fn(array $t): array => [
                            'id' => $t['id'],
                            'label' => $t['label'],
                            'expiresAt' => self::timestamp($t['expiresAt'] ?? null),
                            'lastUsedAt' => self::timestamp($t['lastUsedAt'] ?? null),
                            'createdAt' => self::timestamp($t['createdAt'] ?? null),
                        ],
                        $davTokens['data'],
                    ),
                ],
                'laMetric' => [
                    'count' => $laMetricToken !== null ? 1 : 0,
                    'items' => $laMetricToken !== null ? [[
                        'id' => $laMetricToken['id'],
                        'label' => $laMetricToken['label'],
                        'expiresAt' => self::timestamp($laMetricToken['expiresAt'] ?? null),
                        'lastUsedAt' => self::timestamp($laMetricToken['lastUsedAt'] ?? null),
                        'createdAt' => self::timestamp($laMetricToken['createdAt'] ?? null),
                    ]] : [],
                ],
                'mcp' => [
                    'count' => $this->mcpApiKeyRepo->countByUser($userId),
                    'items' => array_map(
                        static fn(array $t): array => [
                            'id' => $t['id'],
                            'label' => $t['label'],
                            'expiresAt' => self::timestamp($t['expiresAt'] ?? null),
                            'createdAt' => self::timestamp($t['createdAt'] ?? null),
                        ],
                        $mcpKeys['data'],
                    ),
                ],
                'pushSubscriptions' => [
                    'count' => $this->pushSubscriptionRepo->countByUserId($userId),
                    'items' => array_map(
                        static fn(array $t): array => [
                            'id' => $t['id'],
                            'type' => $t['type'],
                            'userAgent' => $t['userAgent'] ?? null,
                            'createdAt' => self::timestamp($t['createdAt'] ?? null),
                            'lastSeenAt' => self::timestamp($t['lastSeenAt'] ?? null),
                            'lastSuccessAt' => self::timestamp($t['lastSuccessAt'] ?? null),
                            'consecutiveFailures' => (int) ($t['consecutiveFailures'] ?? 0),
                        ],
                        $this->pushSubscriptionRepo->listByUserId($userId, self::TOKEN_LIST_LIMIT),
                    ),
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $preferences */
    private function formatPreferences(array $preferences): array
    {
        $visibility = [
            'emailVisibility',
            'birthdayVisibility',
            'discordVisibility',
            'fluxerVisibility',
            'matrixVisibility',
            'signalVisibility',
            'whatsappVisibility',
            'unsplashVisibility',
            'instagramVisibility',
            'mastodonVisibility',
            'pixelfedVisibility',
            'blueskyVisibility',
            'youtubeVisibility',
            'twitchVisibility',
        ];

        $result = [
            'language' => $preferences['language'] ?? null,
            'theme' => $preferences['theme'] ?? null,
            'primaryColor' => $preferences['primaryColor'] ?? null,
            'timezone' => $preferences['timezone'] ?? null,
            'syncAvatarFromDiscord' => (bool) ($preferences['syncAvatarFromDiscord'] ?? false),
            'onboardingCompleted' => (bool) ($preferences['onboardingCompleted'] ?? false),
            'minecraftChatEnabled' => (bool) ($preferences['minecraftChatEnabled'] ?? true),
        ];

        foreach ($visibility as $field) {
            $result[$field] = (int) ($preferences[$field] ?? 1);
        }

        $result['createdAt'] = self::timestamp($preferences['createdAt'] ?? null);
        $result['updatedAt'] = self::timestamp($preferences['updatedAt'] ?? null);

        return $result;
    }

    /** @param array<string, mixed> $social */
    private function formatSocial(array $social): array
    {
        return [
            'unsplashHandle' => $social['unsplashHandle'] ?? null,
            'instagramHandle' => $social['instagramHandle'] ?? null,
            'blueskyHandle' => $social['blueskyHandle'] ?? null,
            'youtubeHandle' => $social['youtubeHandle'] ?? null,
            'twitchHandle' => $social['twitchHandle'] ?? null,
            'mastodonHandle' => $social['mastodonHandle'] ?? null,
            'pixelfedHandle' => $social['pixelfedHandle'] ?? null,
        ];
    }

    /** @param array<string, mixed> $contact */
    private function formatContact(array $contact): array
    {
        return [
            'discordHandle' => $contact['discordHandle'] ?? null,
            'fluxerHandle' => $contact['fluxerHandle'] ?? null,
            'signalNumber' => $contact['signalNumber'] ?? null,
            'whatsappNumber' => $contact['whatsappNumber'] ?? null,
            'matrixUser' => $contact['matrixUser'] ?? null,
            'matrixHomeserver' => $contact['matrixHomeserver'] ?? null,
        ];
    }

    /** @param array<string, mixed> $account */
    private function formatGameAccount(array $account): array
    {
        $profile = $account['profile'] ?? null;
        if (is_string($profile) && $profile !== '') {
            $decoded = json_decode($profile, true);
            $profile = is_array($decoded) ? $decoded : null;
        }

        return [
            'id' => $account['id'],
            'game' => $account['game'],
            'accountId' => $account['accountId'],
            'displayName' => $account['displayName'] ?? null,
            'avatarUrl' => $account['avatarUrl'] ?? null,
            'profile' => $profile,
            'lastSyncedAt' => self::timestamp($account['lastSyncedAt'] ?? null),
            'createdAt' => self::timestamp($account['createdAt'] ?? null),
            'updatedAt' => self::timestamp($account['updatedAt'] ?? null),
        ];
    }

    private static function timestamp(mixed $value): ?string
    {
        $instant = DateTimeValue::fromDatabase(is_string($value) ? $value : null);
        if ($instant === null) {
            return null;
        }

        return DateTimeValue::formatInstant($instant, new DateTimeZone('UTC'));
    }
}
