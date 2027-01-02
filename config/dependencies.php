<?php

namespace Sinclear\Api\Application;

use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Monolog\Processor\UidProcessor;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Controllers\AdminController;
use Sinclear\Api\Controllers\AnnouncementController;
use Sinclear\Api\Controllers\AdminApi\AdminApiArcadeController;
use Sinclear\Api\Controllers\AdminApi\AdminApiAnnouncementController;
use Sinclear\Api\Controllers\AdminApi\AdminApiAuthController;
use Sinclear\Api\Controllers\AdminApi\AdminApiDashboardController;
use Sinclear\Api\Controllers\AdminApi\AdminApiExternalDataCacheController;
use Sinclear\Api\Controllers\AdminApi\AdminApiForumController;
use Sinclear\Api\Controllers\AdminApi\AdminApiModerationRequestController;
use Sinclear\Api\Controllers\AdminApi\AdminApiNotificationController;
use Sinclear\Api\Controllers\AdminApi\AdminApiOnFireController;
use Sinclear\Api\Controllers\AdminApi\AdminApiPollController;
use Sinclear\Api\Controllers\AdminApi\AdminApiRecipeController;
use Sinclear\Api\Controllers\AdminApi\AdminApiSubmissionController;
use Sinclear\Api\Controllers\AdminApi\AdminApiSubscriptionController;
use Sinclear\Api\Controllers\AdminApi\AdminApiTravelController;
use Sinclear\Api\Controllers\AdminApi\AdminApiUserController;
use Sinclear\Api\Controllers\AppController;
use Sinclear\Api\Controllers\AuthController;
use Sinclear\Api\Controllers\CalendarEventController;
use Sinclear\Api\Controllers\CentrifugoProxyController;
use Sinclear\Api\Controllers\ChatController;
use Sinclear\Api\Controllers\LocationSharingController;
use Sinclear\Api\Controllers\LocationSharingIngressController;
use Sinclear\Api\Controllers\LaMetricController;
use Sinclear\Api\Controllers\McpController;
use Sinclear\Api\Controllers\ExploreController;
use Sinclear\Api\Controllers\FeedbackController;
use Sinclear\Api\Controllers\PlaceSubmissionController;
use Sinclear\Api\Controllers\ForumController;
use Sinclear\Api\Controllers\ProfileController;
use Sinclear\Api\Controllers\ModerationRequestController;
use Sinclear\Api\Controllers\RecipeController;
use Sinclear\Api\Controllers\ReviewController;
use Sinclear\Api\Controllers\StoryController;
use Sinclear\Api\Controllers\PhotoController;
use Sinclear\Api\Controllers\SubscriptionController;
use Sinclear\Api\Controllers\TravelController;
use Sinclear\Api\Controllers\TravelPlanningController;
use Sinclear\Api\Controllers\UserController;
use Sinclear\Api\Controllers\UserPreferenceController;
use Sinclear\Api\Controllers\UserWeatherLocationController;
use Sinclear\Api\Controllers\UserActivityController;
use Sinclear\Api\Controllers\OnFireController;
use Sinclear\Api\Controllers\DavTokenController;
use Sinclear\Api\Controllers\ExternalDataController;
use Sinclear\Api\Controllers\BowlingController;
use Sinclear\Api\Controllers\GameAccountController;
use Sinclear\Api\Controllers\GameStatsController;
use Sinclear\Api\Controllers\ArcadeGameController;
use Sinclear\Api\Controllers\LicensePlateController;
use Sinclear\Api\Controllers\ColorHuntController;
use Sinclear\Api\Controllers\ArcadeDailyController;
use Sinclear\Api\Controllers\ArcadeProgressController;
use Sinclear\Api\Controllers\ArcadeSessionController;
use Sinclear\Api\Controllers\ArcadeScoreController;
use Sinclear\Api\Middleware\ArcadeSessionMiddleware;
use Sinclear\Api\Middleware\AdminMiddleware;
use Sinclear\Api\Middleware\AdminApiMiddleware;
use Sinclear\Api\Middleware\CentrifugoProxyMiddleware;
use Sinclear\Api\Repository\CalendarEventRepository;
use Sinclear\Api\Repository\ChatConversationRepository;
use Sinclear\Api\Repository\ChatParticipantRepository;
use Sinclear\Api\Repository\DirectMessageRepository;
use Sinclear\Api\Repository\DirectMessageAttachmentRepository;
use Sinclear\Api\Repository\LocationSharingSessionRepository;
use Sinclear\Api\Repository\LocationSharingRecipientRepository;
use Sinclear\Api\Repository\LocationSharingLocationRepository;
use Sinclear\Api\Repository\RecipeRepository;
use Sinclear\Api\Repository\RecipeBookmarkRepository;
use Sinclear\Api\Repository\RecipeIngredientRepository;
use Sinclear\Api\Repository\RecipeReviewRepository;
use Sinclear\Api\Repository\RecipeStepRepository;
use Sinclear\Api\Repository\ContactInfoRepository;
use Sinclear\Api\Repository\ContactInfoUpdateRepository;
use Sinclear\Api\Repository\SocialInfoRepository;
use Sinclear\Api\Repository\SocialInfoUpdateRepository;
use Sinclear\Api\Repository\CloseFriendRepository;
use Sinclear\Api\Repository\UserActivityRepository;
use Sinclear\Api\Repository\OnFireRepository;
use Sinclear\Api\Repository\UserUpdateRepository;
use Sinclear\Api\Security\Policy\UserPolicy;
use Sinclear\Api\Security\Policy\AdminPolicy;
use Sinclear\Api\Services\UserService;
use Sinclear\Api\Services\AdminAuditService;
use Sinclear\Api\Services\UserPreferenceService;
use Sinclear\Api\Services\UserActivityService;
use Sinclear\Api\Services\OnFireService;
use Sinclear\Api\Middleware\AuthenticationMiddleware;
use Sinclear\Api\Middleware\CorsMiddleware;
use Sinclear\Api\Middleware\LoginThrottleMiddleware;
use Sinclear\Api\Middleware\RequireHttpsMiddleware;
use Sinclear\Api\Middleware\SecurityHeadersMiddleware;
use Sinclear\Api\Middleware\LaMetricTokenMiddleware;
use Sinclear\Api\Middleware\McpApiKeyMiddleware;
use Sinclear\Api\Repository\JtiBlacklistRepository;
use Sinclear\Api\Repository\OtpTokenRepository;
use Sinclear\Api\Repository\RefreshTokenRepository;
use Sinclear\Api\Repository\EventRelationRepository;
use Sinclear\Api\Repository\DiscoverBookmarkRepository;
use Sinclear\Api\Repository\DiscoverGastronomyRepository;
use Sinclear\Api\Repository\DiscoverPlaceRepository;
use Sinclear\Api\Repository\DiscoverPlaceSubmissionRepository;
use Sinclear\Api\Repository\DiscoverReviewRepository;
use Sinclear\Api\Repository\FeedbackSuggestionRepository;
use Sinclear\Api\Repository\FeedbackVoteRepository;
use Sinclear\Api\Repository\FeedbackCommentRepository;
use Sinclear\Api\Repository\PollRepository;
use Sinclear\Api\Repository\PollQuestionRepository;
use Sinclear\Api\Repository\PollOptionRepository;
use Sinclear\Api\Repository\PollInviteRepository;
use Sinclear\Api\Repository\PollResponseRepository;
use Sinclear\Api\Repository\PollAnswerRepository;
use Sinclear\Api\Repository\PollAvailabilityVoteRepository;
use Sinclear\Api\Repository\PollVoteRepository;
use Sinclear\Api\Controllers\PollController;
use Sinclear\Api\Controllers\PollAppointmentController;
use Sinclear\Api\Controllers\PollVoteController;
use Sinclear\Api\Security\Policy\PollPolicy;
use Sinclear\Api\Services\Poll\PollAnswerValidator;
use Sinclear\Api\Services\PollService;
use Sinclear\Api\Services\PollFormService;
use Sinclear\Api\Services\PollAppointmentService;
use Sinclear\Api\Services\PollVoteService;
use Sinclear\Api\Services\PollNotificationService;
use Sinclear\Api\Support\PollAnonymity;
use Sinclear\Api\Repository\ModerationRequestRepository;
use Sinclear\Api\Repository\ForumRepository;
use Sinclear\Api\Repository\ForumMemberRepository;
use Sinclear\Api\Repository\FeedPostRepository;
use Sinclear\Api\Repository\FeedPostVoteRepository;
use Sinclear\Api\Repository\FeedPostCommentRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Repository\UserPreferenceRepository;
use Sinclear\Api\Repository\UserWeatherLocationRepository;
use Sinclear\Api\Services\UserWeatherLocationService;
use Sinclear\Api\Repository\TravelAccommodationRepository;
use Sinclear\Api\Repository\TravelEventRepository;
use Sinclear\Api\Repository\TravelRelationRepository;
use Sinclear\Api\Repository\TravelTicketRepository;
use Sinclear\Api\Repository\TravelTripRepository;
use Sinclear\Api\Repository\TravelChatRepository;
use Sinclear\Api\Repository\PtStationRepository;
use Sinclear\Api\Repository\PtJourneyRepository;
use Sinclear\Api\Repository\SubscriptionRepository;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Repository\StoryOverlayRepository;
use Sinclear\Api\Repository\StoryReactionRepository;
use Sinclear\Api\Repository\PhotoRepository;
use Sinclear\Api\Repository\TravelTripSubscriptionRepository;
use Sinclear\Api\Repository\TravelPlanMemberRepository;
use Sinclear\Api\Repository\TravelPlanTopicRepository;
use Sinclear\Api\Repository\TravelPlanDateOptionRepository;
use Sinclear\Api\Repository\TravelPlanDateResponseRepository;
use Sinclear\Api\Repository\TravelPlanTransportRepository;
use Sinclear\Api\Repository\TravelPlanAccommodationOptionRepository;
use Sinclear\Api\Repository\TravelPlanEventRepository;
use Sinclear\Api\Repository\TravelPlanEventInterestRepository;
use Sinclear\Api\Repository\McpApiKeyRepository;
use Sinclear\Api\Repository\LaMetricTokenRepository;
use Sinclear\Api\Repository\DavTokenRepository;
use Sinclear\Api\Repository\ExternalDataCacheRepository;
use Sinclear\Api\Repository\BowlingRepository;
use Sinclear\Api\Repository\GameAccountRepository;
use Sinclear\Api\Repository\ArcadeGameRepository;
use Sinclear\Api\Repository\LicensePlateCountryRepository;
use Sinclear\Api\Repository\LicensePlateCatalogRepository;
use Sinclear\Api\Repository\LicensePlateCatchRepository;
use Sinclear\Api\Repository\LicensePlateUserSettingRepository;
use Sinclear\Api\Repository\ColorHuntRepository;
use Sinclear\Api\Repository\ArcadeDailyAttemptRepository;
use Sinclear\Api\Repository\ArcadeDailyChallengeRepository;
use Sinclear\Api\Repository\ArcadeProgressRepository;
use Sinclear\Api\Repository\AnnouncementRepository;
use Sinclear\Api\Repository\ArcadeSessionRepository;
use Sinclear\Api\Repository\ArcadeScoreRepository;
use Sinclear\Api\Repository\AdminAuditLogRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Services\CalendarEventService;
use Sinclear\Api\Services\CalendarFeedService;
use Sinclear\Api\Services\DirectMessageService;
use Sinclear\Api\Services\LocationSharingService;
use Sinclear\Api\Services\TravelService;
use Sinclear\Api\Services\TripMemoryService;
use Sinclear\Api\Services\TravelChatService;
use Sinclear\Api\Services\TravelNotificationService;
use Sinclear\Api\Services\TravelPlanningService;
use Sinclear\Api\Services\TravelPlanningNotificationService;
use Sinclear\Api\Security\Policy\TravelPolicy;
use Sinclear\Api\Security\Policy\TravelPlanningPolicy;
use Sinclear\Api\Services\PtService;
use Sinclear\Api\Controllers\PtController;
use Sinclear\Api\Services\SubscriptionService;
use Sinclear\Api\Security\Policy\CalendarEventPolicy;
use Sinclear\Api\Security\Policy\DirectMessagePolicy;
use Sinclear\Api\Security\Policy\LocationSharingPolicy;
use Sinclear\Api\Security\Policy\ExplorePolicy;
use Sinclear\Api\Security\Policy\FeedbackPolicy;
use Sinclear\Api\Security\Policy\RecipePolicy;
use Sinclear\Api\Security\Policy\ForumPolicy;
use Sinclear\Api\Security\Policy\ReviewPolicy;
use Sinclear\Api\Security\Policy\SubscriptionPolicy;
use Sinclear\Api\Security\Policy\StoryPolicy;
use Sinclear\Api\Services\Auth\DiscordOAuthService;
use Sinclear\Api\Services\Auth\OtpService;
use Sinclear\Api\Services\Auth\TokenService;
use Sinclear\Api\Services\ExploreService;
use Sinclear\Api\Services\FeedbackService;
use Sinclear\Api\Services\ModerationRequestService;
use Sinclear\Api\Services\PlaceSubmissionService;
use Sinclear\Api\Services\StoryOverlayService;
use Sinclear\Api\Services\StoryReactionService;
use Sinclear\Api\Services\ForumService;
use Sinclear\Api\Services\NominatimCache;
use Sinclear\Api\Services\NominatimRateLimiter;
use Sinclear\Api\Services\ProfileService;
use Sinclear\Api\Services\Mcp\DocumentationProvider;
use Sinclear\Api\Services\Mcp\McpServer;
use Sinclear\Api\Services\LaMetricSummaryService;
use Sinclear\Api\Services\LaMetricTokenService;
use Sinclear\Api\Services\McpApiKeyService;
use Sinclear\Api\Services\DavTokenService;
use Sinclear\Api\Services\RecipeService;
use Sinclear\Api\Services\ExternalDataService;
use Sinclear\Api\Services\UnsplashService;
use Sinclear\Api\Services\ExternalDataLocationService;
use Sinclear\Api\Services\GameAccountService;
use Sinclear\Api\Services\GameStatsService;
use Sinclear\Api\Services\Bowling\BowlingScoreCalculator;
use Sinclear\Api\Services\BowlingService;
use Sinclear\Api\Services\Games\Deadlock\DeadlockClient;
use Sinclear\Api\Services\Games\Deadlock\DeadlockIntegration;
use Sinclear\Api\Services\Games\Siege\SiegeClient;
use Sinclear\Api\Services\Games\Siege\SiegeIntegration;
use Sinclear\Api\Services\Games\Siege\SiegeQuotaGuard;
use Sinclear\Api\Services\Games\GameRegistry;
use Sinclear\Api\Services\Games\GameStatsCache;
use Sinclear\Api\Services\Games\Minecraft\MinecraftClient;
use Sinclear\Api\Services\Games\Minecraft\MinecraftIntegration;
use Sinclear\Api\Services\Games\Minecraft\MinecraftProfileResolver;
use Sinclear\Api\Security\Policy\BowlingPolicy;
use Sinclear\Api\Security\Policy\GameAccountPolicy;
use Sinclear\Api\Security\Policy\ArcadePolicy;
use Sinclear\Api\Security\Policy\LicensePlatePolicy;
use Sinclear\Api\Security\Policy\ColorHuntPolicy;
use Sinclear\Api\Security\Policy\AnnouncementPolicy;
use Sinclear\Api\Services\ArcadeGameService;
use Sinclear\Api\Services\LicensePlateService;
use Sinclear\Api\Services\LicensePlateAdminService;
use Sinclear\Api\Services\ColorHuntColorAnalyzer;
use Sinclear\Api\Services\ColorHuntService;
use Sinclear\Api\Services\ArcadeDailyService;
use Sinclear\Api\Services\ArcadeProgressService;
use Sinclear\Api\Services\AnnouncementService;
use Sinclear\Api\Services\ArcadeSessionService;
use Sinclear\Api\Services\ArcadeScoreService;
use Sinclear\Api\Services\ReviewService;
use Sinclear\Api\Services\RateLimiter;
use Sinclear\Api\Services\ImageService;
use Sinclear\Api\Services\MediaService;
use Sinclear\Api\Controllers\MediaController;
use Sinclear\Api\Middleware\MediaQualityMiddleware;
use Sinclear\Api\Services\Centrifugo\CentrifugoClient;
use Sinclear\Api\Services\Centrifugo\CentrifugoTokenService;
use Sinclear\Api\Services\Centrifugo\ChatEventPublisher;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;
use Sinclear\Api\Controllers\MinecraftIngestController;
use Sinclear\Api\Controllers\MinecraftSessionController;
use Sinclear\Api\Controllers\MinecraftAdvancementController;
use Sinclear\Api\Controllers\MinecraftStatsController;
use Sinclear\Api\Middleware\MinecraftIngestMiddleware;
use Sinclear\Api\Middleware\MinecraftChatMiddleware;
use Sinclear\Api\Repository\MinecraftOverviewRepository;
use Sinclear\Api\Repository\MinecraftPlayerRepository;
use Sinclear\Api\Repository\MinecraftSessionRepository;
use Sinclear\Api\Repository\MinecraftAdvancementRepository;
use Sinclear\Api\Repository\MinecraftSnapshotRepository;
use Sinclear\Api\Repository\MinecraftStatRepository;
use Sinclear\Api\Security\Policy\MinecraftIngestPolicy;
use Sinclear\Api\Security\Policy\MinecraftChatPolicy;
use Sinclear\Api\Security\Policy\MinecraftStatsPolicy;
use Sinclear\Api\Services\Minecraft\MinecraftIngestService;
use Sinclear\Api\Services\Minecraft\MinecraftChatService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionIngestService;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementIngestService;
use Sinclear\Api\Services\Minecraft\MinecraftActivityService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionService;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementService;
use Sinclear\Api\Services\Minecraft\MinecraftSessionValidator;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementValidator;
use Sinclear\Api\Services\Minecraft\MinecraftOverviewService;
use Sinclear\Api\Services\Minecraft\MinecraftReleaseWatcher;
use Sinclear\Api\Services\Minecraft\MinecraftServerAddresses;
use Sinclear\Api\Services\Minecraft\MinecraftSnapshotValidator;
use function DI\autowire;
use function DI\create;
use function DI\get;

