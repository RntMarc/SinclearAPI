<?php

namespace Sinclear\Api\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use InvalidArgumentException;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Repository\EventRelationRepository;
use Sinclear\Api\Repository\ForumMemberRepository;
use Sinclear\Api\Repository\ForumRepository;
use Sinclear\Api\Repository\TravelAccommodationRepository;
use Sinclear\Api\Repository\TravelEventRepository;
use Sinclear\Api\Repository\TravelRelationRepository;
use Sinclear\Api\Repository\TravelTicketRepository;
use Sinclear\Api\Repository\TravelTripRepository;
use Sinclear\Api\Repository\TravelTripSubscriptionRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Repository\SubscriptionRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Services\Auth\OtpService;
use Sinclear\Api\Repository\OtpTokenRepository;
use Sinclear\Api\Services\ModerationRequestService;
use Sinclear\Api\Services\ModerationDeletionService;
use Sinclear\Api\Repository\RecipeRepository;
use Sinclear\Api\Services\PlaceSubmissionService;
use Sinclear\Api\Services\SubscriptionService;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Repository\FeedbackSuggestionRepository;
use Sinclear\Api\Repository\ChatConversationRepository;
use Sinclear\Api\Repository\DirectMessageRepository;
use Sinclear\Api\Repository\TravelChatRepository;
use Sinclear\Api\Services\TravelChatService;
use Sinclear\Api\Services\ImageService;
use Sinclear\Api\Services\ForumService;
use Sinclear\Api\Services\ArcadeGameService;
use Sinclear\Api\Services\Doomlings\DoomlingsPackService;
use Sinclear\Api\Services\LicensePlateAdminService;
use Sinclear\Api\Services\LicensePlateService;
use Sinclear\Api\Services\AnnouncementService;
use Sinclear\Api\Services\AdminUserService;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\OnFireService;
use Sinclear\Api\Services\TravelNotificationService;
use Sinclear\Api\Services\TravelService;
use Sinclear\Api\Repository\ExternalDataCacheRepository;
use Sinclear\Api\Support\DateTimeValue;
use Sinclear\Api\Support\TravelError;
use Sinclear\Api\Support\TravelInput;
use PDO;