return [
    Settings::class => function (): Settings {
        $settingsArray = require __DIR__ . '/settings.php';
        return new Settings(...$settingsArray);
    },

    LoggerInterface::class => function (ContainerInterface $c): LoggerInterface {
        $settings = $c->get(Settings::class);
        $logger = new Logger('sinclear-api');
        $logger->pushProcessor(new UidProcessor());

        $logLevel = $settings->app['debug'] ? Logger::DEBUG : Logger::INFO;
        $logger->pushHandler(new StreamHandler(
            __DIR__ . '/../var/log/app.log',
            $logLevel,
        ));
        // ERROR-Eintraege zusaetzlich nach PHPs error_log (Hosting-Log)
        // spiegeln, damit Fehler auch ohne Zugriff auf var/log/app.log
        // sichtbar sind.
        $logger->pushHandler(new ErrorLogHandler(
            ErrorLogHandler::OPERATING_SYSTEM,
            Logger::ERROR,
            true,
            true,
        ));

        return $logger;
    },

    PDO::class => function (ContainerInterface $c): PDO {
        $settings = $c->get(Settings::class);
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $settings->db['host'],
            $settings->db['port'],
            $settings->db['name'],
        );

        $pdo = new PDO($dsn, $settings->db['user'], $settings->db['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $pdo->exec("SET time_zone = '+00:00'");

        return $pdo;
    },

    MailerInterface::class => function (ContainerInterface $c): MailerInterface {
        $settings = $c->get(Settings::class);

        $transport = new EsmtpTransport(
            $settings->smtp['host'],
            $settings->smtp['port'],
        );

        if (!empty($settings->smtp['user'])) {
            $transport->setUsername($settings->smtp['user']);
            $transport->setPassword($settings->smtp['password']);
        }

        return new Mailer($transport);
    },

    RateLimiter::class => autowire(),
    ImageService::class => autowire(),
    MediaService::class => autowire(),
    MediaController::class => autowire(),
    MediaQualityMiddleware::class => autowire(),

    UserRepository::class => autowire(),
    OtpTokenRepository::class => autowire(),
    RefreshTokenRepository::class => autowire(),
    JtiBlacklistRepository::class => autowire(),

    OtpService::class => function (ContainerInterface $c): OtpService {
        $settings = $c->get(Settings::class);
        return new OtpService(
            otpTokenRepo: $c->get(OtpTokenRepository::class),
            mailer: $c->get(MailerInterface::class),
            fromAddress: $settings->smtp['from'],
        );
    },

    TokenService::class => autowire(),
    DiscordOAuthService::class => autowire(),

    AuthController::class => autowire(),
    ExploreController::class => autowire(),

    DiscoverPlaceRepository::class => autowire(),
    DiscoverBookmarkRepository::class => autowire(),
    DiscoverGastronomyRepository::class => autowire(),
    DiscoverReviewRepository::class => autowire(),

    ExploreService::class => autowire(),
    ExplorePolicy::class => autowire(),

    DiscoverPlaceSubmissionRepository::class => autowire(),
    PlaceSubmissionService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    PlaceSubmissionController::class => autowire(),
    ReviewPolicy::class => autowire(),
    ReviewService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    ReviewController::class => autowire(),

    RecipeRepository::class => autowire(),
    RecipeBookmarkRepository::class => autowire(),
    RecipeIngredientRepository::class => autowire(),
    RecipeReviewRepository::class => autowire(),
    RecipeStepRepository::class => autowire(),
    RecipePolicy::class => autowire(),
    RecipeService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    RecipeController::class => autowire(),

    FeedbackSuggestionRepository::class => autowire(),
    FeedbackVoteRepository::class => autowire(),
    FeedbackCommentRepository::class => autowire(),
    FeedbackPolicy::class => autowire(),
    FeedbackService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    FeedbackController::class => autowire(),

    ModerationRequestRepository::class => autowire(),
    ModerationRequestService::class => autowire(),
    ModerationDeletionService::class => autowire(),
    ModerationRequestController::class => autowire(),

    PollRepository::class => autowire(),
    PollQuestionRepository::class => autowire(),
    PollOptionRepository::class => autowire(),
    PollInviteRepository::class => autowire(),
    PollResponseRepository::class => autowire(),
    PollAnswerRepository::class => autowire(),
    PollAvailabilityVoteRepository::class => autowire(),
    PollVoteRepository::class => autowire(),

    PollAnonymity::class => function (ContainerInterface $c): PollAnonymity {
        $settings = $c->get(Settings::class);
        return new PollAnonymity((string) ($settings->polls['anonymity_secret'] ?? ''));
    },

    PollAnswerValidator::class => autowire(),
    PollPolicy::class => autowire(),
    PollNotificationService::class => autowire(),
    PollService::class => autowire(),
    PollFormService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    PollAppointmentService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    PollVoteService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    PollController::class => autowire(),
    PollAppointmentController::class => autowire(),
    PollVoteController::class => autowire(),

    ForumRepository::class => autowire(),
    ForumMemberRepository::class => autowire(),
    FeedPostRepository::class => autowire(),
    FeedPostVoteRepository::class => autowire(),
    FeedPostCommentRepository::class => autowire(),
    ForumPolicy::class => autowire(),
    ForumService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    ForumController::class => autowire(),

    \Sinclear\Api\Repository\NotificationRepository::class => autowire(),
    \Sinclear\Api\Repository\PushSubscriptionRepository::class => autowire(),
    \Sinclear\Api\Repository\NotificationPreferenceRepository::class => autowire(),
    \Sinclear\Api\Services\NotificationPreferenceService::class => autowire(),

    ChatConversationRepository::class => autowire(),
    ChatParticipantRepository::class => autowire(),
    DirectMessageRepository::class => autowire(),
    DirectMessageAttachmentRepository::class => autowire(),
    DirectMessagePolicy::class => autowire(),
    DirectMessageService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    \Sinclear\Api\Repository\MessageReactionRepository::class => autowire(),
    \Sinclear\Api\Services\MessageReactionService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    ChatController::class => function (ContainerInterface $c): ChatController {
        $settings = $c->get(Settings::class);
        return new ChatController(
            service: $c->get(DirectMessageService::class),
            policy: $c->get(DirectMessagePolicy::class),
            tokenService: $c->get(CentrifugoTokenService::class),
            centrifugoWsUrl: $settings->centrifugo['ws_url'],
        );
    },

    CentrifugoProxyController::class => autowire()
        ->constructorParameter('doomlingsMatchRepo', get(\Sinclear\Api\Repository\DoomlingsMatchRepository::class)),
    CentrifugoProxyMiddleware::class => function (ContainerInterface $c): CentrifugoProxyMiddleware {
        $settings = $c->get(Settings::class);
        return new CentrifugoProxyMiddleware(
            proxyKey: $settings->centrifugo['proxy_key'],
        );
    },

    \Minishlink\WebPush\WebPush::class => function (ContainerInterface $c): \Minishlink\WebPush\WebPush {
        $settings = $c->get(Settings::class);
        $vapid = $settings->vapid;

        if (empty($vapid['public_key']) || empty($vapid['private_key'])) {
            throw new \RuntimeException('VAPID keys not configured');
        }

        return new \Minishlink\WebPush\WebPush(
            auth: [
                'VAPID' => [
                    'subject' => $vapid['subject'],
                    'publicKey' => $vapid['public_key'],
                    'privateKey' => $vapid['private_key'],
                ],
            ],
            client: new \GuzzleHttp\Client(['timeout' => 30]),
            requestFactory: new \GuzzleHttp\Psr7\HttpFactory(),
            streamFactory: new \GuzzleHttp\Psr7\HttpFactory(),
        );
    },

    \Sinclear\Api\Services\FcmPushService::class => function (ContainerInterface $c): \Sinclear\Api\Services\FcmPushService {
        $settings = $c->get(Settings::class);
        $fcm = $settings->fcm;

        return new \Sinclear\Api\Services\FcmPushService(
            pushSubRepo: $c->get(\Sinclear\Api\Repository\PushSubscriptionRepository::class),
            logger: $c->get(\Psr\Log\LoggerInterface::class),
            projectId: trim((string) ($fcm['project_id'] ?? '')),
            clientEmail: trim((string) ($fcm['client_email'] ?? '')),
            privateKey: trim((string) ($fcm['private_key'] ?? '')),
            httpClient: $c->get(\GuzzleHttp\Client::class),
        );
    },

    \Sinclear\Api\Services\NotificationService::class => function (ContainerInterface $c): \Sinclear\Api\Services\NotificationService {
        $settings = $c->get(Settings::class);
        $vapid = $settings->vapid;

        $webPush = null;
        if (!empty($vapid['public_key']) && !empty($vapid['private_key'])) {
            $webPush = $c->get(\Minishlink\WebPush\WebPush::class);
        }

        return new \Sinclear\Api\Services\NotificationService(
            notificationRepo: $c->get(\Sinclear\Api\Repository\NotificationRepository::class),
            pushSubRepo: $c->get(\Sinclear\Api\Repository\PushSubscriptionRepository::class),
            preferenceService: $c->get(\Sinclear\Api\Services\NotificationPreferenceService::class),
            webPush: $webPush,
            httpClient: $c->get(\GuzzleHttp\Client::class),
            logger: $c->get(\Psr\Log\LoggerInterface::class),
            fcmPush: $c->get(\Sinclear\Api\Services\FcmPushService::class),
        );
    },

    \Sinclear\Api\Controllers\NotificationController::class => autowire(),

    CentrifugoClient::class => function (ContainerInterface $c): CentrifugoClient {
        $settings = $c->get(Settings::class);
        $logger = $c->get(\Psr\Log\LoggerInterface::class);

        $enabled = $settings->centrifugo['enabled'];
        if ($enabled && ($settings->centrifugo['api_url'] === '' || $settings->centrifugo['api_key'] === '')) {
            $logger->warning('[CENTRIFUGO] enabled but api_url/api_key missing – disabling');
            $enabled = false;
        }

        return new CentrifugoClient(
            apiKey: $settings->centrifugo['api_key'],
            apiUrl: $settings->centrifugo['api_url'],
            timeout: $settings->centrifugo['timeout'],
            enabled: $enabled,
            logger: $logger,
            httpClient: new Client(['timeout' => $settings->centrifugo['timeout']]),
        );
    },

    \Sinclear\Api\Services\Centrifugo\CentrifugoClientInterface::class => function (ContainerInterface $c): \Sinclear\Api\Services\Centrifugo\CentrifugoClientInterface {
        return $c->get(CentrifugoClient::class);
    },

    CentrifugoTokenService::class => function (ContainerInterface $c): CentrifugoTokenService {
        $settings = $c->get(Settings::class);
        return new CentrifugoTokenService(
            hmacSecret: $settings->centrifugo['hmac_secret'],
            tokenTtl: $settings->centrifugo['token_ttl'],
            issuer: $settings->centrifugo['issuer'],
            audience: $settings->centrifugo['audience'],
        );
    },

    ChatEventPublisher::class => function (ContainerInterface $c): ChatEventPublisher {
        return new ChatEventPublisher(
            client: $c->get(CentrifugoClient::class),
            logger: $c->get(\Psr\Log\LoggerInterface::class),
        );
    },

    NominatimRateLimiter::class => autowire(),
    NominatimCache::class => autowire(),

    ClientInterface::class => fn(): ClientInterface => new Client(['timeout' => 15]),

    TravelTripRepository::class => autowire(),
    TravelEventRepository::class => autowire(),
    TravelAccommodationRepository::class => autowire(),
    TravelRelationRepository::class => autowire(),
    EventRelationRepository::class => autowire(),
    TravelTicketRepository::class => autowire(),
    TravelTripSubscriptionRepository::class => autowire(),
    TravelChatRepository::class => autowire(),

    TravelService::class => autowire(),
    TripMemoryService::class => autowire(),
    TravelChatService::class => autowire(),
    TravelPolicy::class => autowire(),
    TravelNotificationService::class => autowire(),
    TravelController::class => autowire(),

    TravelPlanMemberRepository::class => autowire(),
    TravelPlanTopicRepository::class => autowire(),
    TravelPlanDateOptionRepository::class => autowire(),
    TravelPlanDateResponseRepository::class => autowire(),
    TravelPlanTransportRepository::class => autowire(),
    TravelPlanAccommodationOptionRepository::class => autowire(),
    TravelPlanEventRepository::class => autowire(),
    TravelPlanEventInterestRepository::class => autowire(),
    TravelPlanningPolicy::class => autowire(),
    TravelPlanningNotificationService::class => autowire(),
    TravelPlanningService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    TravelPlanningController::class => autowire(),

    PtStationRepository::class => autowire(),
    PtJourneyRepository::class => autowire(),
    PtService::class => autowire(),
    PtController::class => autowire(),

    \Sinclear\Api\Services\Cron\CronScheduler::class => autowire(),

    CalendarEventRepository::class => autowire(),
    CalendarEventService::class => autowire(),
    CalendarFeedService::class => autowire(),
    CalendarEventController::class => autowire(),
    CalendarEventPolicy::class => autowire(),

    LocationSharingSessionRepository::class => autowire(),
    LocationSharingRecipientRepository::class => autowire(),
    LocationSharingLocationRepository::class => autowire(),
    LocationSharingPolicy::class => autowire(),
    LocationSharingService::class => autowire(),
    LocationSharingController::class => autowire(),
    LocationSharingIngressController::class => autowire(),

    ContactInfoRepository::class => autowire(),
    ContactInfoUpdateRepository::class => autowire(),
    SocialInfoRepository::class => autowire(),
    SocialInfoUpdateRepository::class => autowire(),
    CloseFriendRepository::class => autowire(),

    UserUpdateRepository::class => autowire(),
    UserPreferenceRepository::class => autowire(),

    UserWeatherLocationRepository::class => autowire(),
    UserWeatherLocationService::class => autowire(),
    UserWeatherLocationController::class => autowire(),

    UserPolicy::class => autowire(),
    UserService::class => autowire(),
    UserController::class => autowire(),

    ProfileService::class => autowire(),
    ProfileController::class => autowire(),

    UserPreferenceService::class => autowire(),
    UserPreferenceController::class => autowire(),

    RequireHttpsMiddleware::class => create(),
    SecurityHeadersMiddleware::class => create(),

    CorsMiddleware::class => function (ContainerInterface $c): CorsMiddleware {
        $settings = $c->get(Settings::class);
        return new CorsMiddleware(
            allowedOrigins: $settings->cors['allowed_origins'],
            logger: $c->get(LoggerInterface::class),
        );
    },

    LoginThrottleMiddleware::class => function (ContainerInterface $c): LoginThrottleMiddleware {
        $settings = $c->get(Settings::class);
        return new LoginThrottleMiddleware(
            rateLimiter: $c->get(RateLimiter::class),
            maxRequests: $settings->rate_limit['auth_requests'],
            windowSeconds: $settings->rate_limit['auth_window'],
        );
    },

    AuthenticationMiddleware::class => function (ContainerInterface $c): AuthenticationMiddleware {
        return new AuthenticationMiddleware(
            tokenService: $c->get(TokenService::class),
            required: true,
            activityService: $c->get(UserActivityService::class),
        );
    },

    'auth.optional' => function (ContainerInterface $c): AuthenticationMiddleware {
        return new AuthenticationMiddleware(
            tokenService: $c->get(TokenService::class),
            required: false,
            activityService: $c->get(UserActivityService::class),
        );
    },

    AuthenticatedUser::class => null,

    AdminMiddleware::class => create(),

    AdminController::class => autowire(),

    // Admin-JSON-API (`/admin-api/*`) — JWT-basiert, getrennt vom session-basierten
    // HTML-Dashboard. Lesen = normaler Access-Token mit isAdmin; Schreiben =
    // kurzlebiger Step-up-Admin-Token (scope='admin').
    'admin.api.read' => function (ContainerInterface $c): AdminApiMiddleware {
        return new AdminApiMiddleware(
            tokenService: $c->get(TokenService::class),
            requireElevated: false,
        );
    },
    'admin.api.write' => function (ContainerInterface $c): AdminApiMiddleware {
        return new AdminApiMiddleware(
            tokenService: $c->get(TokenService::class),
            requireElevated: true,
        );
    },

    AdminPolicy::class => autowire(),
    AdminAuditLogRepository::class => autowire(),
    AdminAuditService::class => autowire(),

    AdminApiAuthController::class => autowire(),
    AdminApiDashboardController::class => autowire(),
    AdminApiUserController::class => autowire(),
    AdminApiTravelController::class => autowire(),
    AdminApiForumController::class => autowire(),
    AdminApiSubscriptionController::class => autowire(),
    AdminApiPollController::class => autowire(),
    AdminApiSubmissionController::class => autowire(),
    AdminApiModerationRequestController::class => autowire(),
    AdminApiNotificationController::class => autowire(),
    AdminApiArcadeController::class => autowire(),
    AdminApiAnnouncementController::class => autowire(),
    AdminApiRecipeController::class => autowire(),
    AdminApiExternalDataCacheController::class => autowire(),
    AdminApiExploreController::class => autowire(),
    AdminApiFeedbackController::class => autowire(),
    AdminApiCalendarController::class => autowire(),
    AdminApiStoryController::class => autowire(),
    AdminApiChatController::class => autowire(),

    AdminUserService::class => autowire(),

    UserActivityRepository::class => autowire(),
    UserActivityService::class => autowire(),
    OnFireRepository::class => autowire(),
    OnFireService::class => function (ContainerInterface $c): OnFireService {
        return new OnFireService(
            $c->get(OnFireRepository::class),
            $c->has(\Sinclear\Api\Services\Centrifugo\CentrifugoClientInterface::class)
                ? $c->get(\Sinclear\Api\Services\Centrifugo\CentrifugoClientInterface::class)
                : null,
            $c->get(LoggerInterface::class),
        );
    },
    OnFireController::class => autowire(),
    AdminApiOnFireController::class => autowire(),
    UserActivityController::class => autowire(),

    SubscriptionRepository::class => autowire(),
    SubscriptionService::class => autowire(),
    SubscriptionController::class => autowire(),
    SubscriptionPolicy::class => autowire(),

    StoryRepository::class => autowire(),
    StoryOverlayRepository::class => autowire(),
    StoryOverlayService::class => autowire(),
    StoryReactionRepository::class => autowire(),
    StoryReactionService::class => autowire(),
    StoryPolicy::class => autowire(),
    StoryController::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),

    PhotoRepository::class => autowire(),
    UnsplashService::class => autowire(),
    PhotoController::class => autowire(),

    AppController::class => function (ContainerInterface $c): AppController {
        $settings = $c->get(Settings::class);
        return new AppController(
            downloadsBaseUrl: $settings->downloads['base_url'],
            logger: $c->get(LoggerInterface::class),
        );
    },

    DocumentationProvider::class => autowire(),
    McpServer::class => autowire(),
    McpController::class => autowire(),

    McpApiKeyRepository::class => autowire(),
    McpApiKeyService::class => autowire(),
    McpApiKeyMiddleware::class => autowire(),

    LaMetricController::class => autowire(),
    LaMetricTokenRepository::class => autowire(),
    LaMetricTokenService::class => autowire(),
    LaMetricTokenMiddleware::class => autowire(),
    LaMetricSummaryService::class => autowire(),

    DavTokenRepository::class => autowire(),
    DavTokenService::class => autowire(),
    DavTokenController::class => autowire(),

    ExternalDataCacheRepository::class => autowire(),
    ExternalDataService::class => autowire(),
    ExternalDataLocationService::class => autowire(),
    ExternalDataController::class => autowire(),

    GameAccountRepository::class => autowire(),
    GameAccountService::class => autowire(),
    GameAccountPolicy::class => autowire(),
    GameAccountController::class => autowire(),

    ArcadeGameRepository::class => autowire(),
    ArcadeSessionRepository::class => autowire(),
    ArcadeScoreRepository::class => autowire(),
    ArcadeProgressRepository::class => autowire(),
    ArcadeDailyChallengeRepository::class => autowire(),
    ArcadeDailyAttemptRepository::class => autowire(),
    ArcadeGameService::class => autowire(),
    ArcadeSessionService::class => autowire(),
    ArcadeScoreService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    ArcadeProgressService::class => autowire(),
    ArcadeDailyService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    ArcadePolicy::class => autowire(),

    AnnouncementRepository::class => autowire(),
    AnnouncementService::class => autowire(),
    AnnouncementPolicy::class => autowire(),
    AnnouncementController::class => autowire(),
    ArcadeSessionMiddleware::class => autowire(),
    ArcadeGameController::class => autowire(),

    // Kennzeichensammler (Flutter-natives Arcade-Spiel)
    LicensePlateCountryRepository::class => autowire(),
    LicensePlateCatalogRepository::class => autowire(),
    LicensePlateCatchRepository::class => autowire(),
    LicensePlateUserSettingRepository::class => autowire(),
    LicensePlatePolicy::class => autowire(),
    LicensePlateService::class => autowire()
        ->constructorParameter('onFireService', get(OnFireService::class))
        ->constructorParameter('notificationService', get(NotificationService::class))
        ->constructorParameter('plateRecognizerApiKey', fn (ContainerInterface $c): string => (string) ($c->get(Settings::class)->arcade['plate_recognizer_api_key'] ?? ''))
        ->constructorParameter('plateRecognizerBaseUrl', fn (ContainerInterface $c): string => (string) ($c->get(Settings::class)->arcade['plate_recognizer_base_url'] ?? 'https://api.platerecognizer.com/v1/plate-reader/')),
    LicensePlateAdminService::class => autowire(),
    LicensePlateController::class => autowire(),

    // Color Hunt (Flutter-natives Arcade-Spiel)
    ColorHuntRepository::class => autowire(),
    ColorHuntColorAnalyzer::class => autowire(),
    ColorHuntPolicy::class => autowire(),
    ColorHuntService::class => autowire()
        ->constructorParameter('onFireService', get(OnFireService::class)),
    ColorHuntController::class => autowire(),
    ArcadeSessionController::class => autowire(),
    ArcadeScoreController::class => autowire(),
    ArcadeProgressController::class => autowire(),
    ArcadeDailyController::class => autowire(),

    GameStatsCache::class => function (ContainerInterface $c): GameStatsCache {
        $settings = $c->get(Settings::class);
        return new GameStatsCache(
            cacheDir: __DIR__ . '/../var/cache/game-stats',
            ttl: (int) ($settings->games['cache_ttl'] ?? 3600),
        );
    },

    DeadlockClient::class => function (ContainerInterface $c): DeadlockClient {
        return new DeadlockClient(
            settings: $c->get(Settings::class),
            logger: $c->get(LoggerInterface::class),
        );
    },
    DeadlockIntegration::class => autowire(),

    SiegeQuotaGuard::class => function (ContainerInterface $c): SiegeQuotaGuard {
        $settings = $c->get(Settings::class);
        return new SiegeQuotaGuard(
            cache: $c->get(GameStatsCache::class),
            dailyBudget: (int) ($settings->games['siege_daily_budget'] ?? 155),
            reserve: (int) ($settings->games['siege_quota_reserve'] ?? 25),
        );
    },
    SiegeClient::class => function (ContainerInterface $c): SiegeClient {
        return new SiegeClient(
            settings: $c->get(Settings::class),
            logger: $c->get(LoggerInterface::class),
            quotaGuard: $c->get(SiegeQuotaGuard::class),
        );
    },
    SiegeIntegration::class => function (ContainerInterface $c): SiegeIntegration {
        return new SiegeIntegration(
            client: $c->get(SiegeClient::class),
            quotaGuard: $c->get(SiegeQuotaGuard::class),
            cache: $c->get(GameStatsCache::class),
            logger: $c->get(LoggerInterface::class),
            settings: $c->get(Settings::class),
        );
    },

    MinecraftClient::class => function (ContainerInterface $c): MinecraftClient {
        return new MinecraftClient(
            settings: $c->get(Settings::class),
            logger: $c->get(LoggerInterface::class),
        );
    },
    MinecraftProfileResolver::class => autowire(),
    MinecraftServerAddresses::class => function (ContainerInterface $c): MinecraftServerAddresses {
        $settings = $c->get(Settings::class);

        return new MinecraftServerAddresses((string) ($settings->minecraft['server_addresses'] ?? ''));
    },
    MinecraftIntegration::class => function (ContainerInterface $c): MinecraftIntegration {
        return new MinecraftIntegration(
            $c->get(MinecraftProfileResolver::class),
            $c->get(MinecraftPlayerRepository::class),
            $c->get(MinecraftStatRepository::class),
            $c->get(LoggerInterface::class),
            $c->get(MinecraftServerAddresses::class),
        );
    },

    GameRegistry::class => function (ContainerInterface $c): GameRegistry {
        return new GameRegistry([
            DeadlockIntegration::SLUG => $c->get(DeadlockIntegration::class),
            MinecraftIntegration::SLUG => $c->get(MinecraftIntegration::class),
            SiegeIntegration::SLUG => $c->get(SiegeIntegration::class),
        ]);
    },

    GameStatsService::class => autowire(),
    GameStatsController::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),

    BowlingRepository::class => autowire(),
    BowlingScoreCalculator::class => autowire(),
    BowlingPolicy::class => autowire(),
    BowlingService::class => autowire()
        ->constructorParameter('mediaService', get(MediaService::class))
        ->constructorParameter('notificationService', get(NotificationService::class)),
    BowlingController::class => autowire(),

    MinecraftSnapshotRepository::class => autowire(),
    MinecraftPlayerRepository::class => autowire(),
    MinecraftStatRepository::class => autowire(),
    MinecraftSessionRepository::class => autowire(),
    MinecraftAdvancementRepository::class => autowire(),
    MinecraftOverviewRepository::class => autowire(),
    MinecraftIngestService::class => autowire(),
    MinecraftSessionIngestService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    MinecraftAdvancementIngestService::class => autowire()->constructorParameter('onFireService', get(OnFireService::class)),
    MinecraftActivityService::class => autowire(),
    MinecraftSessionService::class => autowire(),
    MinecraftAdvancementService::class => autowire(),
    MinecraftReleaseWatcher::class => function (ContainerInterface $c): MinecraftReleaseWatcher {
        return new MinecraftReleaseWatcher(
            $c->get(Settings::class),
            $c->get(MailerInterface::class),
            $c->get(LoggerInterface::class),
        );
    },
    MinecraftOverviewService::class => function (ContainerInterface $c): MinecraftOverviewService {
        return new MinecraftOverviewService(
            $c->get(MinecraftOverviewRepository::class),
            $c->get(MinecraftServerAddresses::class),
        );
    },
    MinecraftIngestPolicy::class => autowire(),
    MinecraftStatsPolicy::class => autowire(),
    MinecraftIngestController::class => autowire(),
    MinecraftSessionController::class => autowire(),
    MinecraftAdvancementController::class => autowire(),
    MinecraftStatsController::class => autowire(),

    MinecraftSnapshotValidator::class => function (ContainerInterface $c): MinecraftSnapshotValidator {
        $settings = $c->get(Settings::class);
        return new MinecraftSnapshotValidator(
            maxPlayers: $settings->minecraft['max_players'],
            maxStatsPerPlayer: $settings->minecraft['max_stats_per_player'],
        );
    },
    MinecraftSessionValidator::class => function (ContainerInterface $c): MinecraftSessionValidator {
        $settings = $c->get(Settings::class);
        return new MinecraftSessionValidator(
            maxSessions: $settings->minecraft['max_players'],
            maxStatsPerSession: $settings->minecraft['max_stats_per_player'],
        );
    },
    MinecraftAdvancementValidator::class => function (ContainerInterface $c): MinecraftAdvancementValidator {
        $settings = $c->get(Settings::class);
        return new MinecraftAdvancementValidator(
            maxPlayers: $settings->minecraft['max_players'],
        );
    },

    MinecraftIngestMiddleware::class => function (ContainerInterface $c): MinecraftIngestMiddleware {
        $settings = $c->get(Settings::class);
        return new MinecraftIngestMiddleware(
            ingestKey: $settings->minecraft['ingest_key'],
            maxBodyBytes: $settings->minecraft['max_body_bytes'],
            rateLimitPerMinute: $settings->minecraft['rate_limit_per_minute'],
            invalidKeyRateLimitPerMinute: $settings->minecraft['invalid_key_rate_limit_per_minute'],
            rateLimiter: $c->get(RateLimiter::class),
            logger: $c->get(LoggerInterface::class),
        );
    },

    // Minecraft-Chat-Bridge (DM-Bridge ueber Centrifugo)
    MinecraftChatPolicy::class => autowire(),
    MinecraftChatController::class => autowire(),
    MinecraftChatService::class => function (ContainerInterface $c): MinecraftChatService {
        $settings = $c->get(Settings::class);
        $centrifugo = $settings->centrifugo;
        $centrifugoAvailable = (bool) ($centrifugo['enabled'] ?? false)
            && (string) ($centrifugo['hmac_secret'] ?? '') !== ''
            && (string) ($centrifugo['ws_url'] ?? '') !== '';

        return new MinecraftChatService(
            gameAccountRepo: $c->get(GameAccountRepository::class),
            userRepo: $c->get(UserRepository::class),
            preferenceService: $c->get(UserPreferenceService::class),
            tokenService: $c->get(CentrifugoTokenService::class),
            conversationRepo: $c->get(ChatConversationRepository::class),
            participantRepo: $c->get(ChatParticipantRepository::class),
            messageRepo: $c->get(DirectMessageRepository::class),
            messageService: $c->get(DirectMessageService::class),
            rateLimiter: $c->get(RateLimiter::class),
            centrifugoAvailable: $centrifugoAvailable,
            centrifugoWsUrl: (string) ($centrifugo['ws_url'] ?? ''),
            tokenTtl: (int) $settings->minecraft['chat_token_ttl'],
            sessionRateLimitPerMinute: (int) $settings->minecraft['chat_session_rate_limit_per_minute'],
        );
    },
    MinecraftChatMiddleware::class => function (ContainerInterface $c): MinecraftChatMiddleware {
        $settings = $c->get(Settings::class);
        return new MinecraftChatMiddleware(
            chatKey: $settings->minecraft['chat_key'],
            maxBodyBytes: $settings->minecraft['max_body_bytes'],
            rateLimitPerMinute: $settings->minecraft['chat_rate_limit_per_minute'],
            invalidKeyRateLimitPerMinute: $settings->minecraft['invalid_key_rate_limit_per_minute'],
            rateLimiter: $c->get(RateLimiter::class),
            logger: $c->get(LoggerInterface::class),
        );
    },

    \Sinclear\Api\Dav\IcsFactory::class => autowire(),
    \Sinclear\Api\Dav\VcardFactory::class => autowire(),
    \Sinclear\Api\Dav\DavDummyFactory::class => autowire(),
    \Sinclear\Api\Dav\DavServerFactory::class => autowire(),

    // Doomlings (1st Edition Base Game – Arcade + Karriere + Admin Pack ZIP)
    \Sinclear\Api\Repository\DoomlingsCardRepository::class => autowire(),
    \Sinclear\Api\Repository\DoomlingsMatchRepository::class => autowire(),
    \Sinclear\Api\Repository\DoomlingsTabletopRepository::class => autowire(),
    \Sinclear\Api\Security\Policy\DoomlingsPolicy::class => autowire(),
    \Sinclear\Api\Services\Centrifugo\DoomlingsEventPublisher::class => autowire(),
    \Sinclear\Api\Services\Doomlings\Engine\DoomlingsScoreCalculator::class => autowire(),
    \Sinclear\Api\Services\Doomlings\Engine\DoomlingsEngine::class => autowire(),
    \Sinclear\Api\Services\Doomlings\Engine\DoomlingsStateProjector::class => autowire(),
    \Sinclear\Api\Services\Doomlings\DoomlingsPackService::class => autowire(),
    \Sinclear\Api\Services\Doomlings\DoomlingsMatchService::class => autowire()
        ->constructorParameter('onFireService', get(OnFireService::class)),
    \Sinclear\Api\Services\Doomlings\DoomlingsTabletopService::class => autowire(),
    \Sinclear\Api\Controllers\DoomlingsController::class => autowire(),
    \Sinclear\Api\Controllers\AdminApi\AdminApiDoomlingsController::class => autowire(),
];