final readonly class AdminController
{
    public function __construct(
        private OtpService $otpService,
        private OtpTokenRepository $otpTokenRepo,
        private UserRepository $userRepo,
        private TravelTripRepository $tripRepo,
        private TravelEventRepository $eventRepo,
        private TravelRelationRepository $travelRelationRepo,
        private TravelAccommodationRepository $accommodationRepo,
        private EventRelationRepository $eventRelationRepo,
        private ForumRepository $forumRepo,
        private ForumMemberRepository $forumMemberRepo,
        private ForumService $forumService,
        private SubscriptionRepository $subscriptionRepo,
        private SubscriptionService $subscriptionService,
        private TravelTripSubscriptionRepository $tripSubscriptionRepo,
        private TravelTicketRepository $ticketRepo,
        private PlaceSubmissionService $submissionService,
        private ModerationRequestService $moderationRequestService,
        private ModerationDeletionService $moderationDeletionService,
        private RecipeRepository $recipeRepo,
        private NotificationService $notificationService,
        private FeedbackSuggestionRepository $feedbackSuggestionRepo,
        private ChatConversationRepository $conversationRepo,
        private DirectMessageRepository $directMessageRepo,
        private TravelChatRepository $travelChatRepo,
        private TravelChatService $travelChatService,
        private ImageService $imageService,
        private TravelService $travelService,
        private TravelNotificationService $travelNotifications,
        private ExternalDataCacheRepository $externalDataCacheRepo,
        private ArcadeGameService $arcadeGameService,
        private LicensePlateAdminService $licensePlateAdminService,
        private LicensePlateService $licensePlateService,
        private AnnouncementService $announcementService,
        private AdminUserService $adminUserService,
        private AdminAuditService $auditService,
        private OnFireService $onFireService,
        private PDO $pdo,
        private LoggerInterface $logger,
        private ?DoomlingsPackService $doomlingsPackService = null,
    ) {}

    public function loginPage(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (isset($_SESSION['admin_id'], $_SESSION['admin_email'])) {
            $response->getBody()->write('');
            return $response->withStatus(302)->withHeader('Location', '/api/v2/admin/');
        }

        $html = file_get_contents(__DIR__ . '/../../templates/admin/login.php') ?: '';
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function loginOtpRequest(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $email = trim($body['email'] ?? '');

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ResponseFactory::json(['error' => 'invalid_email'], 400, $response);
        }

        // Security enhancement: Rate limit first regardless of user/admin existence to prevent
        // side-channel enumeration, then return 200 'otp_sent' uniformly.
        if (!$this->otpService->canRequestCode($email)) {
            return ResponseFactory::json(['error' => 'too_many_requests'], 429, $response);
        }

        $user = $this->userRepo->findByEmail($email);
        if ($user !== null && ($user['isAdmin'] ?? false)) {
            $code = $this->otpService->generateCode();
            $this->otpService->sendOtpEmail($email, $code);
            $this->otpService->storeCode($email, $code);
        }

        return ResponseFactory::json(['message' => 'otp_sent'], 200, $response);
    }

    public function loginOtpVerify(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $email = trim($body['email'] ?? '');
        $code = trim($body['code'] ?? '');

        if (empty($code) || !preg_match('/^\d{6}$/', $code)) {
            return ResponseFactory::json(['error' => 'invalid_code'], 400, $response);
        }

        $otpToken = $this->otpTokenRepo->findValidEmailOtp($email, $code);
        if ($otpToken === null) {
            $this->otpTokenRepo->incrementAttemptsForEmail($email, OtpTokenRepository::TYPE_EMAIL_OTP);
            return ResponseFactory::json(['error' => 'invalid_or_expired_code'], 400, $response);
        }

        $user = $this->userRepo->findByEmail($otpToken['email']);
        if ($user === null) {
            return ResponseFactory::json(['error' => 'user_not_found'], 404, $response);
        }

        if (!($user['isAdmin'] ?? false)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $this->otpTokenRepo->markUsed($otpToken['id']);

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        // Regenerate session ID upon successful admin authentication to prevent session fixation attacks
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $user['id'];
        $_SESSION['admin_email'] = $user['email'];

        return ResponseFactory::json(['message' => 'login_success'], 200, $response);
    }

    public function logout(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        session_destroy();

        return $response->withStatus(302)->withHeader('Location', '/api/v2/admin/login');
    }

    public function dashboard(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $userCount = $this->userRepo->countAll();
        $tripCount = $this->tripRepo->countAll();
        $moderationCounts = $this->moderationRequestService->getStatusCounts();
        $openModerationCount = $moderationCounts['unread'] + $moderationCounts['read'] + $moderationCounts['in_work'];
        $cacheStats = $this->externalDataCacheRepo->getStats();
        $externalDataCacheCount = $cacheStats['total'];

        $contentHtml = $this->renderTemplate('dashboard.php', [
            'userCount' => $userCount,
            'tripCount' => $tripCount,
            'openModerationCount' => $openModerationCount,
            'externalDataCacheCount' => $externalDataCacheCount,
        ]);
        $html = $this->renderLayout('Dashboard', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function users(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $params = $request->getQueryParams();
        $query = trim((string) ($params['q'] ?? ''));
        $page = max(1, (int) ($params['page'] ?? 1));
        $limit = min(100, max(1, (int) ($params['limit'] ?? 20)));

        $result = $this->adminUserService->listSummaries(
            $page,
            $limit,
            $query !== '' ? $query : null,
        );

        $rows = '';
        foreach ($result['data'] as $u) {
            $id = htmlspecialchars((string) $u['id'], ENT_QUOTES);
            $email = htmlspecialchars((string) $u['email'], ENT_QUOTES);
            $displayName = htmlspecialchars((string) $u['displayName'], ENT_QUOTES);
            $createdAt = self::adminDateTime($u['createdAt'] ?? null);
            $lastActiveAt = self::adminDateTime($u['lastActiveAt'] ?? null);
            $adminBadge = ($u['isAdmin'] ?? false)
                ? '<span class="badge badge-admin">Admin</span>'
                : '';
            $rows .= <<<ROW
            <tr>
                <td><code>{$id}</code></td>
                <td>{$email}</td>
                <td>{$displayName}</td>
                <td>{$adminBadge}</td>
                <td>{$createdAt}</td>
                <td>{$lastActiveAt}</td>
                <td><a class="btn btn-sm" href="/api/v2/admin/users/{$id}">Details</a></td>
            </tr>
ROW;
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="7" style="text-align:center;color:#666;padding:2rem;">Keine Nutzer gefunden</td></tr>';
        }

        $contentHtml = $this->renderTemplate('users.php', [
            'rows' => $rows,
            'searchQuery' => htmlspecialchars($query, ENT_QUOTES),
            'pagination' => $this->renderPagination($page, $limit, (int) $result['meta']['total'], $query),
            'total' => (string) $result['meta']['total'],
        ]);
        $html = $this->renderLayout('Nutzerverwaltung', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function createUser(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $admin = $this->requireUser($request);
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $rawEmail = $body['email'] ?? null;
        if (!is_string($rawEmail)) {
            return ResponseFactory::json(
                ['error' => $rawEmail === null ? 'email_required' : 'invalid_email'],
                400,
                $response,
            );
        }

        $rawDiscordId = $body['discordId'] ?? null;
        if ($rawDiscordId !== null && !is_string($rawDiscordId)) {
            return ResponseFactory::json(['error' => 'invalid_discord_id'], 400, $response);
        }

        try {
            $created = $this->adminUserService->createUser($rawEmail, $rawDiscordId);
            $this->auditService->record($admin, 'create', 'user', (string) $created['id'], $request);
            return ResponseFactory::json(['data' => $created], 201, $response);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->userErrorResponse($e->getMessage(), $response);
        }
    }

    private function userErrorResponse(string $message, ResponseInterface $response): ResponseInterface
    {
        $map = [
            'email_required' => 400,
            'invalid_email' => 400,
            'invalid_discord_id' => 400,
            'email_already_exists' => 409,
            'discord_id_already_exists' => 409,
        ];
        $status = $map[$message] ?? 500;
        $code = isset($map[$message]) ? $message : 'internal_error';

        return ResponseFactory::json(['error' => $code], $status, $response);
    }

    public function userDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $admin = $this->requireUser($request);
        $user = $this->adminUserService->getDetail((string) $args['id']);

        if ($user === null) {
            $html = $this->renderLayout(
                'Nicht gefunden',
                '<h1>Nutzer nicht gefunden</h1><a href="/api/v2/admin/users" class="btn">Zurück</a>',
                $admin->email,
            );
            $response->getBody()->write($html);
            return $response->withStatus(404)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $profileRows = $this->renderDetailRows([
            'ID' => '<code>' . htmlspecialchars((string) $user['id']) . '</code>',
            'E-Mail' => htmlspecialchars((string) $user['email']),
            'Anzeigename' => htmlspecialchars((string) $user['displayName']),
            'Rolle' => $user['isAdmin'] ? 'Admin' : 'Nutzer',
            'Geburtstag' => self::detailValue($user['birthday'] ?? null),
            'Erstellt am' => self::adminDateTime($user['createdAt'] ?? null),
            'Discord-ID' => self::detailValue($user['discordId'] ?? null),
            'Discord-Avatar-Hash' => self::detailValue($user['discordAvatarHash'] ?? null),
        ]);

        $activity = $user['activity'] ?? null;
        $activityRows = $this->renderDetailRows([
            'Zuletzt aktiv' => $activity !== null ? self::adminDateTime($activity['lastActiveAt'] ?? null) : '–',
            'Letzter Endpunkt' => $activity !== null
                ? self::detailValue($activity['lastActiveEndpoint'] ?? null)
                : '–',
        ]);

        $preferences = $user['preferences'] ?? [];
        $preferenceLabels = [
            'language' => 'Sprache',
            'theme' => 'Theme',
            'primaryColor' => 'Akzentfarbe',
            'timezone' => 'Zeitzone',
            'syncAvatarFromDiscord' => 'Avatar von Discord synchronisieren',
            'onboardingCompleted' => 'Onboarding abgeschlossen',
            'minecraftChatEnabled' => 'Minecraft-Chat aktiviert',
            'emailVisibility' => 'E-Mail-Sichtbarkeit',
            'birthdayVisibility' => 'Geburtstags-Sichtbarkeit',
            'discordVisibility' => 'Discord-Sichtbarkeit',
            'fluxerVisibility' => 'Fluxer-Sichtbarkeit',
            'matrixVisibility' => 'Matrix-Sichtbarkeit',
            'signalVisibility' => 'Signal-Sichtbarkeit',
            'whatsappVisibility' => 'WhatsApp-Sichtbarkeit',
            'unsplashVisibility' => 'Unsplash-Sichtbarkeit',
            'instagramVisibility' => 'Instagram-Sichtbarkeit',
            'mastodonVisibility' => 'Mastodon-Sichtbarkeit',
            'pixelfedVisibility' => 'Pixelfed-Sichtbarkeit',
            'blueskyVisibility' => 'Bluesky-Sichtbarkeit',
            'youtubeVisibility' => 'YouTube-Sichtbarkeit',
            'twitchVisibility' => 'Twitch-Sichtbarkeit',
            'createdAt' => 'Erstellt am',
            'updatedAt' => 'Aktualisiert am',
        ];
        $preferenceRows = $this->renderDetailRowsFromMap($preferences, $preferenceLabels);

        $socialLabels = [
            'unsplashHandle' => 'Unsplash',
            'instagramHandle' => 'Instagram',
            'blueskyHandle' => 'Bluesky',
            'youtubeHandle' => 'YouTube',
            'twitchHandle' => 'Twitch',
            'mastodonHandle' => 'Mastodon',
            'pixelfedHandle' => 'Pixelfed',
        ];
        $socialRows = $this->renderDetailRowsFromMap($user['social'] ?? [], $socialLabels);

        $contactLabels = [
            'discordHandle' => 'Discord',
            'fluxerHandle' => 'Fluxer',
            'signalNumber' => 'Signal',
            'whatsappNumber' => 'WhatsApp',
            'matrixUser' => 'Matrix-Benutzer',
            'matrixHomeserver' => 'Matrix-Homeserver',
        ];
        $contactRows = $this->renderDetailRowsFromMap($user['contact'] ?? [], $contactLabels);

        $gameRows = '';
        foreach ($user['gameAccounts'] ?? [] as $account) {
            $gameRows .= '<tr>'
                . '<td>' . htmlspecialchars((string) ($account['game'] ?? '')) . '</td>'
                . '<td>' . self::detailValue($account['accountId'] ?? null) . '</td>'
                . '<td>' . self::detailValue($account['displayName'] ?? null) . '</td>'
                . '<td>' . self::adminDateTime($account['lastSyncedAt'] ?? null) . '</td>'
                . '<td>' . self::adminDateTime($account['createdAt'] ?? null) . '</td>'
                . '</tr>';
        }
        if ($gameRows === '') {
            $gameRows = '<tr><td colspan="5" style="color:#666;">Keine verknüpften Spiele-Accounts</td></tr>';
        }

        $tokens = $user['tokens'] ?? [];
        $tokenSections = '';
        $tokenSections .= $this->renderTokenSection('Refresh-Tokens', $tokens['refresh'] ?? [], [
            'id' => 'ID',
            'familyId' => 'Familie',
            'expiresAt' => 'Ablauf',
            'revokedAt' => 'Widerrufen am',
            'createdAt' => 'Erstellt am',
        ]);
        $tokenSections .= $this->renderTokenSection('DAV-Tokens', $tokens['dav'] ?? [], [
            'id' => 'ID',
            'label' => 'Label',
            'expiresAt' => 'Ablauf',
            'lastUsedAt' => 'Zuletzt genutzt',
            'createdAt' => 'Erstellt am',
        ]);
        $tokenSections .= $this->renderTokenSection('LaMetric-Token', $tokens['laMetric'] ?? [], [
            'id' => 'ID',
            'label' => 'Label',
            'expiresAt' => 'Ablauf',
            'lastUsedAt' => 'Zuletzt genutzt',
            'createdAt' => 'Erstellt am',
        ]);
        $tokenSections .= $this->renderTokenSection('MCP-API-Keys', $tokens['mcp'] ?? [], [
            'id' => 'ID',
            'label' => 'Label',
            'expiresAt' => 'Ablauf',
            'createdAt' => 'Erstellt am',
        ]);
        $tokenSections .= $this->renderTokenSection('Push-Subscriptions', $tokens['pushSubscriptions'] ?? [], [
            'id' => 'ID',
            'type' => 'Typ',
            'userAgent' => 'User-Agent',
            'createdAt' => 'Erstellt am',
            'lastSeenAt' => 'Zuletzt gesehen',
            'lastSuccessAt' => 'Letzter Erfolg',
            'consecutiveFailures' => 'Fehlversuche',
        ]);

        $contentHtml = $this->renderTemplate('user_detail.php', [
            'displayName' => htmlspecialchars((string) $user['displayName']),
            'email' => htmlspecialchars((string) $user['email']),
            'profileRows' => $profileRows,
            'activityRows' => $activityRows,
            'preferenceRows' => $preferenceRows,
            'socialRows' => $socialRows,
            'contactRows' => $contactRows,
            'gameRows' => $gameRows,
            'tokenSections' => $tokenSections,
        ]);
        $html = $this->renderLayout(
            'Nutzer: ' . htmlspecialchars((string) $user['displayName']),
            $contentHtml,
            $admin->email,
        );

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function adminUsersJson(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        $query = trim((string) ($request->getQueryParams()['q'] ?? ''));
        $result = $this->adminUserService->listSummaries(1, 100, $query !== '' ? $query : null);

        return ResponseFactory::json([
            'data' => $result['data'],
            'meta' => $result['meta'],
        ], 200, $response);
    }

    public function travel(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        $allTrips = $this->tripRepo->findAll();
        $allEvents = $this->eventRepo->findAll();

        $tripById = [];
        foreach ($allTrips as $t) {
            $tripById[$t['id']] = $t['name'];
        }

        $tripRows = '';
        $tripsData = [];
        foreach ($allTrips as $t) {
            $id = htmlspecialchars($t['id']);
            $name = htmlspecialchars($t['name']);
            $desc = htmlspecialchars($t['description'] ?? '');
            [$start, $end] = $this->formatPeriod($t);
            $hastickets = $t['hastickets'] === '1' ? 'Ja' : 'Nein';
            $timezone = DateTimeValue::normalizeTimeZone(
                isset($t['timezone']) ? (string) $t['timezone'] : null,
            );
            $tripsData[$t['id']] = [
                'id' => $t['id'],
                'name' => $t['name'] ?? '',
                'description' => $t['description'] ?? '',
                'allDay' => !empty($t['allDay']),
                'timezone' => $timezone,
                'startDate' => $t['startDate'] ?? '',
                'endDate' => $t['endDate'] ?? '',
                'startAtLocal' => self::storedInstantForInput($t['startAt'] ?? null, $timezone),
                'endAtLocal' => self::storedInstantForInput($t['endAt'] ?? null, $timezone),
                'hastickets' => $t['hastickets'] ?? '0',
                'ticket' => $t['ticket'] ?? '',
                'ticketUrl' => $t['ticketUrl'] ?? '',
            ];
            $tripRows .= <<<ROW
            <tr>
                <td style="max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$id}">{$id}</td>
                <td><a href="/api/v2/admin/travel/trips/{$id}" style="color:#5865F2;text-decoration:none;">{$name}</a></td>
                <td style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$desc}">{$desc}</td>
                <td>{$start} – {$end}</td>
                <td>{$hastickets}</td>
                <td class="flex" style="gap:0.4rem;">
                    <button class="btn btn-sm btn-primary" onclick="editTrip('{$id}')">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deleteTrip('{$id}', '{$name}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        $eventRows = '';
        foreach ($allEvents as $e) {
            $eId = htmlspecialchars($e['ID']);
            $eName = htmlspecialchars($e['name']);
            $eDesc = htmlspecialchars($e['description'] ?? '');
            $eTripId = $e['trip'] ?? '';
            $eTripName = $eTripId !== '' && isset($tripById[$eTripId])
                ? htmlspecialchars($tripById[$eTripId])
                : '–';
            [$eStart, $eEnd] = $this->formatPeriod($e);
            $eventRows .= <<<ROW
            <tr>
                <td style="max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$eId}">{$eId}</td>
                <td><a href="/api/v2/admin/travel/events/{$eId}" style="color:#5865F2;text-decoration:none;">{$eName}</a></td>
                <td style="max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$eDesc}">{$eDesc}</td>
                <td>{$eTripName}</td>
                <td>{$eStart}</td>
                <td>{$eEnd}</td>
                <td class="flex" style="gap:0.4rem;">
                    <button class="btn btn-sm btn-primary" onclick="editEvent('{$eId}')">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deleteEvent('{$eId}', '{$eName}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        $tripOptions = '<option value="">– Keine Reise (Standalone) –</option>';
        foreach ($allTrips as $t) {
            $tid = htmlspecialchars($t['id']);
            $tname = htmlspecialchars($t['name']);
            $tripOptions .= "<option value=\"{$tid}\">{$tname}</option>";
        }

        $eventsData = [];
        foreach ($allEvents as $e) {
            $timezone = DateTimeValue::normalizeTimeZone(
                isset($e['timezone']) ? (string) $e['timezone'] : null,
            );
            $eventsData[$e['ID']] = [
                'id' => $e['ID'],
                'name' => $e['name'] ?? '',
                'description' => $e['description'] ?? '',
                'trip' => $e['trip'] ?? '',
                'allDay' => !empty($e['allDay']),
                'timezone' => $timezone,
                'startDate' => $e['startDate'] ?? '',
                'endDate' => $e['endDate'] ?? '',
                'startAtLocal' => self::storedInstantForInput($e['startAt'] ?? null, $timezone),
                'endAtLocal' => self::storedInstantForInput($e['endAt'] ?? null, $timezone),
                'hastickets' => $e['hastickets'] ?? '0',
                'ticket' => $e['ticket'] ?? '',
                'ticketUrl' => $e['ticketUrl'] ?? '',
                'url' => $e['url'] ?? '',
                'image' => $e['image'] ?? '',
                'organizer' => $e['organizer'] ?? '',
                'address' => $e['address'] ?? '',
                'latitude' => $e['latitude'] ?? '',
                'longitude' => $e['longitude'] ?? '',
                'OSMID' => $e['OSMID'] ?? '',
                'citySlug' => $e['citySlug'] ?? '',
            ];
        }

        $contentHtml = $this->renderTemplate('travel.php', [
            'tripRows' => $tripRows,
            'eventRows' => $eventRows,
            'tripOptions' => $tripOptions,
            'tripsData' => json_encode($tripsData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'eventsData' => json_encode($eventsData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'timezoneOptions' => $this->timezoneOptions(DateTimeValue::DEFAULT_TIMEZONE),
        ]);
        $html = $this->renderLayout('Reisen & Events', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function createTrip(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $trip = $this->travelService->createTrip($user, $this->parsedBody($request));
            return ResponseFactory::json(['data' => $trip], 201, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function updateTrip(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $trip = $this->travelService->updateTrip($user, $args['id'], $this->parsedBody($request));
            return ResponseFactory::json(['data' => $trip], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function deleteTrip(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $this->travelService->deleteTrip($user, $args['id']);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function createEvent(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $this->parsedBody($request);
        $tripId = isset($body['trip']) && is_string($body['trip']) && trim($body['trip']) !== ''
            ? trim($body['trip']) : null;

        try {
            $event = $tripId !== null
                ? $this->travelService->createTripEvent($user, $tripId, $body)
                : $this->travelService->createStandaloneEvent($user, $body);
            return ResponseFactory::json(['data' => $event], 201, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function updateEvent(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $event = $this->eventRepo->findById($args['id']);
        if ($event === null) {
            return ResponseFactory::json(['error' => 'event_not_found'], 404, $response);
        }

        $body = $this->parsedBody($request);
        $tripId = $event['trip'] ?? null;

        try {
            $updated = $tripId !== null
                ? $this->travelService->updateTripEvent($user, $tripId, $args['id'], $body)
                : $this->travelService->updateStandaloneEvent($user, $args['id'], $body);
            return ResponseFactory::json(['data' => $updated], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function deleteEvent(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $event = $this->eventRepo->findById($args['id']);
        if ($event === null) {
            return ResponseFactory::json(['error' => 'event_not_found'], 404, $response);
        }

        try {
            $tripId = $event['trip'] ?? null;
            if ($tripId !== null) {
                $this->travelService->deleteTripEvent($user, $tripId, $args['id']);
            } else {
                $this->travelService->deleteStandaloneEvent($user, $args['id']);
            }
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function createTripChat(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $tripId = $args['id'];

        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            return ResponseFactory::json(['error' => 'trip_not_found'], 404, $response);
        }
        if (!$this->tripIsOperational($trip)) {
            return $this->tripNotActiveResponse($response);
        }

        $existing = $this->travelChatRepo->findByTripId($tripId);
        if ($existing !== null) {
            return ResponseFactory::json(['data' => $existing], 200, $response);
        }

        $chat = $this->travelChatService->createForTrip($tripId);

        return ResponseFactory::json(['data' => $chat], 201, $response);
    }

    public function deleteTripChat(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $tripId = $args['id'];

        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            return ResponseFactory::json(['error' => 'trip_not_found'], 404, $response);
        }
        if (!$this->tripIsOperational($trip)) {
            return $this->tripNotActiveResponse($response);
        }

        $existing = $this->travelChatRepo->findByTripId($tripId);
        if ($existing === null) {
            return ResponseFactory::json(['error' => 'chat_not_found'], 404, $response);
        }

        $this->travelChatService->deleteForTrip($tripId);

        return ResponseFactory::noContent($response);
    }

    public function createEventChat(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $eventId = $args['id'];

        $event = $this->eventRepo->findById($eventId);
        if ($event === null) {
            return ResponseFactory::json(['error' => 'event_not_found'], 404, $response);
        }

        $existing = $this->travelChatRepo->findByEventId($eventId);
        if ($existing !== null) {
            return ResponseFactory::json(['data' => $existing], 200, $response);
        }

        $chat = $this->travelChatService->createForEvent($eventId);

        return ResponseFactory::json(['data' => $chat], 201, $response);
    }

    public function deleteEventChat(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $eventId = $args['id'];

        $event = $this->eventRepo->findById($eventId);
        if ($event === null) {
            return ResponseFactory::json(['error' => 'event_not_found'], 404, $response);
        }

        $existing = $this->travelChatRepo->findByEventId($eventId);
        if ($existing === null) {
            return ResponseFactory::json(['error' => 'chat_not_found'], 404, $response);
        }

        $this->travelChatService->deleteForEvent($eventId);

        return ResponseFactory::noContent($response);
    }

    public function updateTripChatImage(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $tripId = $args['id'];
        $body = $request->getParsedBody();

        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            return ResponseFactory::json(['error' => 'trip_not_found'], 404, $response);
        }
        if (!$this->tripIsOperational($trip)) {
            return $this->tripNotActiveResponse($response);
        }

        try {
            $travelChat = $this->travelChatRepo->findByTripId($tripId);
        } catch (\Throwable) {
            return ResponseFactory::json(['error' => 'chat_table_missing'], 500, $response);
        }
        if ($travelChat === null) {
            return ResponseFactory::json(['error' => 'chat_not_found'], 404, $response);
        }

        $image = null;
        if (isset($body['image']) && is_string($body['image']) && $body['image'] !== '') {
            try {
                $this->imageService->validate($body['image']);
                $image = $body['image'];
            } catch (\InvalidArgumentException $e) {
                return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
            }
        }

        try {
            $this->conversationRepo->updateImage($travelChat['conversationId'], $image);
        } catch (\Throwable $e) {
            $this->logger->error('updateTripChatImage: updateImage failed', ['exception' => $e]);
            return ResponseFactory::json(['error' => 'chat_image_update_failed', 'detail' => $e->getMessage()], 500, $response);
        }

        return ResponseFactory::json(['data' => ['conversationId' => $travelChat['conversationId'], 'image' => $image]], 200, $response);
    }

    public function updateEventChatImage(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $eventId = $args['id'];
        $body = $request->getParsedBody();

        $event = $this->eventRepo->findById($eventId);
        if ($event === null) {
            return ResponseFactory::json(['error' => 'event_not_found'], 404, $response);
        }

        try {
            $travelChat = $this->travelChatRepo->findByEventId($eventId);
        } catch (\Throwable) {
            return ResponseFactory::json(['error' => 'chat_table_missing'], 500, $response);
        }
        if ($travelChat === null) {
            return ResponseFactory::json(['error' => 'chat_not_found'], 404, $response);
        }

        $image = null;
        if (isset($body['image']) && is_string($body['image']) && $body['image'] !== '') {
            try {
                $this->imageService->validate($body['image']);
                $image = $body['image'];
            } catch (\InvalidArgumentException $e) {
                return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
            }
        }

        try {
            $this->conversationRepo->updateImage($travelChat['conversationId'], $image);
        } catch (\Throwable $e) {
            $this->logger->error('updateEventChatImage: updateImage failed', ['exception' => $e]);
            return ResponseFactory::json(['error' => 'chat_image_update_failed', 'detail' => $e->getMessage()], 500, $response);
        }

        return ResponseFactory::json(['data' => ['conversationId' => $travelChat['conversationId'], 'image' => $image]], 200, $response);
    }

    public function linkTripForum(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $tripId = $args['id'];
        $body = $request->getParsedBody();

        $forumId = isset($body['forumId']) && is_string($body['forumId']) && $body['forumId'] !== ''
            ? trim($body['forumId']) : null;

        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            return ResponseFactory::json(['error' => 'trip_not_found'], 404, $response);
        }
        if (!$this->tripIsOperational($trip)) {
            return $this->tripNotActiveResponse($response);
        }

        if ($forumId !== null) {
            $forum = $this->forumRepo->findById($forumId);
            if ($forum === null) {
                return ResponseFactory::json(['error' => 'forum_not_found'], 404, $response);
            }

            $existingTrip = $this->tripRepo->findByForumId($forumId);
            if ($existingTrip !== null && $existingTrip['id'] !== $tripId) {
                return ResponseFactory::json(['error' => 'forum_already_linked'], 409, $response);
            }
        }

        $this->tripRepo->update($tripId, ['forumId' => $forumId]);

        if ($forumId !== null) {
            $participants = $this->travelRelationRepo->findParticipantsByTrip($tripId);
            foreach ($participants as $p) {
                $existingMember = $this->forumMemberRepo->findByForumAndUser($forumId, $p['id']);
                if ($existingMember === null) {
                    $this->forumMemberRepo->join($forumId, $p['id']);
                }
            }
        }

        return ResponseFactory::json(['data' => ['forumId' => $forumId]], 200, $response);
    }

    public function linkTripSubscription(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $tripId = $args['id'];
        $body = $request->getParsedBody();

        $subscriptionId = isset($body['subscriptionId']) && is_string($body['subscriptionId']) && $body['subscriptionId'] !== ''
            ? trim($body['subscriptionId']) : null;

        if ($subscriptionId === null) {
            return ResponseFactory::json(['error' => 'subscriptionId_required'], 400, $response);
        }

        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            return ResponseFactory::json(['error' => 'trip_not_found'], 404, $response);
        }
        if (!$this->tripIsOperational($trip)) {
            return $this->tripNotActiveResponse($response);
        }

        $subscription = $this->subscriptionRepo->findById($subscriptionId);
        if ($subscription === null) {
            return ResponseFactory::json(['error' => 'subscription_not_found'], 404, $response);
        }

        $this->tripSubscriptionRepo->add($tripId, $subscriptionId);

        $this->notifyTripSubscriptionAdded($tripId, $subscriptionId);

        return ResponseFactory::json(['message' => 'subscription_linked'], 200, $response);
    }

    public function unlinkTripSubscription(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $tripId = $args['id'];
        $subscriptionId = $args['subscriptionId'];

        $trip = $this->tripRepo->findById($tripId);
        if ($trip === null) {
            return ResponseFactory::json(['error' => 'trip_not_found'], 404, $response);
        }
        if (!$this->tripIsOperational($trip)) {
            return $this->tripNotActiveResponse($response);
        }

        $this->tripSubscriptionRepo->remove($tripId, $subscriptionId);

        return ResponseFactory::noContent($response);
    }

    public function tripDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = $args['id'];

        $trip = $this->tripRepo->findById($id);
        if ($trip === null) {
            $response->getBody()->write('<h1>Reise nicht gefunden</h1><a href="/api/v2/admin/travel">Zurück</a>');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        // Participants
        $participants = $this->travelRelationRepo->findParticipantRelationsByTrip($id);
        $participantCount = count($participants);

        // All accommodations for the select dropdown + pre-select current
        $allAccommodations = $this->accommodationRepo->findAll();
        $accommodationOptionsForSelect = '';
        foreach ($allAccommodations as $a) {
            $aId = htmlspecialchars($a['ID']);
            $aName = htmlspecialchars($a['name']);
            $accommodationOptionsForSelect .= "<option value=\"{$aId}\">{$aName}</option>";
        }

        $participantRows = '';
        foreach ($participants as $p) {
            $pUserId = htmlspecialchars($p['userid']);
            $pName = htmlspecialchars($p['displayName']);
            $pEmail = htmlspecialchars($p['email']);
            $currentAccId = $p['accommodation'] ?? '';
            $options = '<option value="">– Keine –</option>';
            foreach ($allAccommodations as $a) {
                $aId = htmlspecialchars($a['ID']);
                $aName = htmlspecialchars($a['name']);
                $selected = $aId === $currentAccId ? ' selected' : '';
                $options .= "<option value=\"{$aId}\"{$selected}>{$aName}</option>";
            }
            $pRole = ($p['role'] ?? 'participant') === 'leader' ? 'leader' : 'participant';
            $roleOptions = '<option value="participant"' . ($pRole === 'participant' ? ' selected' : '') . '>Teilnehmer</option>'
                . '<option value="leader"' . ($pRole === 'leader' ? ' selected' : '') . '>Reiseleiter</option>';
            $participantRows .= <<<ROW
            <tr>
                <td>{$pName}</td>
                <td>{$pEmail}</td>
                <td>
                    <select onchange="changeParticipantRole('{$pUserId}', this)" style="background:#1a1a2e;color:#fff;border:1px solid #0f3460;border-radius:6px;padding:0.3rem;">
                        {$roleOptions}
                    </select>
                </td>
                <td>
                    <select onchange="changeAccommodation('{$pUserId}', this)" style="background:#1a1a2e;color:#fff;border:1px solid #0f3460;border-radius:6px;padding:0.3rem;max-width:180px;">
                        {$options}
                    </select>
                </td>
                <td>
                    <button class="btn btn-sm btn-danger" onclick="removeParticipant('{$pUserId}', '{$pName}')">Entfernen</button>
                </td>
            </tr>
ROW;
        }

        // User options for add-participant dropdown
        $allUsers = $this->userRepo->findAll();
        $userOptions = '';
        foreach ($allUsers as $u) {
            $uid = htmlspecialchars($u['id']);
            $uname = htmlspecialchars($u['displayName']);
            $uemail = htmlspecialchars($u['email']);
            $userOptions .= "<option value=\"{$uid}\">{$uname} ({$uemail})</option>";
        }

        // Accommodations table
        $tripAccommodations = $this->accommodationRepo->findByTrip($id);
        $accommodationRows = '';
        foreach ($tripAccommodations as $a) {
            $aId = htmlspecialchars($a['ID']);
            $aName = htmlspecialchars($a['name']);
            $aAddress = htmlspecialchars($a['address'] ?? '');
            $aPhone = htmlspecialchars($a['phone'] ?? '');
            $aMail = htmlspecialchars($a['mail'] ?? '');
            $aContact = $aPhone . ($aMail ? ' / ' . $aMail : '');
            $aIshotel = $a['ishotel'] ? 'Hotel' : 'Privat';
            $accommodationRows .= <<<ROW
            <tr>
                <td>{$aName}</td>
                <td style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$aAddress}">{$aAddress}</td>
                <td>{$aIshotel}</td>
                <td>{$aContact}</td>
                <td class="flex" style="gap:0.4rem;">
                    <button class="btn btn-sm btn-primary" onclick="editAccommodation('{$aId}', `{$aName}`, `{$a['description']}`, `{$aAddress}`, '{$aPhone}', '{$aMail}', '{$a['latitude']}', '{$a['longitude']}', '{$a['OSMID']}', '{$a['ishotel']}', `{$a['citySlug']}`)">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deleteAccommodation('{$aId}', '{$aName}')">Entfernen</button>
                    <button class="btn btn-sm" onclick="deleteAccommodationGlobal('{$aId}', '{$aName}')">Katalog löschen</button>
                </td>
            </tr>
ROW;
        }

        // Events for this trip (linked events with unlink button)
        $allTrips = $this->tripRepo->findAll();
        $tripById = [];
        foreach ($allTrips as $t) {
            $tripById[$t['id']] = $t['name'];
        }

        $tripEvents = $this->eventRepo->findByTrip($id);
        $tripEventCount = count($tripEvents);
        $tripEventRows = '';
        if ($tripEventCount > 0) {
            $tripEventRows .= '<table><thead><tr><th>Name</th><th>Start</th><th>Ende</th><th>Aktionen</th></tr></thead><tbody>';
            foreach ($tripEvents as $e) {
                $eId = htmlspecialchars($e['ID']);
                $eName = htmlspecialchars($e['name']);
                [$eStart, $eEnd] = $this->formatPeriod($e);
                $tripEventRows .= <<<ROW
                <tr>
                    <td><a href="/api/v2/admin/travel/events/{$eId}" style="color:#5865F2;text-decoration:none;">{$eName}</a></td>
                    <td>{$eStart}</td>
                    <td>{$eEnd}</td>
                    <td>
                        <button class="btn btn-sm btn-danger" onclick="unlinkEvent('{$eId}', '{$eName}')">Trennen</button>
                    </td>
                </tr>
ROW;
            }
            $tripEventRows .= '</tbody></table>';
        } else {
            $tripEventRows = '<p style="color:#666;">Keine Events für diese Reise.</p>';
        }

        // All events not linked to this trip (for the link dropdown)
        $allEvents = $this->eventRepo->findAll();
        $availableEventOptions = '';
        foreach ($allEvents as $e) {
            if (($e['trip'] ?? null) === $id) {
                continue;
            }
            $eId = htmlspecialchars($e['ID']);
            $eName = htmlspecialchars($e['name']);
            $eTripLabel = '';
            if (!empty($e['trip'])) {
                $eTripLabel = ' (Reise: ' . htmlspecialchars($tripById[$e['trip']] ?? $e['trip']) . ')';
            }
            $availableEventOptions .= "<option value=\"{$eId}\">{$eName}{$eTripLabel}</option>";
        }

        $tripName = htmlspecialchars($trip['name']);
        $tripDesc = htmlspecialchars($trip['description'] ?? '');
        [$tripStart, $tripEnd] = $this->formatPeriod($trip);

        // Forum linking
        $forumId = $trip['forumId'] ?? null;
        $forumInfo = '';
        if ($forumId !== null) {
            $forum = $this->forumRepo->findById($forumId);
            if ($forum !== null) {
                $forumName = htmlspecialchars($forum['name']);
                $forumInfo = <<<HTML
                <div class="flex" style="gap:0.5rem;align-items:center;">
                    <span>{$forumName}</span>
                    <button class="btn btn-sm btn-danger" onclick="unlinkForum()">Trennen</button>
                </div>
HTML;
            }
        }
        $noForumTextStyle = $forumInfo !== '' ? 'display:none;' : '';
        $allForumsResult = $this->forumRepo->list(1, 99999);
        $forumOptions = '<option value="">– Kein Forum –</option>';
        foreach ($allForumsResult['data'] as $f) {
            $fId = htmlspecialchars($f['id']);
            $fName = htmlspecialchars($f['name']);
            $selected = $fId === $forumId ? ' selected' : '';
            $forumOptions .= "<option value=\"{$fId}\"{$selected}>{$fName}</option>";
        }

        // Subscriptions linking
        $linkedSubscriptionIds = $this->tripSubscriptionRepo->findByTrip($id);
        $allSubscriptions = $this->subscriptionRepo->findAll();
        $subscriptionRows = '';
        $availableSubscriptionOptions = '';
        foreach ($allSubscriptions as $sub) {
            $sId = htmlspecialchars($sub['id']);
            $sName = htmlspecialchars($sub['name']);
            if (in_array($sub['id'], $linkedSubscriptionIds, true)) {
                $subscriptionRows .= <<<ROW
                <tr>
                    <td>{$sName}</td>
                    <td>{$sub['id']}</td>
                    <td><button class="btn btn-sm btn-danger" onclick="unlinkSubscription('{$sId}')">Trennen</button></td>
                </tr>
ROW;
            } else {
                $availableSubscriptionOptions .= "<option value=\"{$sId}\">{$sName}</option>";
            }
        }

        // Chat info
        $hasChat = false;
        $chatInfo = '';
        try {
            $travelChat = $this->travelChatRepo->findByTripId($id);
        } catch (\Throwable) {
            $travelChat = null;
        }
        if ($travelChat !== null) {
            $hasChat = true;
            try {
                $memberCount = $this->conversationRepo->countParticipants($travelChat['conversationId']);
            } catch (\Throwable) {
                $memberCount = '?';
            }
            $chatInfo = <<<HTML
            <div class="flex" style="gap:0.5rem;align-items:center;">
                <span>Gruppenchat aktiv ({$memberCount} Mitglieder)</span>
                <button class="btn btn-sm btn-danger" onclick="deleteTripChat()">Chat löschen</button>
            </div>
HTML;
        }
        $noChatTextStyle = $hasChat ? 'display:none;' : '';
        $createChatBtnStyle = $hasChat ? 'display:none;' : '';

        // Chat icon
        $chatIconSectionStyle = $hasChat ? '' : 'display:none;';
        $chatIconPreviewHtml = '';
        $removeChatIconBtnStyle = 'display:none;';
        if ($hasChat) {
            $chatImage = null;
            try {
                $conversation = $this->conversationRepo->findById($travelChat['conversationId']);
                if ($conversation !== null) {
                    $chatImage = $conversation['image'] ?? null;
                }
            } catch (\Throwable) {}
            if (!empty($chatImage)) {
                $chatIconPreviewHtml = '<img src="data:image/jpeg;base64,' . htmlspecialchars($chatImage) . '" style="width:100%;height:100%;object-fit:cover;">';
                $removeChatIconBtnStyle = '';
            }
        }

        $contentHtml = $this->renderTemplate('trip_detail.php', [
            'tripId' => $id,
            'tripName' => $tripName,
            'tripDescription' => $tripDesc,
            'tripStart' => $tripStart,
            'tripEnd' => $tripEnd,
            'participantRows' => $participantRows,
            'participantCount' => $participantCount,
            'userOptions' => $userOptions,
            'accommodationOptions' => $accommodationOptionsForSelect,
            'accommodationRows' => $accommodationRows,
            'tripEventRows' => $tripEventRows,
            'tripEventCount' => $tripEventCount,
            'availableEventOptions' => $availableEventOptions,
            'forumInfo' => $forumInfo,
            'noForumTextStyle' => $noForumTextStyle,
            'forumOptions' => $forumOptions,
            'subscriptionRows' => $subscriptionRows,
            'availableSubscriptionOptions' => $availableSubscriptionOptions,
            'chatInfo' => $chatInfo,
            'noChatTextStyle' => $noChatTextStyle,
            'createChatBtnStyle' => $createChatBtnStyle,
            'chatIconSectionStyle' => $chatIconSectionStyle,
            'chatIconPreviewHtml' => $chatIconPreviewHtml,
            'removeChatIconBtnStyle' => $removeChatIconBtnStyle,
        ]);
        $html = $this->renderLayout("Reise: {$tripName}", $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function addTripParticipant(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $this->parsedBody($request);

        $userId = trim((string) ($body['userId'] ?? ''));
        if ($userId === '') {
            return ResponseFactory::json(['error' => 'userId_required'], 400, $response);
        }

        $accommodation = isset($body['accommodation']) && is_string($body['accommodation']) && $body['accommodation'] !== ''
            ? trim($body['accommodation']) : null;

        try {
            $relationId = $this->travelService->addParticipant($user, $args['id'], $userId, $accommodation);
            return ResponseFactory::json(['data' => ['id' => $relationId]], 201, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function removeTripParticipant(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $this->travelService->removeParticipant($user, $args['id'], $args['userId']);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function setTripParticipantRole(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $this->parsedBody($request);
        $role = trim((string) ($body['role'] ?? ''));

        try {
            $this->travelService->setParticipantRole($user, $args['id'], $args['userId'], $role);
            return ResponseFactory::json(['message' => 'role_updated'], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function updateParticipantAccommodation(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $tripId = $args['id'];
        $userId = $args['userId'];
        $body = $request->getParsedBody();

        if (!$this->travelRelationRepo->isParticipant($userId, $tripId)) {
            return ResponseFactory::json(['error' => 'not_a_participant'], 404, $response);
        }

        $accommodation = isset($body['accommodation']) && is_string($body['accommodation']) && $body['accommodation'] !== ''
            ? trim($body['accommodation']) : null;

        $this->travelRelationRepo->updateAccommodation($userId, $tripId, $accommodation);

        if ($accommodation !== null) {
            $this->notifyTripAccommodationAdded($tripId, $userId, $accommodation);
        }

        return ResponseFactory::json(['message' => 'accommodation_updated'], 200, $response);
    }

    public function createTripAccommodation(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $accommodation = $this->travelService->createAccommodation($user, $args['id'], $this->parsedBody($request));
            return ResponseFactory::json(['data' => $accommodation], 201, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function updateTripAccommodation(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $accommodation = $this->travelService->updateAccommodation($user, $args['id'], $args['accId'], $this->parsedBody($request));
            return ResponseFactory::json(['data' => $accommodation], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function deleteTripAccommodation(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $this->travelService->deleteAccommodation($user, $args['id'], $args['accId']);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function deleteAccommodationGlobally(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $this->travelService->deleteAccommodationGlobally($user, $args['id']);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function eventDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = $args['id'];

        $event = $this->eventRepo->findById($id);
        if ($event === null) {
            $response->getBody()->write('<h1>Event nicht gefunden</h1><a href="/api/v2/admin/travel">Zurück</a>');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $participants = $this->eventRelationRepo->findByEvent($id);
        $participantCount = count($participants);
        $isStandaloneEvent = ($event['trip'] ?? null) === null;

        $participantRows = '';
        foreach ($participants as $p) {
            $pUserId = htmlspecialchars($p['userId']);
            $pName = htmlspecialchars($p['displayName']);
            $pEmail = htmlspecialchars($p['email']);
            $pCreatedAt = date('d.m.Y H:i', strtotime($p['createdAt']));
            $pRole = ($p['role'] ?? 'participant') === 'leader' ? 'leader' : 'participant';
            $roleCell = '<span style="color:#888;">–</span>';
            if ($isStandaloneEvent) {
                $roleCell = '<select onchange="changeParticipantRole(\'' . $pUserId . '\', this)" style="background:#1a1a2e;color:#fff;border:1px solid #0f3460;border-radius:6px;padding:0.3rem;">'
                    . '<option value="participant"' . ($pRole === 'participant' ? ' selected' : '') . '>Teilnehmer</option>'
                    . '<option value="leader"' . ($pRole === 'leader' ? ' selected' : '') . '>Veranstalter</option>'
                    . '</select>';
            }
            $participantRows .= <<<ROW
            <tr>
                <td>{$pName}</td>
                <td>{$pEmail}</td>
                <td>{$pCreatedAt}</td>
                <td>{$roleCell}</td>
                <td>
                    <button class="btn btn-sm btn-danger" onclick="removeParticipant('{$pUserId}', '{$pName}')">Entfernen</button>
                </td>
            </tr>
ROW;
        }

        // User options for add-participant dropdown
        $allUsers = $this->userRepo->findAll();
        $userOptions = '';
        foreach ($allUsers as $u) {
            $uid = htmlspecialchars($u['id']);
            $uname = htmlspecialchars($u['displayName']);
            $uemail = htmlspecialchars($u['email']);
            $userOptions .= "<option value=\"{$uid}\">{$uname} ({$uemail})</option>";
        }

        $eventName = htmlspecialchars($event['name']);
        $eventDesc = htmlspecialchars($event['description'] ?? '');
        [$eventStart, $eventEnd] = $this->formatPeriod($event);
        $eventTimezone = DateTimeValue::normalizeTimeZone(
            isset($event['timezone']) ? (string) $event['timezone'] : null,
        );
        $eventTrip = $event['trip'] ?? null;
        if ($eventTrip !== null) {
            $trip = $this->tripRepo->findById($eventTrip);
            $eventTrip = $trip ? '<a href="/api/v2/admin/travel/trips/' . htmlspecialchars($trip['id']) . '" style="color:#5865F2;text-decoration:none;">' . htmlspecialchars($trip['name']) . '</a>' : '–';
        } else {
            $eventTrip = 'Standalone-Event';
        }
        $eventOrganizer = htmlspecialchars($event['organizer'] ?? '–');
        $eventAddress = htmlspecialchars($event['address'] ?? '–');

        $extras = '';
        if (!empty($event['url'])) {
            $extras .= '<tr><td style="border:none;padding:0.3rem 0;color:#888;">URL</td><td style="border:none;padding:0.3rem 0;"><a href="' . htmlspecialchars($event['url']) . '" target="_blank" style="color:#5865F2;">' . htmlspecialchars($event['url']) . '</a></td></tr>';
        }
        if (!empty($event['latitude']) && !empty($event['longitude'])) {
            $extras .= '<tr><td style="border:none;padding:0.3rem 0;color:#888;">Koordinaten</td><td style="border:none;padding:0.3rem 0;">' . htmlspecialchars($event['latitude']) . ', ' . htmlspecialchars($event['longitude']) . '</td></tr>';
        }
        if (!empty($event['hastickets']) && $event['hastickets'] === '1') {
            $extras .= '<tr><td style="border:none;padding:0.3rem 0;color:#888;">Tickets</td><td style="border:none;padding:0.3rem 0;">Ja' .
                (!empty($event['ticket']) ? ' – ' . htmlspecialchars($event['ticket']) : '') .
                (!empty($event['ticketUrl']) ? ' – <a href="' . htmlspecialchars($event['ticketUrl']) . '" target="_blank" style="color:#5865F2;">Link</a>' : '') .
                '</td></tr>';
        }

        // JSON data for the edit button
        $editData = json_encode([
            'id' => $event['ID'],
            'name' => $event['name'],
            'description' => $event['description'] ?? '',
            'trip' => $event['trip'] ?? '',
            'allDay' => !empty($event['allDay']),
            'timezone' => $eventTimezone,
            'startDate' => $event['startDate'] ?? '',
            'endDate' => $event['endDate'] ?? '',
            'startAtLocal' => self::storedInstantForInput($event['startAt'] ?? null, $eventTimezone),
            'endAtLocal' => self::storedInstantForInput($event['endAt'] ?? null, $eventTimezone),
            'hastickets' => $event['hastickets'] ?? '0',
            'ticket' => $event['ticket'] ?? '',
            'ticketUrl' => $event['ticketUrl'] ?? '',
            'url' => $event['url'] ?? '',
            'image' => $this->isValidImageData($event['image'] ?? null) ? $event['image'] : '',
            'organizer' => $event['organizer'] ?? '',
            'address' => $event['address'] ?? '',
            'latitude' => $event['latitude'] ?? '',
            'longitude' => $event['longitude'] ?? '',
            'OSMID' => $event['OSMID'] ?? '',
            'citySlug' => $event['citySlug'] ?? '',
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        // Trip options for the edit form
        $allTrips = $this->tripRepo->findAll();
        $tripOptions = '<option value="">– Keine Reise (Standalone) –</option>';
        foreach ($allTrips as $t) {
            $tid = htmlspecialchars($t['id']);
            $tname = htmlspecialchars($t['name']);
            $tripOptions .= "<option value=\"{$tid}\">{$tname}</option>";
        }

        // Chat info
        $hasChat = false;
        $chatInfo = '';
        try {
            $travelChat = $this->travelChatRepo->findByEventId($id);
        } catch (\Throwable) {
            $travelChat = null;
        }
        if ($travelChat !== null) {
            $hasChat = true;
            try {
                $memberCount = $this->conversationRepo->countParticipants($travelChat['conversationId']);
            } catch (\Throwable) {
                $memberCount = '?';
            }
            $chatInfo = <<<HTML
            <div class="flex" style="gap:0.5rem;align-items:center;">
                <span>Gruppenchat aktiv ({$memberCount} Mitglieder)</span>
                <button class="btn btn-sm btn-danger" onclick="deleteEventChat()">Chat löschen</button>
            </div>
HTML;
        }
        $noChatTextStyle = $hasChat ? 'display:none;' : '';
        $createChatBtnStyle = $hasChat ? 'display:none;' : '';

        // Chat icon
        $chatIconSectionStyle = $hasChat ? '' : 'display:none;';
        $chatIconPreviewHtml = '';
        $removeChatIconBtnStyle = 'display:none;';
        if ($hasChat) {
            $chatImage = null;
            try {
                $conversation = $this->conversationRepo->findById($travelChat['conversationId']);
                if ($conversation !== null) {
                    $chatImage = $conversation['image'] ?? null;
                }
            } catch (\Throwable) {}
            if (!empty($chatImage)) {
                $chatIconPreviewHtml = '<img src="data:image/jpeg;base64,' . htmlspecialchars($chatImage) . '" style="width:100%;height:100%;object-fit:cover;">';
                $removeChatIconBtnStyle = '';
            }
        }

        // Banner image preview
        $eventImagePreview = '';
        if ($this->isValidImageData($event['image'] ?? null)) {
            $eventImagePreview = '<div class="card" style="margin-bottom:1rem;padding:0;overflow:hidden;"><img src="data:image/jpeg;base64,' . htmlspecialchars($event['image']) . '" alt="Banner-Bild" style="width:100%;aspect-ratio:3.5/1;object-fit:cover;display:block;"></div>';
        }

        $contentHtml = $this->renderTemplate('event_detail.php', [
            'eventId' => $id,
            'eventName' => $eventName,
            'eventDescription' => $eventDesc,
            'eventStart' => $eventStart,
            'eventEnd' => $eventEnd,
            'eventTrip' => $eventTrip,
            'eventOrganizer' => $eventOrganizer,
            'eventAddress' => $eventAddress,
            'eventDetailsExtras' => $extras,
            'eventImagePreview' => $eventImagePreview,
            'participantRows' => $participantRows,
            'participantCount' => $participantCount,
            'userOptions' => $userOptions,
            'tripOptions' => $tripOptions,
            'eventEditData' => $editData,
            'timezoneOptions' => $this->timezoneOptions($eventTimezone),
            'chatInfo' => $chatInfo,
            'noChatTextStyle' => $noChatTextStyle,
            'createChatBtnStyle' => $createChatBtnStyle,
            'chatIconSectionStyle' => $chatIconSectionStyle,
            'chatIconPreviewHtml' => $chatIconPreviewHtml,
            'removeChatIconBtnStyle' => $removeChatIconBtnStyle,
        ]);
        $html = $this->renderLayout("Event: {$eventName}", $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function addEventParticipant(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $this->parsedBody($request);

        $userId = trim((string) ($body['userId'] ?? ''));
        if ($userId === '') {
            return ResponseFactory::json(['error' => 'userId_required'], 400, $response);
        }

        try {
            $relationId = $this->travelService->addEventParticipant($user, $args['id'], $userId);
            return ResponseFactory::json(['data' => ['id' => $relationId]], 201, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function removeEventParticipant(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $this->travelService->removeEventParticipant($user, $args['id'], $args['userId']);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function setEventParticipantRole(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $this->parsedBody($request);
        $role = trim((string) ($body['role'] ?? ''));

        try {
            $this->travelService->setStandaloneEventParticipantRole($user, $args['id'], $args['userId'], $role);
            return ResponseFactory::json(['message' => 'role_updated'], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function convertEventTrip(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $this->parsedBody($request);

        $targetTripId = isset($body['trip']) && is_string($body['trip']) && trim($body['trip']) !== ''
            ? trim($body['trip']) : null;

        try {
            $event = $this->travelService->convertEvent($user, $args['id'], $targetTripId);
            return ResponseFactory::json(['data' => $event], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->travelErrorResponse($e, $response);
        }
    }

    public function recipes(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $allRecipes = $this->recipeRepo->listAll();

        $categoryLabels = [
            'vorspeisen' => 'Vorspeisen',
            'hauptgerichte' => 'Hauptgerichte',
            'desserts' => 'Desserts',
            'salate' => 'Salate',
            'suppen' => 'Suppen',
            'backen' => 'Backen',
            'fruehstueck' => 'Frühstück',
            'getraenke' => 'Getränke',
            'sonstiges' => 'Sonstiges',
        ];

        $rows = '';
        foreach ($allRecipes as $r) {
            $id = htmlspecialchars($r['id']);
            $title = htmlspecialchars($r['title']);
            $category = htmlspecialchars($categoryLabels[$r['category']] ?? $r['category']);
            $creator = htmlspecialchars($r['creatorDisplayName'] ?? 'Unbekannt');
            $avgRating = $r['avg_rating'] !== null ? $r['avg_rating'] : '–';
            $ratingCount = (int) ($r['rating_count'] ?? 0);
            $ratingDisplay = $avgRating !== '–' ? "{$avgRating} ({$ratingCount})" : '–';
            $statusBadge = ($r['isDraft'] ?? 0) == 1
                ? '<span class="badge" style="background:#f59e0b;color:#000">Entwurf</span>'
                : '<span class="badge" style="background:#22c55e;color:#000">Veröffentlicht</span>';
            $createdAt = date('d.m.Y H:i', strtotime($r['createdAt']));
            $rows .= <<<ROW
            <tr>
                <td>{$title}</td>
                <td>{$category}</td>
                <td>{$creator}</td>
                <td>{$ratingDisplay}</td>
                <td>{$statusBadge}</td>
                <td>{$createdAt}</td>
                <td class="flex" style="gap:0.4rem;">
                    <button class="btn btn-sm btn-primary" onclick="editRecipePlaceholder('{$id}', '{$title}')">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deleteRecipe('{$id}', '{$title}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="7" style="text-align:center;color:#666;padding:2rem;">Keine Rezepte vorhanden</td></tr>';
        }

        $contentHtml = $this->renderTemplate('recipes.php', ['rows' => $rows]);
        $html = $this->renderLayout('Rezepte', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function deleteRecipe(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $id = $args['id'];

        $recipe = $this->recipeRepo->findById($id);
        if ($recipe === null) {
            return ResponseFactory::json(['error' => 'recipe_not_found'], 404, $response);
        }

        $this->recipeRepo->delete($id);
        return ResponseFactory::noContent($response);
    }

    public function announcements(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $announcements = $this->announcementService->listAllForAdmin();

        $rows = '';
        foreach ($announcements as $announcement) {
            $id = htmlspecialchars((string) $announcement['id'], ENT_QUOTES);
            $title = htmlspecialchars((string) $announcement['title'], ENT_QUOTES);
            $text = htmlspecialchars((string) $announcement['text'], ENT_QUOTES);
            $severity = (string) $announcement['severity'];
            [$severityLabel, $severityClass] = match ($severity) {
                'critical' => ['Kritisch', 'badge badge-danger'],
                'warning' => ['Hinweis', 'badge badge-warning'],
                default => ['Info', 'badge'],
            };
            $state = (string) ($announcement['state'] ?? 'inactive');
            [$stateLabel, $stateClass] = match ($state) {
                'active' => ['Aktiv', 'badge badge-success'],
                'scheduled' => ['Geplant', 'badge badge-admin'],
                'expired' => ['Abgelaufen', 'badge'],
                default => ['Inaktiv', 'badge'],
            };
            $validity = self::announcementValidityLabel($announcement);
            $link = $announcement['linkUrl'] ?? null;
            $linkCell = is_string($link) && $link !== ''
                ? htmlspecialchars($link, ENT_QUOTES)
                : '–';
            $updatedAt = self::adminDateTime($announcement['updatedAt'] ?? null);

            $rows .= <<<ROW
            <tr>
                <td>{$title}</td>
                <td style="max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$text}">{$text}</td>
                <td><span class="{$severityClass}">{$severityLabel}</span></td>
                <td>{$validity}</td>
                <td style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$linkCell}">{$linkCell}</td>
                <td><span class="{$stateClass}">{$stateLabel}</span></td>
                <td>{$updatedAt}</td>
                <td class="flex" style="gap:0.4rem;">
                    <button class="btn btn-sm btn-primary" onclick="editAnnouncement('{$id}')">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deleteAnnouncement('{$id}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        $announcementsJson = json_encode(
            $announcements,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '[]';

        $contentHtml = $this->renderTemplate('announcements.php', [
            'rows' => $rows,
            'announcementsJson' => $announcementsJson,
        ]);
        $html = $this->renderLayout('Ankündigungen', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function adminAnnouncementsJson(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        return ResponseFactory::json(
            ['data' => $this->announcementService->listAllForAdmin()],
            200,
            $response,
        );
    }

    public function createAnnouncement(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        try {
            $announcement = $this->announcementService->create(
                $this->parsedBody($request),
                $user->id,
            );
        } catch (InvalidArgumentException $e) {
            return $this->announcementErrorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $announcement], 201, $response);
    }

    public function updateAnnouncement(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $this->requireUser($request);

        try {
            $announcement = $this->announcementService->update(
                (string) $args['id'],
                $this->parsedBody($request),
            );
        } catch (InvalidArgumentException $e) {
            return $this->announcementErrorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $announcement], 200, $response);
    }

    public function deleteAnnouncement(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $this->requireUser($request);

        if (!$this->announcementService->delete((string) $args['id'])) {
            return ResponseFactory::json(['error' => 'announcement_not_found'], 404, $response);
        }

        return ResponseFactory::noContent($response);
    }

    private function announcementErrorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'announcement_not_found' => 404,
            'title_required',
            'title_too_long',
            'text_required',
            'text_too_long',
            'invalid_severity',
            'invalid_link_url',
            'link_url_too_long',
            'link_label_too_long',
            'invalid_is_active',
            'invalid_valid_from',
            'invalid_valid_until',
            'invalid_validity_window',
            'no_fields_to_update' => 400,
            default => 500,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }

    /** @param array<string, mixed> $announcement */
    private static function announcementValidityLabel(array $announcement): string
    {
        $from = self::adminDateTime($announcement['validFrom'] ?? null);
        $until = self::adminDateTime($announcement['validUntil'] ?? null);

        if ($from === '–' && $until === '–') {
            return 'Immer';
        }
        if ($from === '–') {
            return 'bis ' . $until;
        }
        if ($until === '–') {
            return 'ab ' . $from;
        }

        return $from . ' – ' . $until;
    }

    private static function adminDateTime(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '–';
        }

        try {
            $instant = new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return '–';
        }

        return $instant
            ->setTimezone(DateTimeValue::assertTimeZone(DateTimeValue::DEFAULT_TIMEZONE))
            ->format('d.m.Y H:i');
    }

    public function polls(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        $typeLabels = ['form' => 'Formular', 'appointment' => 'Terminfindung', 'vote' => 'Abstimmung'];

        $stmt = $this->pdo->query(
            'SELECT p.*, u.displayName AS creatorDisplayName,
                    (SELECT COUNT(*) FROM PollInvite i WHERE i.pollId = p.id) AS inviteCount,
                    (SELECT COUNT(*) FROM PollResponse r WHERE r.pollId = p.id) AS responseCount,
                    (SELECT COUNT(DISTINCT v.participantHash) FROM PollVote v WHERE v.pollId = p.id) AS voterCount
             FROM Poll p
             JOIN User u ON u.id = p.creatorId
             ORDER BY p.createdAt DESC
             LIMIT 500'
        );
        $polls = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = '';
        foreach ($polls as $p) {
            $id = htmlspecialchars((string) $p['id']);
            $title = htmlspecialchars((string) $p['title']);
            $type = htmlspecialchars($typeLabels[$p['type']] ?? (string) $p['type']);
            $creator = htmlspecialchars((string) ($p['creatorDisplayName'] ?? 'Unbekannt'));
            $statusBadge = $p['status'] === 'open'
                ? '<span class="badge badge-success">offen</span>'
                : '<span class="badge" style="background:#6b7280;color:#fff">geschlossen</span>';
            $participation = (int) $p['responseCount'] . ' Antworten / ' . (int) $p['voterCount'] . ' Stimmen';
            $createdAt = date('d.m.Y H:i', strtotime((string) $p['createdAt']));
            $rows .= <<<ROW
            <tr>
                <td style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$id}">{$title}</td>
                <td>{$type}</td>
                <td>{$creator}</td>
                <td>{$participation}</td>
                <td>{$statusBadge}</td>
                <td>{$createdAt}</td>
                <td class="flex" style="gap:0.4rem;">
                    <a class="btn btn-sm btn-primary" href="/api/v2/admin/polls/{$id}">Details</a>
                    <button class="btn btn-sm btn-danger" onclick="deletePoll('{$id}', '{$title}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="7" style="text-align:center;color:#666;padding:2rem;">Keine Umfragen vorhanden</td></tr>';
        }

        $contentHtml = $this->renderTemplate('polls.php', ['rows' => $rows]);
        $html = $this->renderLayout('Umfragen', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function adminPollsJson(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        $stmt = $this->pdo->query(
            'SELECT p.id, p.type, p.title, p.status, p.accessMode, p.closesAt, p.createdAt,
                    u.displayName AS creatorDisplayName
             FROM Poll p
             JOIN User u ON u.id = p.creatorId
             ORDER BY p.createdAt DESC
             LIMIT 500'
        );

        $data = array_map(static fn(array $p) => [
            'id' => $p['id'],
            'type' => $p['type'],
            'title' => $p['title'],
            'status' => $p['status'],
            'accessMode' => $p['accessMode'],
            'closesAt' => $p['closesAt'],
            'creatorDisplayName' => $p['creatorDisplayName'],
            'createdAt' => $p['createdAt'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    public function pollDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = $args['id'];

        $stmt = $this->pdo->prepare(
            'SELECT p.*, u.displayName AS creatorDisplayName
             FROM Poll p JOIN User u ON u.id = p.creatorId
             WHERE p.id = ?'
        );
        $stmt->execute([$id]);
        $poll = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($poll === false) {
            $response->getBody()->write('Umfrage nicht gefunden');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $questionStmt = $this->pdo->prepare('SELECT * FROM PollQuestion WHERE pollId = ? ORDER BY position ASC');
        $questionStmt->execute([$id]);
        $questions = $questionStmt->fetchAll(PDO::FETCH_ASSOC);

        $optionStmt = $this->pdo->prepare('SELECT * FROM PollOption WHERE pollId = ? ORDER BY position ASC');
        $optionStmt->execute([$id]);
        $options = $optionStmt->fetchAll(PDO::FETCH_ASSOC);

        $inviteStmt = $this->pdo->prepare(
            'SELECT i.*, u.displayName AS userDisplayName FROM PollInvite i
             JOIN User u ON u.id = i.userId WHERE i.pollId = ? ORDER BY i.createdAt ASC'
        );
        $inviteStmt->execute([$id]);
        $invites = $inviteStmt->fetchAll(PDO::FETCH_ASSOC);

        $responseStmt = $this->pdo->prepare(
            'SELECT r.*, u.displayName AS userDisplayName FROM PollResponse r
             JOIN User u ON u.id = r.userId WHERE r.pollId = ? ORDER BY r.createdAt ASC'
        );
        $responseStmt->execute([$id]);
        $responses = $responseStmt->fetchAll(PDO::FETCH_ASSOC);

        $voteStmt = $this->pdo->prepare(
            'SELECT optionId, COUNT(*) AS votes FROM PollVote WHERE pollId = ? GROUP BY optionId'
        );
        $voteStmt->execute([$id]);
        $voteCounts = [];
        foreach ($voteStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $voteCounts[$row['optionId']] = (int) $row['votes'];
        }

        $availStmt = $this->pdo->prepare('SELECT COUNT(*) FROM PollAvailabilityVote WHERE pollId = ?');
        $availStmt->execute([$id]);
        $availabilityCount = (int) $availStmt->fetchColumn();

        $questionRows = '';
        foreach ($questions as $q) {
            $questionRows .= '<tr><td>' . htmlspecialchars((string) $q['type']) . '</td>'
                . '<td>' . htmlspecialchars((string) $q['title']) . '</td>'
                . '<td>' . ((int) $q['isRequired'] === 1 ? 'ja' : 'nein') . '</td></tr>';
        }
        if ($questionRows === '') {
            $questionRows = '<tr><td colspan="3" style="color:#666;">Keine Fragen</td></tr>';
        }

        $optionRows = '';
        foreach ($options as $o) {
            $label = $o['label'] !== null && $o['label'] !== '' ? htmlspecialchars((string) $o['label']) : '—';
            $time = '';
            if ((int) $o['allDay'] === 1) {
                $time = htmlspecialchars((string) $o['startDate'] . ' – ' . (string) $o['endDate']);
            } elseif ($o['startAt'] !== null) {
                $time = htmlspecialchars((string) $o['startAt'] . ' – ' . (string) ($o['endAt'] ?? ''));
            }
            $counter = (int) $o['isCounterProposal'] === 1 ? 'Gegenvorschlag' : '';
            $votes = isset($voteCounts[$o['id']]) ? (string) $voteCounts[$o['id']] : '0';
            $optionRows .= '<tr><td>' . $label . '</td><td>' . $time . '</td>'
                . '<td>' . $counter . '</td><td>' . $votes . '</td></tr>';
        }
        if ($optionRows === '') {
            $optionRows = '<tr><td colspan="4" style="color:#666;">Keine Optionen</td></tr>';
        }

        $inviteRows = '';
        foreach ($invites as $i) {
            $inviteRows .= '<tr><td>' . htmlspecialchars((string) ($i['userDisplayName'] ?? $i['userId'])) . '</td></tr>';
        }
        if ($inviteRows === '') {
            $inviteRows = '<tr><td style="color:#666;">Keine Einladungen</td></tr>';
        }

        $responseRows = '';
        foreach ($responses as $r) {
            $responseRows .= '<tr><td>' . htmlspecialchars((string) ($r['userDisplayName'] ?? $r['userId'])) . '</td>'
                . '<td>' . htmlspecialchars(date('d.m.Y H:i', strtotime((string) $r['createdAt']))) . '</td></tr>';
        }
        if ($responseRows === '') {
            $responseRows = '<tr><td colspan="2" style="color:#666;">Keine Antworten</td></tr>';
        }

        $statusBadge = $poll['status'] === 'open'
            ? '<span class="badge badge-success">offen</span>'
            : '<span class="badge" style="background:#6b7280;color:#fff">geschlossen</span>';
        $closeButton = $poll['status'] === 'open'
            ? '<button class="btn btn-primary" onclick="closePoll(\'' . htmlspecialchars((string) $poll['id']) . '\')">Jetzt schließen</button>'
            : '';

        $contentHtml = $this->renderTemplate('poll_detail.php', [
            'pollId' => htmlspecialchars((string) $poll['id']),
            'pollTitle' => htmlspecialchars((string) $poll['title']),
            'pollType' => htmlspecialchars((string) $poll['type']),
            'creatorName' => htmlspecialchars((string) ($poll['creatorDisplayName'] ?? 'Unbekannt')),
            'statusBadge' => $statusBadge,
            'closeButton' => $closeButton,
            'description' => htmlspecialchars((string) ($poll['description'] ?? '')),
            'questionRows' => $questionRows,
            'optionRows' => $optionRows,
            'inviteRows' => $inviteRows,
            'responseRows' => $responseRows,
            'availabilityCount' => (string) $availabilityCount,
        ]);
        $html = $this->renderLayout('Umfrage-Details', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function closePoll(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);

        $stmt = $this->pdo->prepare("UPDATE Poll SET status = 'closed', updatedAt = NOW(3) WHERE id = ? AND status = 'open'");
        $stmt->execute([$args['id']]);

        return ResponseFactory::json(['ok' => true], 200, $response);
    }

    public function deletePoll(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);

        $stmt = $this->pdo->prepare('DELETE FROM Poll WHERE id = ?');
        $stmt->execute([$args['id']]);

        return ResponseFactory::noContent($response);
    }

    public function forums(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $result = $this->forumRepo->list(1, 99999);
        $allForums = $result['data'];
        $forumIds = array_column($allForums, 'id');
        $memberCounts = $this->forumMemberRepo->countByForums($forumIds);
        $tripLinked = $this->forumRepo->findTripLinkedForumIds($forumIds);

        $rows = '';
        foreach ($allForums as $f) {
            $createdAt = date('d.m.Y H:i', strtotime($f['createdAt']));
            $memberCount = $memberCounts[$f['id']] ?? 0;
            $id = htmlspecialchars((string) $f['id'], ENT_QUOTES);
            $name = htmlspecialchars((string) $f['name'], ENT_QUOTES);
            $description = htmlspecialchars((string) ($f['description'] ?? ''), ENT_QUOTES);
            $isTrip = !empty($tripLinked[$f['id']]);
            $tripBadge = $isTrip ? ' <span class="badge badge-admin">Reise</span>' : '';
            $imageHtml = !empty($f['image'])
                ? '<img src="' . htmlspecialchars($this->formatAvatarSrc((string) $f['image']), ENT_QUOTES) . '" alt="" style="width:28px;height:28px;border-radius:6px;object-fit:cover;vertical-align:middle;margin-right:0.5rem;">'
                : '';

            $rows .= <<<ROW
            <tr>
                <td>
                    {$imageHtml}<a href="/api/v2/admin/forums/{$id}" style="color:#fff;text-decoration:none;font-weight:600;">{$name}</a>{$tripBadge}
                </td>
                <td style="max-width:360px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$description}">{$description}</td>
                <td>{$memberCount}</td>
                <td>{$createdAt}</td>
                <td class="flex" style="gap:0.4rem;">
                    <a href="/api/v2/admin/forums/{$id}" class="btn btn-sm btn-primary">Verwalten</a>
                    <button class="btn btn-sm btn-danger" data-id="{$id}" data-name="{$name}" onclick="deleteForum(this)">Löschen</button>
                </td>
            </tr>
ROW;
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="5" style="color:#888;text-align:center;">Noch keine Foren vorhanden.</td></tr>';
        }

        $contentHtml = $this->renderTemplate('forums.php', ['rows' => $rows]);
        $html = $this->renderLayout('Foren', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function forumDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $id = (string) $args['id'];

        try {
            $detail = $this->forumService->getForumAdminDetail($id);
        } catch (\RuntimeException) {
            $response->getBody()->write('Forum nicht gefunden');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $memberRows = '';
        $memberUserIds = [];
        foreach ($detail['members'] as $m) {
            $memberUserIds[] = (string) $m['userId'];
            $mUserId = htmlspecialchars((string) $m['userId'], ENT_QUOTES);
            $mDisplayName = htmlspecialchars((string) ($m['displayName'] ?? 'Unbekannt'), ENT_QUOTES);
            $mEmail = htmlspecialchars((string) ($m['email'] ?? ''), ENT_QUOTES);
            $mCreatedAt = date('d.m.Y H:i', strtotime((string) $m['createdAt']));
            $initial = htmlspecialchars(mb_strtoupper(mb_substr((string) ($m['displayName'] ?? '?'), 0, 1)), ENT_QUOTES);
            $avatarHtml = !empty($m['image'])
                ? '<img src="' . htmlspecialchars($this->formatAvatarSrc((string) $m['image']), ENT_QUOTES) . '" alt="" style="width:28px;height:28px;border-radius:50%;object-fit:cover;vertical-align:middle;margin-right:0.5rem;">'
                : '<span style="display:inline-block;width:28px;height:28px;border-radius:50%;background:#5865F2;text-align:center;line-height:28px;font-size:0.8rem;margin-right:0.5rem;">' . $initial . '</span>';

            $memberRows .= <<<ROW
            <tr>
                <td>
                    {$avatarHtml}<a href="/api/v2/admin/users/{$mUserId}" style="color:#fff;text-decoration:none;font-weight:500;">{$mDisplayName}</a>
                </td>
                <td style="color:#aaa;">{$mEmail}</td>
                <td>{$mCreatedAt}</td>
                <td>
                    <button class="btn btn-sm btn-danger" data-user-id="{$mUserId}" data-name="{$mDisplayName}" onclick="removeMember(this)">Entfernen</button>
                </td>
            </tr>
ROW;
        }

        if ($memberRows === '') {
            $memberRows = '<tr><td colspan="4" style="color:#888;text-align:center;">Noch keine Mitglieder in diesem Forum.</td></tr>';
        }

        $linkedTripHtml = '';
        if ($detail['linkedTrip'] !== null) {
            $tripId = htmlspecialchars((string) $detail['linkedTrip']['id'], ENT_QUOTES);
            $tripName = htmlspecialchars((string) $detail['linkedTrip']['name'], ENT_QUOTES);
            $linkedTripHtml = ' · Verknüpfte Reise: <a href="/api/v2/admin/travel/trips/' . $tripId . '" style="color:#5865F2;">' . $tripName . '</a>';
        }

        $imageBase64 = (string) ($detail['image'] ?? '');
        $imagePreviewStyle = $imageBase64 !== '' ? 'display:block;' : 'display:none;';
        $removeImageStyle = $imageBase64 !== '' ? 'display:inline-flex;' : 'display:none;';
        $imagePreviewSrc = $imageBase64 !== '' ? htmlspecialchars($this->formatAvatarSrc($imageBase64), ENT_QUOTES) : '';

        $postStmt = $this->pdo->prepare(
            'SELECT p.id, p.type, p.content, p.isDraft, p.keepForever, p.createdAt, u.displayName AS userDisplayName'
            . ' FROM FeedPosts p'
            . ' LEFT JOIN User u ON u.id = p.userId'
            . ' WHERE p.forumId = ?'
            . ' ORDER BY p.keepForever DESC, p.createdAt DESC'
            . ' LIMIT 50'
        );
        $postStmt->execute([$id]);
        $postRows = '';
        foreach ($postStmt->fetchAll(\PDO::FETCH_ASSOC) as $p) {
            $pId = htmlspecialchars((string) $p['id'], ENT_QUOTES);
            $pAuthor = htmlspecialchars((string) ($p['userDisplayName'] ?? 'Unbekannt'), ENT_QUOTES);
            $pType = htmlspecialchars((string) $p['type'], ENT_QUOTES);
            $pContent = json_decode((string) ($p['content'] ?? '{}'), true);
            $pPreviewRaw = is_array($pContent)
                ? trim((string) ($pContent['title'] ?? $pContent['text'] ?? ''))
                : '';
            if (mb_strlen($pPreviewRaw) > 80) {
                $pPreviewRaw = mb_substr($pPreviewRaw, 0, 77) . '…';
            }
            $pPreview = $pPreviewRaw !== '' ? htmlspecialchars($pPreviewRaw, ENT_QUOTES) : '<span style="color:#888;">(' . $pType . ')</span>';
            $pCreated = date('d.m.Y H:i', strtotime((string) $p['createdAt']));
            $keepForever = !empty($p['keepForever']);
            $isDraft = !empty($p['isDraft']);
            $statusBadge = $keepForever
                ? '<span class="badge badge-success">Dauerhaft</span>'
                : '<span class="badge" style="background:#333;color:#ccc;">3 Jahre</span>';
            if ($isDraft) {
                $statusBadge .= ' <span class="badge" style="background:#554422;color:#fbbf24;">Entwurf</span>';
            }
            $btnLabel = $keepForever ? 'Schutz aufheben' : 'Dauerhaft behalten';
            $btnClass = $keepForever ? 'btn btn-sm' : 'btn btn-sm btn-primary';
            $nextState = $keepForever ? '0' : '1';

            $postRows .= <<<ROW
            <tr>
                <td>{$pPreview}</td>
                <td style="color:#aaa;">{$pAuthor}</td>
                <td>{$pCreated}</td>
                <td>{$statusBadge}</td>
                <td>
                    <button type="button" class="{$btnClass}" data-post-id="{$pId}" data-keep="{$nextState}" onclick="togglePostRetention(this)">{$btnLabel}</button>
                </td>
            </tr>
ROW;
        }
        if ($postRows === '') {
            $postRows = '<tr><td colspan="5" style="color:#888;text-align:center;">Noch keine Beiträge in diesem Forum.</td></tr>';
        }

        $contentHtml = $this->renderTemplate('forum_detail.php', [
            'forumId' => htmlspecialchars((string) $detail['id'], ENT_QUOTES),
            'forumName' => htmlspecialchars((string) $detail['name'], ENT_QUOTES),
            'forumNameJson' => json_encode((string) $detail['name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '""',
            'forumDescription' => htmlspecialchars((string) ($detail['description'] ?? ''), ENT_QUOTES),
            'memberCount' => (string) $detail['memberCount'],
            'forumTypeLabel' => $detail['isTripLinked'] ? 'Reise-Forum' : 'Standard',
            'createdAt' => date('d.m.Y H:i', strtotime((string) $detail['createdAt'])),
            'linkedTripHtml' => $linkedTripHtml,
            'imagePreviewSrc' => $imagePreviewSrc,
            'imagePreviewStyle' => $imagePreviewStyle,
            'removeImageStyle' => $removeImageStyle,
            'memberRows' => $memberRows,
            'memberUserIdsJson' => json_encode($memberUserIds, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]',
            'postRows' => $postRows,
        ]);

        $html = $this->renderLayout('Forum: ' . (string) $detail['name'], $contentHtml, $user->email);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private function formatAvatarSrc(string $image): string
    {
        if (str_starts_with($image, 'http://') || str_starts_with($image, 'https://') || str_starts_with($image, 'data:')) {
            return $image;
        }
        $mime = match (true) {
            str_starts_with($image, 'iVBOR') => 'image/png',
            str_starts_with($image, 'UklGR') => 'image/webp',
            default => 'image/jpeg',
        };
        return 'data:' . $mime . ';base64,' . $image;
    }

    public function adminForumsJson(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $result = $this->forumRepo->list(1, 99999);
        $forumIds = array_column($result['data'], 'id');
        $memberCounts = $this->forumMemberRepo->countByForums($forumIds);
        $tripLinked = $this->forumRepo->findTripLinkedForumIds($forumIds);

        $data = array_map(fn(array $f) => [
            'id' => $f['id'],
            'name' => $f['name'],
            'description' => $f['description'],
            'image' => $f['image'] ?? null,
            'memberCount' => $memberCounts[$f['id']] ?? 0,
            'isTripLinked' => $tripLinked[$f['id']] ?? false,
            'createdAt' => $f['createdAt'],
            'updatedAt' => $f['updatedAt'] ?? null,
        ], $result['data']);

        return ResponseFactory::json(['data' => $data], 200, $response);
    }

    public function createForum(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $name = trim((string) ($body['name'] ?? ''));
        $description = isset($body['description']) && is_string($body['description'])
            ? trim($body['description']) : null;
        $image = isset($body['image']) && is_string($body['image'])
            ? $body['image'] : null;

        try {
            $forum = $this->forumService->createForum($name, $description, $image);
            return ResponseFactory::json(['data' => $forum], 201, $response);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return $this->forumErrorResponse($e->getMessage(), $response);
        }
    }

    public function updateForum(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $id = (string) $args['id'];
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $data = [];
        if (array_key_exists('name', $body)) {
            $data['name'] = trim((string) ($body['name'] ?? ''));
        }
        if (array_key_exists('description', $body)) {
            $data['description'] = is_string($body['description'])
                ? trim($body['description']) : null;
        }
        if (array_key_exists('image', $body)) {
            $data['image'] = is_string($body['image']) ? $body['image'] : null;
        }

        if ($data === []) {
            return ResponseFactory::json(['error' => 'no_fields_to_update'], 400, $response);
        }

        try {
            $updated = $this->forumService->updateForum($id, $data);
            return ResponseFactory::json(['data' => $updated], 200, $response);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return $this->forumErrorResponse($e->getMessage(), $response);
        }
    }

    public function deleteForum(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $id = (string) $args['id'];

        try {
            $this->forumService->deleteForum($id);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->forumErrorResponse($e->getMessage(), $response);
        }
    }

    public function addForumMember(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $forumId = (string) $args['id'];
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $userId = trim((string) ($body['userId'] ?? ''));
        if ($userId === '') {
            return ResponseFactory::json(['error' => 'userId_required'], 400, $response);
        }

        try {
            $member = $this->forumService->addMemberByAdmin($forumId, $userId);
            return ResponseFactory::json(['data' => $member], 201, $response);
        } catch (\RuntimeException $e) {
            return $this->forumErrorResponse($e->getMessage(), $response);
        }
    }

    public function removeForumMember(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $forumId = (string) $args['id'];
        $targetUserId = (string) $args['userId'];

        try {
            $this->forumService->removeMemberByAdmin($forumId, $targetUserId);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            return $this->forumErrorResponse($e->getMessage(), $response);
        }
    }

    public function updateForumPostRetention(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $forumId = (string) $args['id'];
        $postId = (string) $args['postId'];
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        if (!array_key_exists('keepForever', $body) || !is_bool($body['keepForever'])) {
            return ResponseFactory::json(['error' => 'keepForever_required'], 400, $response);
        }

        try {
            $post = $this->forumService->setPostKeepForever($forumId, $postId, $body['keepForever'], $user->id);
            return ResponseFactory::json(['data' => $post], 200, $response);
        } catch (\RuntimeException $e) {
            return $this->forumErrorResponse($e->getMessage(), $response);
        }
    }

    private function forumErrorResponse(string $message, ResponseInterface $response): ResponseInterface
    {
        $map = [
            'name_required' => 400,
            'forum_not_found' => 404,
            'post_not_found' => 404,
            'user_not_found' => 404,
            'already_member' => 409,
            'not_member' => 404,
            'invalid_image' => 400,
            'invalid_image_encoding' => 400,
            'image_too_large' => 400,
            'invalid_image_format' => 400,
            'unsupported_image_format' => 400,
            'image_dimensions_too_large' => 400,
        ];
        $status = $map[$message] ?? 500;
        $code = isset($map[$message]) ? $message : 'internal_error';
        return ResponseFactory::json(['error' => $code], $status, $response);
    }

    public function arcade(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $games = $this->arcadeGameService->listAllForAdmin();

        $rows = '';
        foreach ($games as $game) {
            $id = htmlspecialchars((string) $game['id'], ENT_QUOTES);
            $slug = htmlspecialchars((string) $game['slug'], ENT_QUOTES);
            $title = htmlspecialchars((string) $game['title'], ENT_QUOTES);
            $description = htmlspecialchars((string) ($game['description'] ?? ''), ENT_QUOTES);
            $thumbnail = $game['thumbnailUrl'] !== null && $game['thumbnailUrl'] !== ''
                ? htmlspecialchars((string) $game['thumbnailUrl'], ENT_QUOTES)
                : '–';
            $direction = $game['scoreDirection'] === 'asc'
                ? 'asc (kleiner ist besser)'
                : 'desc (größer ist besser)';
            $mode = ($game['scoringMode'] ?? 'all_time') === 'daily'
                ? 'daily'
                : 'all_time';
            $launchMode = ($game['launchMode'] ?? 'web') === 'flutter'
                ? 'flutter'
                : 'web';
            $launchLabel = $launchMode === 'flutter'
                ? 'flutter (' . htmlspecialchars((string) ($game['flutterRoute'] ?? ''), ENT_QUOTES) . ')'
                : 'web';
            $status = $game['isActive']
                ? '<span class="badge badge-admin">Aktiv</span>'
                : '<span class="badge">Inaktiv</span>';
            $sortOrder = (int) $game['sortOrder'];
            $createdAt = $game['createdAt'] !== null
                ? htmlspecialchars((string) $game['createdAt'], ENT_QUOTES)
                : '–';
            $playUrl = htmlspecialchars((string) $game['playUrl'], ENT_QUOTES);

            $rows .= <<<ROW
            <tr>
                <td>{$title}</td>
                <td><code>{$slug}</code></td>
                <td style="max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$description}">{$description}</td>
                <td style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$thumbnail}">{$thumbnail}</td>
                <td>{$direction}</td>
                <td>{$mode}</td>
                <td>{$launchLabel}</td>
                <td>{$status}</td>
                <td>{$sortOrder}</td>
                <td style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="{$playUrl}">{$playUrl}</td>
                <td>{$createdAt}</td>
                <td class="flex" style="gap:0.4rem;">
                    <button class="btn btn-sm btn-primary" onclick="editArcadeGame('{$id}')">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deleteArcadeGame('{$id}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        $gamesJson = json_encode(
            $games,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '[]';

        $contentHtml = $this->renderTemplate('arcade.php', [
            'rows' => $rows,
            'gamesJson' => $gamesJson,
        ]);
        $html = $this->renderLayout('Arcade-Spiele', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function adminArcadeJson(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        return ResponseFactory::json(
            ['data' => $this->arcadeGameService->listAllForAdmin()],
            200,
            $response,
        );
    }

    public function createArcadeGame(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        try {
            $game = $this->arcadeGameService->create($this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->arcadeErrorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $game], 201, $response);
    }

    /** @param array<string, string> $args */
    public function updateArcadeGame(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $this->requireUser($request);

        try {
            $game = $this->arcadeGameService->update($args['id'], $this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->arcadeErrorResponse($e->getMessage(), $response);
        }

        return ResponseFactory::json(['data' => $game], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteArcadeGame(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $this->requireUser($request);

        if (!$this->arcadeGameService->delete($args['id'])) {
            return ResponseFactory::json(['error' => 'game_not_found'], 404, $response);
        }

        return ResponseFactory::noContent($response);
    }

    public function doomlings(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $status = $this->doomlingsPackService?->getAdminStatus() ?? [
            'meta' => [
                'packId' => '-',
                'edition' => '-',
                'label' => '-',
                'packHash' => '-',
                'cacheGeneration' => 1,
                'cacheInvalidatedAt' => '-',
                'updatedAt' => '-',
            ],
            'counts' => ['total' => 0, 'trait' => 0, 'age' => 0, 'catastrophe' => 0],
            'missingImagesCount' => 0,
            'totalImageBytes' => 0,
            'availableAssets' => [],
        ];
        $meta = $status['meta'];
        $counts = $status['counts'];

        $contentHtml = $this->renderTemplate('doomlings.php', [
            'cardCount' => (string) ($counts['total'] ?? 0),
            'traitCount' => (string) ($counts['trait'] ?? 0),
            'ageCount' => (string) ($counts['age'] ?? 0),
            'catastropheCount' => (string) ($counts['catastrophe'] ?? 0),
            'cacheGeneration' => (string) ($meta['cacheGeneration'] ?? 1),
            'packSizeMb' => number_format(((int) ($status['totalImageBytes'] ?? 0)) / (1024 * 1024), 2, ',', '.'),
            'missingCount' => (string) ($status['missingImagesCount'] ?? 0),
            'packId' => htmlspecialchars((string) ($meta['packId'] ?? '-'), ENT_QUOTES, 'UTF-8'),
            'edition' => htmlspecialchars((string) ($meta['edition'] ?? '-'), ENT_QUOTES, 'UTF-8'),
            'label' => htmlspecialchars((string) ($meta['label'] ?? '-'), ENT_QUOTES, 'UTF-8'),
            'packHash' => htmlspecialchars((string) ($meta['packHash'] ?: '(noch nicht synchronisiert)'), ENT_QUOTES, 'UTF-8'),
            'cacheInvalidatedAt' => htmlspecialchars((string) ($meta['cacheInvalidatedAt'] ?? '-'), ENT_QUOTES, 'UTF-8'),
            'updatedAt' => htmlspecialchars((string) ($meta['updatedAt'] ?? '-'), ENT_QUOTES, 'UTF-8'),
            'availableAssets' => $status['availableAssets'] !== []
                ? htmlspecialchars(implode(', ', (array) $status['availableAssets']), ENT_QUOTES, 'UTF-8')
                : 'Keine (Standard Beyond-Kartenrücken aktiv)',
        ]);

        $html = $this->renderLayout('Doomlings-Karten', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function doomlingsExportPack(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if ($this->doomlingsPackService === null) {
            return ResponseFactory::json(['error' => 'service_unavailable'], 503, $response);
        }

        try {
            $exported = $this->doomlingsPackService->exportZip();
        } catch (\InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 404, $response);
        }

        $bytes = file_get_contents($exported['path']);
        @unlink($exported['path']);
        if ($bytes === false) {
            return ResponseFactory::json(['error' => 'export_read_failed'], 500, $response);
        }

        $this->auditService->record($user, 'export', 'doomlings_pack', 'pack', $request);
        $response->getBody()->write($bytes);
        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $exported['filename'] . '"')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'no-store');
    }

    public function doomlingsImportPack(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if ($this->doomlingsPackService === null) {
            return ResponseFactory::json(['error' => 'service_unavailable'], 503, $response);
        }

        $files = $request->getUploadedFiles();
        $uploaded = $files['file'] ?? null;
        if (!$uploaded instanceof \Psr\Http\Message\UploadedFileInterface || $uploaded->getError() !== UPLOAD_ERR_OK) {
            return ResponseFactory::json(['error' => 'zip_file_missing'], 400, $response);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'doomlings_adm_');
        if ($tmp === false) {
            return ResponseFactory::json(['error' => 'import_temp_failed'], 500, $response);
        }

        try {
            $uploaded->moveTo($tmp);
            $result = $this->doomlingsPackService->importZip($tmp, $user->id);
        } catch (\InvalidArgumentException $e) {
            @unlink($tmp);
            return ResponseFactory::json(['error' => $e->getMessage()], 422, $response);
        } catch (\Throwable $e) {
            @unlink($tmp);
            return ResponseFactory::json(['error' => 'import_failed', 'detail' => $e->getMessage()], 500, $response);
        }

        @unlink($tmp);
        $this->auditService->record($user, 'import', 'doomlings_pack', 'pack', $request);
        return ResponseFactory::json(['data' => $result], 200, $response);
    }

    public function doomlingsInvalidateCache(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        if ($this->doomlingsPackService === null) {
            return ResponseFactory::json(['error' => 'service_unavailable'], 503, $response);
        }

        $meta = $this->doomlingsPackService->invalidateClientCaches($user->id);
        $this->auditService->record($user, 'invalidate_cache', 'doomlings_pack', 'cache', $request);
        return ResponseFactory::json(['data' => $meta], 200, $response);
    }

    public function licensePlates(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $q = $request->getQueryParams();
        $filterCountry = is_string($q['country'] ?? null) ? strtoupper(trim($q['country'])) : 'DE';
        $filterCategory = is_string($q['category'] ?? null) ? trim($q['category']) : '';
        $filterSearch = is_string($q['search'] ?? null) ? trim($q['search']) : '';
        $page = max(1, (int) ($q['page'] ?? 1));
        $limit = 50;

        $countries = $this->licensePlateAdminService->listCountries();
        $catalogResult = $this->licensePlateAdminService->listCatalog(
            $filterCountry !== '' ? $filterCountry : null,
            null,
            $filterCategory !== '' ? $filterCategory : null,
            $filterSearch !== '' ? $filterSearch : null,
            $page,
            $limit,
        );

        $countryRows = '';
        foreach ($countries as $c) {
            $code = htmlspecialchars((string) $c['code'], ENT_QUOTES);
            $name = htmlspecialchars((string) $c['name'], ENT_QUOTES);
            $badge = $c['isActive']
                ? '<span class="badge badge-admin">Aktiv</span>'
                : '<span class="badge">Inaktiv</span>';
            $totalPlates = (int) ($c['totalPlates'] ?? 0);
            $totalCatches = (int) ($c['totalCatches'] ?? 0);
            $sortOrder = (int) ($c['sortOrder'] ?? 0);
            $countryRows .= <<<ROW
            <tr>
                <td><code>{$code}</code></td>
                <td>{$name}</td>
                <td>{$totalPlates}</td>
                <td>{$totalCatches}</td>
                <td>{$sortOrder}</td>
                <td>{$badge}</td>
                <td class="flex" style="gap:0.4rem;">
                    <button class="btn btn-sm btn-primary" onclick="showCountryForm('{$code}')">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deleteCountry('{$code}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        $plateRows = '';
        foreach ($catalogResult['data'] as $p) {
            $id = htmlspecialchars((string) $p['id'], ENT_QUOTES);
            $countryCode = htmlspecialchars((string) $p['countryCode'], ENT_QUOTES);
            $code = htmlspecialchars((string) $p['code'], ENT_QUOTES);
            $regionName = htmlspecialchars((string) $p['regionName'], ENT_QUOTES);
            $originName = isset($p['originName']) && is_string($p['originName']) && $p['originName'] !== ''
                ? '<div style="color:#666;font-size:0.8rem;">ehem. ' . htmlspecialchars($p['originName'], ENT_QUOTES) . '</div>'
                : '';
            $subdivision = htmlspecialchars((string) $p['subdivision'], ENT_QUOTES);
            $category = htmlspecialchars((string) $p['category'], ENT_QUOTES);
            $catchCount = (int) ($p['catchCount'] ?? 0);
            $badge = $p['isActive']
                ? '<span class="badge badge-admin">Aktiv</span>'
                : '<span class="badge">Inaktiv</span>';
            $plateRows .= <<<ROW
            <tr>
                <td><code>{$countryCode}</code></td>
                <td><strong>{$code}</strong></td>
                <td>{$regionName}{$originName}</td>
                <td>{$subdivision}</td>
                <td>{$category}</td>
                <td>{$catchCount}</td>
                <td>{$badge}</td>
                <td class="flex" style="gap:0.4rem;">
                    <button class="btn btn-sm btn-primary" onclick="editPlate('{$id}')">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deletePlate('{$id}', '{$code}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        $totalPages = max(1, (int) $catalogResult['meta']['totalPages']);
        $baseQuery = http_build_query([
            'country' => $filterCountry,
            'category' => $filterCategory,
            'search' => $filterSearch,
        ]);
        $paginationLinks = '';
        if ($page > 1) {
            $paginationLinks .= '<a class="btn btn-sm" href="/api/v2/admin/license-plates?' . htmlspecialchars($baseQuery . '&page=' . ($page - 1), ENT_QUOTES) . '">← Zurück</a>';
        }
        if ($page < $totalPages) {
            $paginationLinks .= '<a class="btn btn-sm" href="/api/v2/admin/license-plates?' . htmlspecialchars($baseQuery . '&page=' . ($page + 1), ENT_QUOTES) . '">Weiter →</a>';
        }

        $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $contentHtml = $this->renderTemplate('license_plates.php', [
            'countryRows' => $countryRows,
            'plateRows' => $plateRows,
            'totalPlates' => (string) $catalogResult['meta']['total'],
            'filterCountry' => htmlspecialchars($filterCountry, ENT_QUOTES),
            'filterSearch' => htmlspecialchars($filterSearch, ENT_QUOTES),
            'selRegular' => $filterCategory === 'regular' ? 'selected' : '',
            'selAlt' => $filterCategory === 'altkennzeichen' ? 'selected' : '',
            'selSpecial' => $filterCategory === 'special' ? 'selected' : '',
            'page' => (string) $page,
            'totalPages' => (string) $totalPages,
            'paginationLinks' => $paginationLinks,
            'countriesJson' => json_encode($countries, $jsonFlags) ?: '[]',
            'platesJson' => json_encode($catalogResult['data'], $jsonFlags) ?: '[]',
        ]);
        $html = $this->renderLayout('Kennzeichensammler', $contentHtml, $user->email);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function createLicensePlateCountry(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $country = $this->licensePlateAdminService->createCountry($this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->licensePlateErrorResponse($e->getMessage(), $response);
        }
        $this->auditService->record($user, 'create', 'license_plate_country', (string) $country['code'], $request);
        return ResponseFactory::json(['data' => $country], 201, $response);
    }

    /** @param array<string, string> $args */
    public function updateLicensePlateCountry(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $country = $this->licensePlateAdminService->updateCountry($args['code'], $this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->licensePlateErrorResponse($e->getMessage(), $response);
        }
        $this->auditService->record($user, 'update', 'license_plate_country', strtoupper($args['code']), $request);
        return ResponseFactory::json(['data' => $country], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteLicensePlateCountry(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->licensePlateAdminService->deleteCountry($args['code'])) {
            return ResponseFactory::json(['error' => 'country_not_found'], 404, $response);
        }
        $this->auditService->record($user, 'delete', 'license_plate_country', strtoupper($args['code']), $request);
        return ResponseFactory::noContent($response);
    }

    public function createLicensePlate(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $plate = $this->licensePlateAdminService->createPlate($this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->licensePlateErrorResponse($e->getMessage(), $response);
        }
        $this->auditService->record($user, 'create', 'license_plate_catalog', (string) $plate['id'], $request);
        return ResponseFactory::json(['data' => $plate], 201, $response);
    }

    /** @param array<string, string> $args */
    public function updateLicensePlate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        try {
            $plate = $this->licensePlateAdminService->updatePlate($args['id'], $this->parsedBody($request));
        } catch (InvalidArgumentException $e) {
            return $this->licensePlateErrorResponse($e->getMessage(), $response);
        }
        $this->auditService->record($user, 'update', 'license_plate_catalog', $args['id'], $request);
        return ResponseFactory::json(['data' => $plate], 200, $response);
    }

    /** @param array<string, string> $args */
    public function deleteLicensePlate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        if (!$this->licensePlateAdminService->deletePlate($args['id'])) {
            return ResponseFactory::json(['error' => 'plate_not_found'], 404, $response);
        }
        $this->auditService->record($user, 'delete', 'license_plate_catalog', $args['id'], $request);
        return ResponseFactory::noContent($response);
    }

    private function licensePlateErrorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'country_not_found', 'plate_not_found', 'catch_not_found' => 404,
            'country_code_taken', 'plate_code_taken' => 409,
            'invalid_country_code',
            'invalid_country_name',
            'invalid_plate_code',
            'invalid_region_name',
            'invalid_subdivision',
            'invalid_category',
            'invalid_is_active',
            'invalid_sort_order',
            'no_fields_to_update' => 400,
            default => 500,
        };
        return ResponseFactory::json(['error' => $error], $status, $response);
    }

    private function arcadeErrorResponse(string $error, ResponseInterface $response): ResponseInterface
    {
        $status = match ($error) {
            'game_not_found' => 404,
            'slug_required',
            'invalid_slug',
            'slug_taken',
            'title_required',
            'title_too_long',
            'thumbnail_url_too_long',
            'invalid_score_direction',
            'invalid_scoring_mode',
            'invalid_launch_mode',
            'invalid_flutter_route',
            'invalid_is_active',
            'invalid_sort_order',
            'no_fields_to_update' => 400,
            default => 500,
        };

        return ResponseFactory::json(['error' => $error], $status, $response);
    }

    public function subscriptions(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $subscriptions = $this->subscriptionService->listAll();

        $rows = '';
        foreach ($subscriptions as $sub) {
            $start = date('d.m.Y', strtotime($sub['billingPeriodStart']));
            $end = date('d.m.Y', strtotime($sub['billingPeriodEnd']));
            $price = number_format($sub['basePrice'], 2, ',', '.') . ' €';
            $participantBadge = '<span class="badge badge-admin">' . $sub['participantCount'] . '</span>';
            $rows .= <<<ROW
            <tr>
                <td>{$sub['id']}</td>
                <td>{$sub['name']}</td>
                <td>{$start}</td>
                <td>{$end}</td>
                <td>{$price}</td>
                <td>{$participantBadge}</td>
                <td>
                    <a href="/api/v2/admin/subscriptions/{$sub['id']}" class="btn btn-sm">Details</a>
                    <button class="btn btn-sm" onclick="editSubscription('{$sub['id']}', '{$sub['name']}', '{$sub['billingPeriodStart']}', '{$sub['billingPeriodEnd']}', {$sub['basePrice']})">Bearbeiten</button>
                    <button class="btn btn-sm btn-danger" onclick="deleteSubscription('{$sub['id']}')">Löschen</button>
                </td>
            </tr>
ROW;
        }

        $contentHtml = $this->renderTemplate('subscriptions.php', ['rows' => $rows]);
        $html = $this->renderLayout('Abonnements', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function adminSubscriptionsJson(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $subscriptions = $this->subscriptionService->listAll();

        return ResponseFactory::json(['data' => $subscriptions], 200, $response);
    }

    public function createSubscription(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();

        $name = trim((string) ($body['name'] ?? ''));
        $billingPeriodStart = trim((string) ($body['billingPeriodStart'] ?? ''));
        $billingPeriodEnd = trim((string) ($body['billingPeriodEnd'] ?? ''));
        $basePrice = isset($body['basePrice']) ? (float) $body['basePrice'] : null;

        if ($name === '') {
            return ResponseFactory::json(['error' => 'name_required'], 400, $response);
        }
        if ($billingPeriodStart === '' || $billingPeriodEnd === '') {
            return ResponseFactory::json(['error' => 'billing_period_required'], 400, $response);
        }
        if ($basePrice === null || $basePrice < 0) {
            return ResponseFactory::json(['error' => 'invalid_base_price'], 400, $response);
        }

        try {
            $subscription = $this->subscriptionService->create([
                'name' => $name,
                'billingPeriodStart' => $billingPeriodStart,
                'billingPeriodEnd' => $billingPeriodEnd,
                'basePrice' => $basePrice,
            ]);
            return ResponseFactory::json(['data' => $subscription], 201, $response);
        } catch (\RuntimeException $e) {
            return ResponseFactory::json(['error' => 'creation_failed'], 500, $response);
        }
    }

    public function updateSubscription(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();

        $data = [];

        if (isset($body['name'])) {
            $name = trim((string) $body['name']);
            if ($name === '') {
                return ResponseFactory::json(['error' => 'name_required'], 400, $response);
            }
            $data['name'] = $name;
        }

        if (isset($body['billingPeriodStart'])) {
            $data['billingPeriodStart'] = trim((string) $body['billingPeriodStart']);
        }

        if (isset($body['billingPeriodEnd'])) {
            $data['billingPeriodEnd'] = trim((string) $body['billingPeriodEnd']);
        }

        if (isset($body['basePrice'])) {
            $basePrice = (float) $body['basePrice'];
            if ($basePrice < 0) {
                return ResponseFactory::json(['error' => 'invalid_base_price'], 400, $response);
            }
            $data['basePrice'] = $basePrice;
        }

        if ($data === []) {
            return ResponseFactory::json(['error' => 'no_fields_to_update'], 400, $response);
        }

        try {
            $subscription = $this->subscriptionService->update($args['id'], $data);
            return ResponseFactory::json(['data' => $subscription], 200, $response);
        } catch (\RuntimeException $e) {
            $code = $e->getMessage() === 'Subscription not found' ? 404 : 500;
            $error = $e->getMessage() === 'Subscription not found' ? 'subscription_not_found' : 'update_failed';
            return ResponseFactory::json(['error' => $error], $code, $response);
        }
    }

    public function deleteSubscription(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);

        try {
            $this->subscriptionService->delete($args['id']);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            $code = $e->getMessage() === 'Subscription not found' ? 404 : 500;
            $error = $e->getMessage() === 'Subscription not found' ? 'subscription_not_found' : 'delete_failed';
            return ResponseFactory::json(['error' => $error], $code, $response);
        }
    }

    public function addSubscriptionParticipant(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();

        $userName = !empty($body['userName']) ? trim((string) $body['userName']) : null;
        $userId = !empty($body['userId']) ? trim((string) $body['userId']) : null;
        $hasPaid = isset($body['hasPaid']) ? (bool) $body['hasPaid'] : false;

        if ($userName === null && $userId === null) {
            return ResponseFactory::json(['error' => 'userName_or_userId_required'], 400, $response);
        }

        try {
            $participant = $this->subscriptionService->addParticipant($args['id'], [
                'userId' => $userId,
                'isUser' => $userId !== null ? 1 : 0,
                'userName' => $userName,
                'hasPaid' => $hasPaid ? 1 : 0,
            ]);
            return ResponseFactory::json(['data' => $participant], 201, $response);
        } catch (\RuntimeException $e) {
            $code = $e->getMessage() === 'Subscription not found' ? 404 : 500;
            $error = $e->getMessage() === 'Subscription not found' ? 'subscription_not_found' : 'add_participant_failed';
            return ResponseFactory::json(['error' => $error], $code, $response);
        }
    }

    public function removeSubscriptionParticipant(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);

        try {
            $this->subscriptionService->removeParticipant($args['participantId']);
            return ResponseFactory::noContent($response);
        } catch (\RuntimeException $e) {
            $code = $e->getMessage() === 'Participant not found' ? 404 : 500;
            $error = $e->getMessage() === 'Participant not found' ? 'participant_not_found' : 'remove_participant_failed';
            return ResponseFactory::json(['error' => $error], $code, $response);
        }
    }

    public function updateSubscriptionParticipant(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();

        $hasPaid = isset($body['hasPaid']) ? (bool) $body['hasPaid'] : null;

        if ($hasPaid === null) {
            return ResponseFactory::json(['error' => 'hasPaid_required'], 400, $response);
        }

        try {
            $participant = $this->subscriptionService->updateParticipant($args['participantId'], [
                'hasPaid' => $hasPaid ? 1 : 0,
            ]);
            return ResponseFactory::json(['data' => $participant], 200, $response);
        } catch (\RuntimeException $e) {
            $code = $e->getMessage() === 'Participant not found' ? 404 : 500;
            $error = $e->getMessage() === 'Participant not found' ? 'participant_not_found' : 'update_participant_failed';
            return ResponseFactory::json(['error' => $error], $code, $response);
        }
    }

    public function subscriptionDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $subscription = $this->subscriptionRepo->findById($args['id']);

        if ($subscription === null) {
            $response->getBody()->write('Abo nicht gefunden');
            return $response->withStatus(404)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $participants = $this->subscriptionRepo->findParticipants($args['id']);

        $participantRows = '';
        foreach ($participants as $p) {
            $name = $p['userName'] ?? $p['userId'] ?? 'Unbekannt';
            if (!empty($p['userDisplayName'])) {
                $name = htmlspecialchars($p['userDisplayName']);
            }
            $paidBadge = $p['hasPaid']
                ? '<span class="badge badge-success">Bezahlt</span>'
                : '<span class="badge badge-danger">Offen</span>';
            $userBadge = $p['isUser'] ? '<span class="badge badge-admin">Nutzer</span>' : '';
            $hasPaidBool = $p['hasPaid'] ? 'true' : 'false';
            $participantRows .= <<<ROW
            <tr>
                <td>{$name} {$userBadge}</td>
                <td>{$paidBadge}</td>
                <td>
                    <button class="btn btn-sm" onclick="togglePaidStatus('{$p['id']}', {$hasPaidBool})">Status ändern</button>
                    <button class="btn btn-sm btn-danger" onclick="removeParticipant('{$args['id']}', '{$p['id']}')">Entfernen</button>
                </td>
            </tr>
ROW;
        }

        $start = date('d.m.Y', strtotime($subscription['billingPeriodStart']));
        $end = date('d.m.Y', strtotime($subscription['billingPeriodEnd']));

        $contentHtml = $this->renderTemplate('subscription_detail.php', [
            'subscriptionId' => $args['id'],
            'subscriptionName' => htmlspecialchars($subscription['name']),
            'billingPeriodStart' => $start,
            'billingPeriodEnd' => $end,
            'basePrice' => number_format($subscription['basePrice'], 2, ',', '.'),
            'participantRows' => $participantRows,
        ]);
        $html = $this->renderLayout('Abo-Details', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private function renderLayout(string $title, string $content, string $userEmail): string
    {
        $layout = file_get_contents(__DIR__ . '/../../templates/admin/layout.php') ?: '';
        return strtr($layout, [
            '{{title}}' => htmlspecialchars($title),
            '{{content}}' => $content,
            '{{userEmail}}' => htmlspecialchars($userEmail),
        ]);
    }

    private function renderTemplate(string $template, array $vars): string
    {
        $path = __DIR__ . '/../../templates/admin/' . $template;
        $html = file_get_contents($path) ?: '';
        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{{' . $key . '}}'] = $value;
        }
        return strtr($html, $replacements);
    }

    /**
     * Checks whether a string is valid base64-encoded image data
     * (JPEG, PNG or WebP magic header). Used to guard against junk
     * values like '(NULL)' stored in image columns.
     */
    private function isValidImageData(mixed $value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        $decoded = base64_decode($value, true);
        if ($decoded === false || $decoded === '') {
            return false;
        }
        $header = substr($decoded, 0, 4);
        return str_starts_with($header, "\xFF\xD8\xFF")
            || str_starts_with($header, "\x89PNG")
            || ($header === 'RIFF' && substr($decoded, 8, 4) === 'WEBP');
    }

    public function submissions(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $params = $request->getQueryParams();
        $status = !empty($params['status']) ? $params['status'] : null;
        $page = max(1, (int) ($params['page'] ?? 1));
        $limit = min(100, max(1, (int) ($params['limit'] ?? 20)));

        $result = $this->submissionService->listAllSubmissions($status, $page, $limit);
        $counts = $this->submissionService->getStatusCounts();

        $rows = '';
        foreach ($result['data'] as $s) {
            $photoHtml = $s['photo'] !== null
                ? '<img src="data:image/jpeg;base64,' . htmlspecialchars($s['photo']) . '" style="width:40px;height:40px;object-fit:cover;border-radius:4px;">'
                : '<span style="color:#555">—</span>';

            $statusBadge = match ($s['status']) {
                'pending' => '<span class="badge" style="background:#f59e0b;color:#000">pending</span>',
                'transferred' => '<span class="badge" style="background:#22c55e;color:#000">transferred</span>',
                'rejected' => '<span class="badge" style="background:#ef4444;color:#fff">rejected</span>',
                'approved' => '<span class="badge" style="background:#5865F2;color:#fff">approved</span>',
                default => htmlspecialchars($s['status']),
            };

            $createdAt = date('d.m.Y H:i', strtotime($s['createdAt']));

            $rows .= '<tr>';
            $rows .= '<td>' . $photoHtml . '</td>';
            $rows .= '<td>' . htmlspecialchars($s['name']) . '</td>';
            $rows .= '<td>' . htmlspecialchars($s['address'] ?? '') . '</td>';
            $rows .= '<td>' . $statusBadge . '</td>';
            $rows .= '<td>' . $createdAt . '</td>';
            $rows .= '<td>';
            $rows .= '<a href="/api/v2/admin/explore/submissions/' . htmlspecialchars($s['id']) . '" class="btn btn-sm">Details</a>';
            $rows .= '</td>';
            $rows .= '</tr>';
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="6" style="text-align:center;color:#666;padding:2rem;">Keine Einreichungen gefunden</td></tr>';
        }

        $statusFilterOptions = '';
        foreach (['' => 'Alle', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'transferred' => 'Transferred'] as $val => $label) {
            $sel = $status === $val || ($status === null && $val === '') ? 'selected' : '';
            $statusFilterOptions .= '<option value="' . $val . '" ' . $sel . '>' . $label . '</option>';
        }

        $content = $this->renderTemplate('submissions.php', [
            'rows' => $rows,
            'statusFilterOptions' => $statusFilterOptions,
            'pendingCount' => $counts['pending'],
            'transferredCount' => $counts['transferred'],
            'rejectedCount' => $counts['rejected'],
        ]);

        $html = $this->renderLayout('Orte-Einreichungen', $content, $user->email);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function submissionDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $submission = $this->submissionService->getSubmission($args['id']);

        if ($submission === null) {
            $html = $this->renderLayout('Nicht gefunden', '<h1>Einreichung nicht gefunden</h1><a href="/api/v2/admin/explore/submissions" class="btn">Zurück</a>', $user->email);
            $response->getBody()->write($html);
            return $response->withStatus(404)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $photoHtml = $submission['photo'] !== null
            ? '<img src="data:image/jpeg;base64,' . htmlspecialchars($submission['photo']) . '" style="max-width:300px;max-height:300px;border-radius:8px;margin-top:0.5rem;">'
            : '<span style="color:#555">Kein Foto</span>';

        $ratingHtml = $submission['rating'] !== null ? str_repeat('★', (int) $submission['rating']) . str_repeat('☆', 5 - (int) $submission['rating']) : '—';

        $statusBadge = match ($submission['status']) {
            'pending' => '<span class="badge" style="background:#f59e0b;color:#000">pending</span>',
            'transferred' => '<span class="badge" style="background:#22c55e;color:#000">transferred</span>',
            'rejected' => '<span class="badge" style="background:#ef4444;color:#fff">rejected</span>',
            'approved' => '<span class="badge" style="background:#5865F2;color:#fff">approved</span>',
            default => htmlspecialchars($submission['status']),
        };

        $targetLink = '';
        if ($submission['targetPlaceId'] !== null) {
            $targetLink = '<p><strong>Überführt zu:</strong> <code>' . htmlspecialchars($submission['targetPlaceId']) . '</code></p>';
        }

        $adminNote = $submission['adminNote'] !== null
            ? '<p><strong>Admin-Notiz:</strong> ' . htmlspecialchars($submission['adminNote']) . '</p>'
            : '';

        $showActions = $submission['status'] === 'pending';

        $vars = [
            'id' => htmlspecialchars($submission['id']),
            'userId' => htmlspecialchars($submission['userId']),
            'name' => htmlspecialchars($submission['name']),
            'address' => htmlspecialchars($submission['address'] ?? ''),
            'latitude' => $submission['latitude'],
            'longitude' => $submission['longitude'],
            'photoHtml' => $photoHtml,
            'mapLink' => htmlspecialchars($submission['mapLink'] ?? ''),
            'website' => htmlspecialchars($submission['website'] ?? ''),
            'ratingHtml' => $ratingHtml,
            'comment' => htmlspecialchars($submission['comment'] ?? ''),
            'note' => htmlspecialchars($submission['note'] ?? ''),
            'statusBadge' => $statusBadge,
            'createdAt' => date('d.m.Y H:i', strtotime($submission['createdAt'])),
            'updatedAt' => date('d.m.Y H:i', strtotime($submission['updatedAt'])),
            'targetLink' => $targetLink,
            'adminNote' => $adminNote,
            'showActions' => $showActions ? 'block' : 'none',
        ];

        $content = $this->renderTemplate('submission_detail.php', $vars);
        $html = $this->renderLayout('Einreichung: ' . htmlspecialchars($submission['name']), $content, $user->email);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function submissionApprove(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();

        $osmId = (int) ($body['osmId'] ?? 0);
        $osmType = strtoupper(trim($body['osmType'] ?? ''));
        $adminNote = trim($body['adminNote'] ?? '');

        if ($osmId <= 0 || !in_array($osmType, ['N', 'W', 'R'], true)) {
            $this->logger->warning('Submission approve failed: invalid OSM data', [
                'submissionId' => $args['id'],
                'osmId' => $osmId,
                'osmType' => $osmType,
            ]);
            return ResponseFactory::json(['error' => 'invalid_osm_data'], 400, $response);
        }

        try {
            $result = $this->submissionService->approveSubmission($args['id'], $osmId, $osmType, $adminNote);
            $this->logger->info('Submission approved successfully', [
                'submissionId' => $args['id'],
            ]);
            return ResponseFactory::json(['data' => $result], 200, $response);
        } catch (\RuntimeException $e) {
            $code = match ($e->getMessage()) {
                'Submission not found' => 'submission_not_found',
                'Submission is not pending' => 'submission_not_pending',
                default => 'approve_failed',
            };
            $status = $code === 'submission_not_found' ? 404 : 400;
            $this->logger->warning('Submission approve failed', [
                'submissionId' => $args['id'],
                'error' => $e->getMessage(),
                'code' => $code,
            ]);
            return ResponseFactory::json(['error' => $code], $status, $response);
        }
    }

    public function submissionReject(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();
        $adminNote = trim($body['adminNote'] ?? '');

        if ($adminNote === '') {
            $this->logger->warning('Submission reject failed: empty adminNote', [
                'submissionId' => $args['id'],
                'adminNote' => $body['adminNote'] ?? null,
            ]);
            return ResponseFactory::json(['error' => 'admin_note_required'], 400, $response);
        }

        try {
            $result = $this->submissionService->rejectSubmission($args['id'], $adminNote);
            $this->logger->info('Submission rejected successfully', [
                'submissionId' => $args['id'],
            ]);
            return ResponseFactory::json(['data' => $result], 200, $response);
        } catch (\RuntimeException $e) {
            $code = match ($e->getMessage()) {
                'Submission not found' => 'submission_not_found',
                'Submission is not pending' => 'submission_not_pending',
                default => 'reject_failed',
            };
            $status = $code === 'submission_not_found' ? 404 : 400;
            $this->logger->warning('Submission reject failed', [
                'submissionId' => $args['id'],
                'error' => $e->getMessage(),
                'code' => $code,
            ]);
            return ResponseFactory::json(['error' => $code], $status, $response);
        }
    }

    public function moderationRequests(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $params = $request->getQueryParams();
        $status = !empty($params['status']) ? trim($params['status']) : null;
        $objectType = !empty($params['objectType']) ? trim($params['objectType']) : null;
        $requestType = !empty($params['requestType']) ? trim($params['requestType']) : null;
        $page = max(1, (int) ($params['page'] ?? 1));
        $limit = min(100, max(1, (int) ($params['limit'] ?? 20)));

        try {
            $result = $this->moderationRequestService->listAll($page, $limit, $status, $objectType, $requestType);
        } catch (\RuntimeException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
        }
        $counts = $this->moderationRequestService->getStatusCounts();

        $requestTypeLabels = [
            'report' => 'Meldung',
            'deletion' => 'Löschwunsch',
            'other' => 'Sonstiges',
        ];
        $objectTypeLabels = [
            'user' => 'Nutzer',
            'forum_post' => 'Forumsbeitrag',
            'recipe' => 'Rezept',
            'explore_place' => 'Entdecken-Ort',
            'recipe_review' => 'Rezept-Bewertung',
            'forum_comment' => 'Forums-Kommentar',
            'explore_comment' => 'Orts-Kommentar',
            'feedback_suggestion' => 'Funktionsvorschlag',
            'feedback_comment' => 'Feedback-Kommentar',
            'travel_trip' => 'Reise',
            'travel_event' => 'Reise-Event',
            'travel_accommodation' => 'Unterkunft',
            'travel_ticket' => 'Reise-Ticket',
            'subscription' => 'Abo',
            'calendar_event' => 'Kalender-Event',
            'story' => 'Story',
            'chat_message' => 'Chat-Nachricht',
            'license_plate_entry' => 'Kennzeichen-Fund',
            'color_hunt_entry' => 'Color-Hunt-Foto',
        ];
        $statusLabels = [
            'unread' => 'Ungelesen',
            'read' => 'Gelesen',
            'in_work' => 'In Bearbeitung',
            'external_contact' => 'Externer Kontakt',
            'public_decision' => 'Öffentliche Entscheidung',
            'accepted' => 'Akzeptiert',
            'denied' => 'Abgelehnt',
            'postponed' => 'Verschoben',
        ];

        $rows = '';
        foreach ($result['data'] as $r) {
            $statusBadge = match ($r['status']) {
                'unread' => '<span class="badge" style="background:#f59e0b;color:#000">ungelesen</span>',
                'read' => '<span class="badge" style="background:#64748b;color:#fff">gelesen</span>',
                'in_work' => '<span class="badge" style="background:#3b82f6;color:#fff">in Arbeit</span>',
                'external_contact' => '<span class="badge" style="background:#a855f7;color:#fff">externer Kontakt</span>',
                'public_decision' => '<span class="badge" style="background:#0ea5e9;color:#fff">öffentliche Entscheidung</span>',
                'accepted' => '<span class="badge" style="background:#22c55e;color:#000">akzeptiert</span>',
                'denied' => '<span class="badge" style="background:#ef4444;color:#fff">abgelehnt</span>',
                'postponed' => '<span class="badge" style="background:#64748b;color:#fff">verschoben</span>',
                default => htmlspecialchars($r['status']),
            };
            $createdAt = date('d.m.Y H:i', strtotime($r['createdAt']));

            $rows .= '<tr>';
            $rows .= '<td>' . htmlspecialchars($requestTypeLabels[$r['requestType']] ?? $r['requestType']) . '</td>';
            $rows .= '<td>' . htmlspecialchars($objectTypeLabels[$r['objectType']] ?? $r['objectType']) . '</td>';
            $rows .= '<td><code>' . htmlspecialchars($r['objectId']) . '</code></td>';
            $rows .= '<td>' . htmlspecialchars($r['userDisplayName'] ?? $r['userId']) . '</td>';
            $rows .= '<td style="max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' . htmlspecialchars($r['message']) . '</td>';
            $rows .= '<td>' . $statusBadge . '</td>';
            $rows .= '<td>' . $createdAt . '</td>';
            $rows .= '<td>';
            $rows .= '<a href="/api/v2/admin/moderation-requests/' . htmlspecialchars($r['id']) . '" class="btn btn-sm">Details</a>';
            $rows .= '</td>';
            $rows .= '</tr>';
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="8" style="text-align:center;color:#666;padding:2rem;">Keine Anfragen gefunden</td></tr>';
        }

        $statusFilterOptions = '';
        foreach (['' => 'Alle'] + $statusLabels as $val => $label) {
            $sel = $status === $val || ($status === null && $val === '') ? 'selected' : '';
            $statusFilterOptions .= '<option value="' . $val . '" ' . $sel . '>' . $label . '</option>';
        }

        $objectFilterOptions = '';
        foreach (['' => 'Alle'] + $objectTypeLabels as $val => $label) {
            $sel = $objectType === $val || ($objectType === null && $val === '') ? 'selected' : '';
            $objectFilterOptions .= '<option value="' . $val . '" ' . $sel . '>' . $label . '</option>';
        }

        $requestFilterOptions = '';
        foreach (['' => 'Alle'] + $requestTypeLabels as $val => $label) {
            $sel = $requestType === $val || ($requestType === null && $val === '') ? 'selected' : '';
            $requestFilterOptions .= '<option value="' . $val . '" ' . $sel . '>' . $label . '</option>';
        }

        $countLinks = '';
        foreach ($statusLabels as $key => $label) {
            $countLinks .= '<a href="/api/v2/admin/moderation-requests?status=' . $key . '" class="badge" style="background:#0f3460;color:#fff;margin-right:0.4rem;text-decoration:none;">'
                . htmlspecialchars($label) . ': ' . $counts[$key] . '</a>';
        }

        $content = $this->renderTemplate('moderation_requests.php', [
            'rows' => $rows,
            'statusFilterOptions' => $statusFilterOptions,
            'objectFilterOptions' => $objectFilterOptions,
            'requestFilterOptions' => $requestFilterOptions,
            'countLinks' => $countLinks,
        ]);

        $html = $this->renderLayout('Moderations-Anfragen', $content, $user->email);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function moderationRequestDetail(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);
        $r = $this->moderationRequestService->getById($args['id']);

        if ($r === null) {
            $html = $this->renderLayout('Nicht gefunden', '<h1>Anfrage nicht gefunden</h1><a href="/api/v2/admin/moderation-requests" class="btn">Zurück</a>', $user->email);
            $response->getBody()->write($html);
            return $response->withStatus(404)->withHeader('Content-Type', 'text/html; charset=utf-8');
        }

        $requestTypeLabels = [
            'report' => 'Meldung',
            'deletion' => 'Löschwunsch',
            'other' => 'Sonstiges',
        ];
        $objectTypeLabels = [
            'user' => 'Nutzer',
            'forum_post' => 'Forumsbeitrag',
            'recipe' => 'Rezept',
            'explore_place' => 'Entdecken-Ort',
            'recipe_review' => 'Rezept-Bewertung',
            'forum_comment' => 'Forums-Kommentar',
            'explore_comment' => 'Orts-Kommentar',
            'feedback_suggestion' => 'Funktionsvorschlag',
            'feedback_comment' => 'Feedback-Kommentar',
            'travel_trip' => 'Reise',
            'travel_event' => 'Reise-Event',
            'travel_accommodation' => 'Unterkunft',
            'travel_ticket' => 'Reise-Ticket',
            'subscription' => 'Abo',
            'calendar_event' => 'Kalender-Event',
            'story' => 'Story',
            'chat_message' => 'Chat-Nachricht',
            'license_plate_entry' => 'Kennzeichen-Fund',
            'color_hunt_entry' => 'Color-Hunt-Foto',
        ];
        $statusLabels = [
            'unread' => 'Ungelesen',
            'read' => 'Gelesen',
            'in_work' => 'In Bearbeitung',
            'external_contact' => 'Externer Kontakt',
            'public_decision' => 'Öffentliche Entscheidung',
            'accepted' => 'Akzeptiert',
            'denied' => 'Abgelehnt',
            'postponed' => 'Verschoben',
        ];

        $statusOptions = '';
        foreach ($statusLabels as $val => $label) {
            $sel = $r['status'] === $val ? 'selected' : '';
            $statusOptions .= '<option value="' . $val . '" ' . $sel . '>' . $label . '</option>';
        }

        $objectLink = match ($r['objectType']) {
            'recipe' => '<a href="/api/v2/recipes/' . htmlspecialchars($r['objectId']) . '" target="_blank">Rezept ansehen</a>',
            'chat_message' => $this->renderChatMessageReference($r['objectId']),
            'license_plate_entry' => $this->renderLicensePlateCatchReference($r['objectId']),
            default => '<code>' . htmlspecialchars($r['objectId']) . '</code>',
        };

        $deleteTarget = $this->moderationDeletionService->resolveTarget($r);
        $deleteTargetJson = json_encode(
            $deleteTarget,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: '{}';
        $deleteBlock = '';
        if ($deleteTarget['deletable']) {
            $deleteBlock = '<button class="btn btn-danger" onclick="deleteModerationObject()">'
                . 'Objekt löschen &amp; Anfrage akzeptieren</button>';
            if (!$deleteTarget['exists']) {
                $deleteBlock .= '<p style="color:#f59e0b;font-size:0.85rem;margin-top:0.5rem;">'
                    . 'Das Objekt existiert nicht mehr. Die Anfrage wird nur noch als akzeptiert markiert.</p>';
            }
        } else {
            $reason = $deleteTarget['reason'] === 'user_account_deletion_not_supported'
                ? 'Kontolöschungen sind noch nicht über die API möglich.'
                : 'Für diesen Objekttyp ist keine Löschung über die API vorgesehen.';
            $deleteBlock = '<p style="color:#f59e0b;font-size:0.9rem;">' . htmlspecialchars($reason) . '</p>';
        }

        $content = $this->renderTemplate('moderation_request_detail.php', [
            'id' => htmlspecialchars($r['id']),
            'requester' => htmlspecialchars($r['userDisplayName'] ?? $r['userId']),
            'requesterId' => htmlspecialchars($r['userId']),
            'requestType' => htmlspecialchars($requestTypeLabels[$r['requestType']] ?? $r['requestType']),
            'objectType' => htmlspecialchars($objectTypeLabels[$r['objectType']] ?? $r['objectType']),
            'objectLink' => $objectLink,
            'message' => htmlspecialchars($r['message']),
            'adminComment' => htmlspecialchars($r['adminComment'] ?? ''),
            'statusOptions' => $statusOptions,
            'deleteBlock' => $deleteBlock,
            'deleteTargetJson' => $deleteTargetJson,
            'createdAt' => date('d.m.Y H:i', strtotime($r['createdAt'])),
            'updatedAt' => date('d.m.Y H:i', strtotime($r['updatedAt'])),
        ]);

        $html = $this->renderLayout('Anfrage: ' . $requestTypeLabels[$r['requestType']] . ' (' . $objectTypeLabels[$r['objectType']] . ')', $content, $user->email);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Chat-Nachrichten koennen nach 90 Tagen hart geloescht sein. Das
     * Admin-Detail bleibt dadurch tolerant und zeigt statt eines Fehlers
     * lediglich einen Hinweis auf die nicht mehr verfuegbare Nachricht.
     */
    public function getLicensePlateCatchPhoto(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $photo = $this->licensePlateService->getCatchPhoto($args['catchId']);
        if ($photo === null) {
            return ResponseFactory::json(['error' => 'photo_not_found'], 404, $response);
        }
        return ResponseFactory::json(['data' => $photo], 200, $response)
            ->withHeader('Cache-Control', 'private, max-age=31536000, immutable');
    }

    private function renderLicensePlateCatchReference(string $catchId): string
    {
        $escapedId = htmlspecialchars($catchId, ENT_QUOTES);
        $photo = $this->licensePlateService->getCatchPhoto($catchId);
        if ($photo === null) {
            return '<code>' . $escapedId . '</code> <span style="color:#f59e0b;">(Fund gelöscht oder nicht mehr verfügbar)</span>';
        }
        $url = '/api/v2/admin/license-plates/catches/' . rawurlencode($catchId) . '/photo';
        return '<code>' . $escapedId . '</code> '
            . '<button type="button" class="btn btn-sm" style="margin-left:0.5rem;" '
            . 'onclick="const btn=this;fetch(\'' . $url . '\',{credentials:\'same-origin\'}).then(r=>r.json()).then(d=>{if(d.data){const img=document.createElement(\'img\');img.src=\'data:\'+d.data.mimeType+\';base64,\'+d.data.image;img.style.maxWidth=\'320px\';img.style.display=\'block\';img.style.marginTop=\'0.5rem\';img.style.borderRadius=\'6px\';btn.replaceWith(img);}});">'
            . 'Foto laden</button>';
    }

    private function renderChatMessageReference(string $messageId): string
    {
        $escapedId = htmlspecialchars($messageId);
        $message = $this->directMessageRepo->findById($messageId);

        if ($message === null || ($message['deletedAt'] ?? null) !== null) {
            return '<code>' . $escapedId . '</code>'
                . ' <span style="color:#f59e0b;">(Nachricht gelöscht oder nicht mehr verfügbar)</span>';
        }

        return '<code>' . $escapedId . '</code>';
    }

    public function moderationRequestUpdate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();

        $status = isset($body['status']) && is_string($body['status']) ? trim($body['status']) : '';
        $adminComment = isset($body['adminComment']) && is_string($body['adminComment'])
            ? trim($body['adminComment'])
            : null;

        if ($status === '') {
            return ResponseFactory::json(['error' => 'status_required'], 400, $response);
        }

        try {
            $result = $this->moderationRequestService->updateRequest($args['id'], $status, $adminComment);
            return ResponseFactory::json(['data' => $result], 200, $response);
        } catch (\RuntimeException $e) {
            $code = $e->getMessage() === 'request_not_found' ? 404 : 400;
            return ResponseFactory::json(['error' => $e->getMessage()], $code, $response);
        }
    }

    public function moderationRequestDeleteObject(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $admin = $this->requireUser($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $adminComment = isset($body['adminComment']) && is_string($body['adminComment'])
            ? trim($body['adminComment'])
            : null;

        $moderationRequest = $this->moderationRequestService->getById((string) $args['id']);
        if ($moderationRequest === null) {
            return ResponseFactory::json(['error' => 'request_not_found'], 404, $response);
        }

        $target = $this->moderationDeletionService->resolveTarget($moderationRequest);
        if (!($target['deletable'] ?? false)) {
            return ResponseFactory::json(['error' => 'unsupported_object_type'], 422, $response);
        }

        try {
            $deletion = $this->moderationDeletionService->deleteForRequest($moderationRequest, $admin);
            $updated = $this->moderationRequestService->updateRequest(
                (string) $args['id'],
                'accepted',
                $adminComment,
            );
            $this->auditService->record(
                $admin,
                'delete_object',
                'moderation_request',
                (string) $args['id'],
                $request,
            );

            return ResponseFactory::json([
                'data' => $updated,
                'deletion' => $deletion,
            ], 200, $response);
        } catch (\RuntimeException $e) {
            $code = match ($e->getMessage()) {
                'object_not_found' => 404,
                'unsupported_object_type' => 422,
                default => 400,
            };

            return ResponseFactory::json(['error' => $e->getMessage()], $code, $response);
        }
    }

    public function createTicket(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();

        $type = isset($body['type']) && is_string($body['type'])
            ? trim($body['type']) : null;

        if (!in_array($type, ['event', 'trip', 'user'], true)) {
            return ResponseFactory::json(['error' => 'invalid_type'], 400, $response);
        }

        $data = [
            'type' => $type,
            'event' => isset($body['event']) && is_string($body['event']) && $body['event'] !== ''
                ? trim($body['event']) : null,
            'trip' => isset($body['trip']) && is_string($body['trip']) && $body['trip'] !== ''
                ? trim($body['trip']) : null,
            'user' => isset($body['user']) && is_string($body['user']) && $body['user'] !== ''
                ? trim($body['user']) : null,
            'qrcode' => isset($body['qrcode']) && is_string($body['qrcode'])
                ? trim($body['qrcode']) : null,
            'image' => isset($body['image']) && is_string($body['image'])
                ? trim($body['image']) : null,
        ];

        $id = $this->ticketRepo->create($data);
        $ticket = $this->ticketRepo->findById($id);

        $this->notifyTicketAdded($ticket, $request);

        return ResponseFactory::json(['data' => $ticket], 201, $response);
    }

    public function updateTicket(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $id = $args['id'];
        $body = $request->getParsedBody();

        $ticket = $this->ticketRepo->findById($id);
        if ($ticket === null) {
            return ResponseFactory::json(['error' => 'ticket_not_found'], 404, $response);
        }

        $data = [];
        foreach (['type', 'event', 'trip', 'user', 'qrcode', 'image'] as $field) {
            if (isset($body[$field])) {
                $data[$field] = is_string($body[$field])
                    ? trim($body[$field]) : null;
            }
        }

        if ($data === []) {
            return ResponseFactory::json(['error' => 'no_fields_to_update'], 400, $response);
        }

        $this->ticketRepo->update($id, $data);
        $updated = $this->ticketRepo->findById($id);
        return ResponseFactory::json(['data' => $updated], 200, $response);
    }

    public function deleteTicket(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);
        $id = $args['id'];

        $ticket = $this->ticketRepo->findById($id);
        if ($ticket === null) {
            return ResponseFactory::json(['error' => 'ticket_not_found'], 404, $response);
        }

        $this->ticketRepo->delete($id);
        return ResponseFactory::noContent($response);
    }

    public function notifications(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        $allUsers = $this->userRepo->findAll();
        $userOptions = '';
        foreach ($allUsers as $u) {
            $uid = htmlspecialchars($u['id']);
            $uname = htmlspecialchars($u['displayName']);
            $uemail = htmlspecialchars($u['email']);
            $userOptions .= "<option value=\"{$uid}\">{$uname} ({$uemail})</option>";
        }

        $contentHtml = $this->renderTemplate('notifications.php', [
            'userOptions' => $userOptions,
        ]);
        $html = $this->renderLayout('Benachrichtigungen', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function adminNotificationsJson(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        $users = array_map(fn(array $u) => [
            'id' => $u['id'],
            'displayName' => $u['displayName'],
            'email' => $u['email'],
        ], $this->userRepo->findAll());

        $trips = array_map(fn(array $t) => [
            'id' => $t['id'],
            'name' => $t['name'],
        ], $this->tripRepo->findAll());

        $events = array_map(fn(array $e) => [
            'id' => $e['ID'],
            'name' => $e['name'],
        ], $this->eventRepo->findAll());

        $subscriptions = array_map(fn(array $s) => [
            'id' => $s['id'],
            'name' => $s['name'],
        ], $this->subscriptionRepo->findAll());

        $feedbackResult = $this->feedbackSuggestionRepo->list(1, 100);
        $feedback = array_map(fn(array $s) => [
            'id' => $s['id'],
            'title' => $s['title'],
        ], $feedbackResult['data']);

        $calendarStmt = $this->pdo->query('SELECT id, title FROM CalendarEvent ORDER BY createdAt DESC LIMIT 100');
        $calendarEvents = array_map(fn(array $e) => [
            'id' => $e['id'],
            'title' => $e['title'],
        ], $calendarStmt->fetchAll(PDO::FETCH_ASSOC));

        $forumStmt = $this->pdo->query('SELECT id, forumId, userId, type, content FROM FeedPosts ORDER BY createdAt DESC LIMIT 100');
        $forumPosts = array_map(function (array $p): array {
            $content = json_decode($p['content'], true);
            $label = match ($p['type']) {
                'text' => $content['text'] ?? '(Text-Beitrag)',
                'music' => 'Musik-Beitrag',
                'video' => 'Video-Beitrag',
                'web' => $content['urls'][0] ?? '(Web-Beitrag)',
                default => '(Beitrag)',
            };
            return [
                'id' => $p['id'],
                'forumId' => $p['forumId'],
                'userId' => $p['userId'],
                'title' => mb_strimwidth($label, 0, 60, '...'),
            ];
        }, $forumStmt->fetchAll(PDO::FETCH_ASSOC));

        $pollStmt = $this->pdo->query('SELECT id, title FROM Poll ORDER BY createdAt DESC LIMIT 100');
        $polls = array_map(fn(array $p) => [
            'id' => $p['id'],
            'title' => $p['title'],
        ], $pollStmt->fetchAll(PDO::FETCH_ASSOC));

        return ResponseFactory::json([
            'users' => $users,
            'trips' => $trips,
            'events' => $events,
            'subscriptions' => $subscriptions,
            'feedback' => $feedback,
            'calendarEvents' => $calendarEvents,
            'forumPosts' => $forumPosts,
            'polls' => $polls,
        ], 200, $response);
    }

    public function sendTestNotification(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);
        $body = $request->getParsedBody();

        $userId = trim((string) ($body['userId'] ?? ''));
        $type = trim((string) ($body['type'] ?? ''));
        $title = trim((string) ($body['title'] ?? ''));
        $bodyText = trim((string) ($body['body'] ?? ''));
        $data = $body['data'] ?? null;

        if ($userId === '' || $type === '') {
            return ResponseFactory::json(['error' => 'missing_required_fields'], 400, $response);
        }

        $targetUser = $this->userRepo->findById($userId);
        if ($targetUser === null) {
            return ResponseFactory::json(['error' => 'user_not_found'], 404, $response);
        }

        if ($data !== null && !is_array($data)) {
            return ResponseFactory::json(['error' => 'data_invalid'], 400, $response);
        }

        try {
            $notificationId = $this->notificationService->create(
                userId: $userId,
                type: $type,
                title: $title,
                body: $bodyText,
                data: $data,
                respectPreferences: false,
            );
        } catch (\InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
        }

        return ResponseFactory::json([
            'success' => true,
            'notificationId' => $notificationId,
            'sentTo' => $targetUser['displayName'],
        ], 201, $response);
    }

    /**
     * Formatiert den Zeitraum eines Datensatzes fuer die Admin-Anzeige.
     * Getaktete Eintraege werden in ihrer eigenen Zeitzone dargestellt.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string}
     */
    private function formatPeriod(array $row): array
    {
        $allDay = (int) ($row['allDay'] ?? 0) === 1;
        $timezone = DateTimeValue::normalizeTimeZone(
            isset($row['timezone']) ? (string) $row['timezone'] : null,
        );

        if ($allDay) {
            return [
                self::formatDayValue($row['startDate'] ?? null),
                self::formatDayValue($row['endDate'] ?? null),
            ];
        }

        $zone = DateTimeValue::assertTimeZone($timezone);
        $start = DateTimeValue::fromDatabase($row['startAt'] ?? null);
        $end = DateTimeValue::fromDatabase($row['endAt'] ?? null);

        return [
            $start !== null ? $start->setTimezone($zone)->format('d.m.Y H:i') . ' (' . $timezone . ')' : '–',
            $end !== null ? $end->setTimezone($zone)->format('d.m.Y H:i') . ' (' . $timezone . ')' : '–',
        ];
    }

    private static function formatDayValue(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '–';
        }

        try {
            return DateTimeValue::parseDate($value)->format('d.m.Y');
        } catch (\InvalidArgumentException) {
            return '–';
        }
    }

    /**
     * Wandelt einen gespeicherten UTC-Instant in einen Wandzeit-Wert fuer
     * `<input type="datetime-local">` in der Eintragszeitzone um.
     */
    private static function storedInstantForInput(mixed $value, string $timezone): string
    {
        $instant = DateTimeValue::fromDatabase(is_string($value) ? $value : null);
        if ($instant === null) {
            return '';
        }

        return $instant
            ->setTimezone(DateTimeValue::assertTimeZone($timezone))
            ->format('Y-m-d\TH:i');
    }

    /**
     * Liefert die Zeitzonen-Auswahlliste fuer die Admin-Formulare.
     */
    private function timezoneOptions(string $selected): string
    {
        $zones = \DateTimeZone::listIdentifiers();
        sort($zones);

        $html = '';
        foreach ($zones as $zone) {
            $value = htmlspecialchars($zone);
            $isSelected = $zone === $selected ? ' selected' : '';
            $html .= "<option value=\"{$value}\"{$isSelected}>{$value}</option>";
        }

        return $html;
    }

    private function requireUser(ServerRequestInterface $request): AuthenticatedUser
    {
        $user = $request->getAttribute(AuthenticatedUser::class);
        if (!$user instanceof AuthenticatedUser) {
            throw new \RuntimeException('Authentication required');
        }
        return $user;
    }

    /** @return array<string, mixed> */
    private function parsedBody(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();
        return is_array($body) ? $body : [];
    }

    private function travelErrorResponse(\RuntimeException $e, ResponseInterface $response): ResponseInterface
    {
        [$code, $status] = TravelError::resolve($e->getMessage());
        return ResponseFactory::json(['error' => $code], $status, $response);
    }

    /**
     * Operative Admin-Schreibpfade (Chat, Forum, Abo) duerfen nur aktive Reisen
     * betreffen; Planungsreisen werden ausschliesslich ueber /trips/planning
     * verwaltet.
     *
     * @param array<string, mixed> $trip
     */
    private function tripIsOperational(array $trip): bool
    {
        return ($trip['state'] ?? 'active') === 'active';
    }

    private function tripNotActiveResponse(ResponseInterface $response): ResponseInterface
    {
        return ResponseFactory::json(['error' => 'trip_not_active'], 409, $response);
    }

    private function notifyTicketAdded(array $ticket, ServerRequestInterface $request): void
    {
        if ($ticket['type'] === 'user') {
            return;
        }

        $uploadedBy = $this->requireUser($request);
        $this->travelNotifications->notifyTicketAdded($ticket, $uploadedBy->id);
    }

    private function notifyTripAccommodationAdded(string $tripId, string $userId, string $accommodationId): void
    {
        $this->travelNotifications->notifyTripAccommodationAdded($tripId, $userId, $accommodationId);
    }

    private function notifyTripSubscriptionAdded(string $tripId, string $subscriptionId): void
    {
        $this->travelNotifications->notifyTripSubscriptionAdded($tripId, $subscriptionId);
    }

    public function externalDataCache(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $stats = $this->externalDataCacheRepo->getStats();

        $contentHtml = $this->renderTemplate('external_data_cache.php', [
            'totalEntries' => $stats['total'],
            'expiredEntries' => $stats['expired'],
        ]);
        $html = $this->renderLayout('Externe Daten – Cache', $contentHtml, $user->email);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function adminExternalDataCacheJson(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        $params = $request->getQueryParams();
        $dataType = !empty($params['data_type']) ? $params['data_type'] : null;

        $entries = $this->externalDataCacheRepo->findAll($dataType);

        return ResponseFactory::json(['entries' => $entries], 200, $response);
    }

    public function deleteExternalDataCacheEntry(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->requireUser($request);

        $id = $args['id'] ?? '';
        if ($id === '') {
            return ResponseFactory::json(['error' => 'id_required'], 400, $response);
        }

        $stmt = $this->pdo->prepare('DELETE FROM ExternalDataCache WHERE id = ?');
        $stmt->execute([$id]);

        if ($stmt->rowCount() === 0) {
            return ResponseFactory::json(['error' => 'not_found'], 404, $response);
        }

        return ResponseFactory::json(['message' => 'deleted'], 200, $response);
    }

    public function clearExternalDataCache(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->requireUser($request);

        $params = $request->getQueryParams();
        $dataType = !empty($params['data_type']) ? $params['data_type'] : null;

        if ($dataType !== null) {
            $count = $this->externalDataCacheRepo->deleteByType($dataType);
        } else {
            $count = $this->externalDataCacheRepo->deleteAll();
        }

        return ResponseFactory::json(['message' => 'cleared', 'deleted' => $count], 200, $response);
    }

    public function onFire(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $overview = $this->onFireService->getAdminOverview();
        $config = $overview['config'];
        $rules = $overview['rules'];
        $activeUsers = $overview['activeUsers'];

        $thresholdInputs = '';
        $thresholds = $config['levelThresholds'] ?? [];
        for ($i = 1; $i <= 10; $i++) {
            $val = (int) ($thresholds[$i - 1] ?? ($i * 10));
            $thresholdInputs .= '<div style="display:flex;flex-direction:column;gap:0.2rem;">'
                . '<label for="cfgThreshold' . $i . '" style="font-size:0.75rem;color:#888;margin:0;">Stufe ' . $i . '</label>'
                . '<input type="number" id="cfgThreshold' . $i . '" min="1" max="100000" value="' . $val . '" required>'
                . '</div>';
        }

        $ruleRows = '';
        foreach ($rules as $rule) {
            $actionKey = htmlspecialchars((string) $rule['actionKey'], ENT_QUOTES);
            $label = htmlspecialchars((string) $rule['label'], ENT_QUOTES);
            $desc = htmlspecialchars((string) $rule['description'], ENT_QUOTES);
            $category = htmlspecialchars((string) $rule['category'], ENT_QUOTES);
            $checked = $rule['enabled'] ? 'checked' : '';
            $points = (int) $rule['points'];
            $max = (int) $rule['dailyMaxCount'];
            $cooldown = (int) $rule['cooldownSeconds'];
            $scope = (string) $rule['scope'];
            $scopeGlobal = $scope === 'global' ? 'selected' : '';
            $scopeContact = $scope === 'per_contact' ? 'selected' : '';
            $scopeTarget = $scope === 'per_target' ? 'selected' : '';

            $ruleRows .= <<<ROW
            <tr data-action="{$actionKey}">
                <td>
                    <strong>{$label}</strong><br>
                    <small style="color:#888;">{$actionKey} — {$desc}</small>
                </td>
                <td><span class="badge">{$category}</span></td>
                <td><input type="checkbox" class="rule-enabled" {$checked} style="width:auto;"></td>
                <td><input type="number" class="rule-points" min="0" max="1000" value="{$points}" style="width:72px;"></td>
                <td><input type="number" class="rule-max" min="0" max="10000" value="{$max}" style="width:80px;"></td>
                <td>
                    <select class="rule-scope" style="width:130px;">
                        <option value="global" {$scopeGlobal}>global</option>
                        <option value="per_contact" {$scopeContact}>pro Kontakt</option>
                        <option value="per_target" {$scopeTarget}>pro Ziel</option>
                    </select>
                </td>
                <td><input type="number" class="rule-cooldown" min="0" max="604800" value="{$cooldown}" style="width:92px;"></td>
                <td><button type="button" class="btn btn-sm btn-primary" onclick="saveOnFireRule('{$actionKey}')">Speichern</button></td>
            </tr>
ROW;
        }

        $activeUserRows = '';
        if ($activeUsers === []) {
            $activeUserRows = '<tr><td colspan="4" style="color:#888;">Aktuell ist niemand on fire.</td></tr>';
        } else {
            foreach ($activeUsers as $entry) {
                $name = htmlspecialchars((string) $entry['name'], ENT_QUOTES);
                $level = (int) $entry['activeLevel'];
                $points = (int) $entry['todayPoints'];
                $expires = htmlspecialchars((string) $entry['expiresAt'], ENT_QUOTES);
                $activeUserRows .= "<tr><td>{$name}</td><td><span class=\"badge badge-warning\">Stufe {$level}</span></td><td>{$points}</td><td>{$expires}</td></tr>";
            }
        }

        $contentHtml = $this->renderTemplate('on_fire.php', [
            'cfgEnabledChecked' => $config['enabled'] ? 'checked' : '',
            'modeEndSelected' => $config['minActiveMode'] === 'end_of_next_day' ? 'selected' : '',
            'modeRollingSelected' => $config['minActiveMode'] === 'rolling_24h' ? 'selected' : '',
            'cfgTimezone' => htmlspecialchars((string) $config['defaultTimezone'], ENT_QUOTES),
            'cfgRetention' => (string) (int) $config['eventRetentionDays'],
            'thresholdInputs' => $thresholdInputs,
            'ruleRows' => $ruleRows,
            'activeUserRows' => $activeUserRows,
        ]);

        $html = $this->renderLayout('On Fire', $contentHtml, $user->email);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function updateOnFireConfig(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $decoded = json_decode((string) $request->getBody(), true);
            $body = is_array($decoded) ? $decoded : [];
        }

        try {
            $config = $this->onFireService->updateConfig($body, $user->id);
        } catch (InvalidArgumentException $e) {
            return ResponseFactory::json(['error' => $e->getMessage()], 400, $response);
        }

        $this->auditService->record($user, 'update', 'on_fire_config', 'default', $request);
        return ResponseFactory::json(['data' => $config], 200, $response);
    }

    public function updateOnFireRule(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->requireUser($request);
        $actionKey = (string) ($args['actionKey'] ?? '');
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            $decoded = json_decode((string) $request->getBody(), true);
            $body = is_array($decoded) ? $decoded : [];
        }

        try {
            $rule = $this->onFireService->updateRule($actionKey, $body);
        } catch (InvalidArgumentException $e) {
            $status = $e->getMessage() === 'rule_not_found' ? 404 : 400;
            return ResponseFactory::json(['error' => $e->getMessage()], $status, $response);
        }

        $this->auditService->record($user, 'update', 'on_fire_rule', $actionKey, $request);
        return ResponseFactory::json(['data' => $rule], 200, $response);
    }

    private function renderPagination(int $page, int $limit, int $total, string $query): string
    {
        $pages = $limit > 0 ? (int) ceil($total / $limit) : 0;
        if ($pages <= 1) {
            return '';
        }

        $base = '/api/v2/admin/users?limit=' . $limit;
        if ($query !== '') {
            $base .= '&q=' . rawurlencode($query);
        }

        $html = '<div class="flex" style="gap:0.5rem;align-items:center;padding:0.75rem 0;">';
        if ($page > 1) {
            $html .= '<a class="btn btn-sm" href="' . $base . '&page=' . ($page - 1) . '">← Zurück</a>';
        }
        $html .= '<span style="color:#888;font-size:0.9rem;">Seite ' . $page . ' von ' . $pages . '</span>';
        if ($page < $pages) {
            $html .= '<a class="btn btn-sm" href="' . $base . '&page=' . ($page + 1) . '">Weiter →</a>';
        }

        return $html . '</div>';
    }

    /** @param array<string, string> $rows */
    private function renderDetailRows(array $rows): string
    {
        $html = '';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td style="color:#888;white-space:nowrap;">' . htmlspecialchars((string) $label) . '</td>'
                . '<td>' . $value . '</td></tr>';
        }

        return $html !== '' ? $html : '<tr><td colspan="2" style="color:#666;">Keine Daten</td></tr>';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $labels
     */
    private function renderDetailRowsFromMap(array $data, array $labels): string
    {
        $html = '';
        foreach ($labels as $key => $label) {
            $html .= '<tr><td style="color:#888;white-space:nowrap;">' . htmlspecialchars($label) . '</td>'
                . '<td>' . self::detailValue($data[$key] ?? null) . '</td></tr>';
        }

        return $html !== '' ? $html : '<tr><td colspan="2" style="color:#666;">Keine Daten</td></tr>';
    }

    /** @param array{count?: int, items?: array<int, array<string, mixed>>} $data */
    private function renderTokenSection(string $title, array $data, array $columns): string
    {
        $count = (int) ($data['count'] ?? 0);
        $items = $data['items'] ?? [];

        $html = '<div class="card mt-2"><h2 style="font-size:1.05rem;margin-bottom:0.75rem;">'
            . htmlspecialchars($title) . ' <span style="color:#888;font-weight:normal;">(' . $count . ')</span></h2>';

        if ($items === []) {
            return $html . '<p style="color:#666;">Keine Einträge</p></div>';
        }

        $html .= '<table><thead><tr>';
        foreach ($columns as $label) {
            $html .= '<th>' . htmlspecialchars($label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($items as $item) {
            $html .= '<tr>';
            foreach ($columns as $key => $_label) {
                $value = $item[$key] ?? null;
                if (str_ends_with((string) $key, 'At')) {
                    $cell = self::adminDateTime($value);
                } else {
                    $cell = self::detailValue($value);
                }
                $html .= '<td>' . $cell . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    private static function detailValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '–';
        }
        if (is_bool($value)) {
            return $value ? 'Ja' : 'Nein';
        }
        if (is_array($value)) {
            return '<pre style="white-space:pre-wrap;margin:0;">'
                . htmlspecialchars((string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
                . '</pre>';
        }

        return htmlspecialchars((string) $value);
    }
}
