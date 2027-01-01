<?php

use Psr\Container\ContainerInterface;
use Sinclear\Api\Controllers\AdminController;
use Sinclear\Api\Controllers\AdminApi\AdminApiArcadeController;
use Sinclear\Api\Controllers\AdminApi\AdminApiDoomlingsController;
use Sinclear\Api\Controllers\AdminApi\AdminApiLicensePlateController;
use Sinclear\Api\Controllers\AdminApi\AdminApiAnnouncementController;
use Sinclear\Api\Controllers\AdminApi\AdminApiAuthController;
use Sinclear\Api\Controllers\AdminApi\AdminApiCalendarController;
use Sinclear\Api\Controllers\AdminApi\AdminApiChatController;
use Sinclear\Api\Controllers\AdminApi\AdminApiDashboardController;
use Sinclear\Api\Controllers\AdminApi\AdminApiExploreController;
use Sinclear\Api\Controllers\AdminApi\AdminApiExternalDataCacheController;
use Sinclear\Api\Controllers\AdminApi\AdminApiFeedbackController;
use Sinclear\Api\Controllers\AdminApi\AdminApiForumController;
use Sinclear\Api\Controllers\AdminApi\AdminApiModerationRequestController;
use Sinclear\Api\Controllers\AdminApi\AdminApiNotificationController;
use Sinclear\Api\Controllers\AdminApi\AdminApiOnFireController;
use Sinclear\Api\Controllers\AdminApi\AdminApiPollController;
use Sinclear\Api\Controllers\AdminApi\AdminApiRecipeController;
use Sinclear\Api\Controllers\AdminApi\AdminApiStoryController;
use Sinclear\Api\Controllers\AdminApi\AdminApiSubmissionController;
use Sinclear\Api\Controllers\AdminApi\AdminApiSubscriptionController;
use Sinclear\Api\Controllers\AdminApi\AdminApiTravelController;
use Sinclear\Api\Controllers\AdminApi\AdminApiUserController;
use Sinclear\Api\Controllers\AppController;
use Sinclear\Api\Controllers\AnnouncementController;
use Sinclear\Api\Controllers\AuthController;
use Sinclear\Api\Controllers\CalendarEventController;
use Sinclear\Api\Controllers\CentrifugoProxyController;
use Sinclear\Api\Controllers\ChatController;
use Sinclear\Api\Controllers\PresenceController;
use Sinclear\Api\Controllers\ExploreController;
use Sinclear\Api\Controllers\FeedbackController;
use Sinclear\Api\Controllers\PlaceSubmissionController;
use Sinclear\Api\Controllers\ForumController;
use Sinclear\Api\Controllers\ProfileController;
use Sinclear\Api\Controllers\LocationSharingController;
use Sinclear\Api\Controllers\LocationSharingIngressController;
use Sinclear\Api\Controllers\LaMetricController;
use Sinclear\Api\Controllers\MediaController;
use Sinclear\Api\Controllers\McpController;
use Sinclear\Api\Controllers\ModerationRequestController;
use Sinclear\Api\Controllers\NotificationController;
use Sinclear\Api\Controllers\PollAppointmentController;
use Sinclear\Api\Controllers\PollController;
use Sinclear\Api\Controllers\PollVoteController;
use Sinclear\Api\Controllers\RecipeController;
use Sinclear\Api\Controllers\PtController;
use Sinclear\Api\Controllers\ReviewController;
use Sinclear\Api\Controllers\StoryController;
use Sinclear\Api\Controllers\PhotoController;
use Sinclear\Api\Controllers\SubscriptionController;
use Sinclear\Api\Controllers\TravelController;
use Sinclear\Api\Controllers\TravelPlanningController;
use Sinclear\Api\Controllers\UserController;
use Sinclear\Api\Controllers\UserPreferenceController;
use Sinclear\Api\Controllers\UserActivityController;
use Sinclear\Api\Controllers\OnFireController;
use Sinclear\Api\Controllers\UserWeatherLocationController;
use Sinclear\Api\Controllers\DavTokenController;
use Sinclear\Api\Controllers\ExternalDataController;
use Sinclear\Api\Controllers\BowlingController;
use Sinclear\Api\Controllers\GameAccountController;
use Sinclear\Api\Controllers\GameStatsController;
use Sinclear\Api\Controllers\ArcadeGameController;
use Sinclear\Api\Controllers\ArcadeDailyController;
use Sinclear\Api\Controllers\ArcadeProgressController;
use Sinclear\Api\Controllers\ArcadeSessionController;
use Sinclear\Api\Controllers\ArcadeScoreController;
use Sinclear\Api\Controllers\LicensePlateController;
use Sinclear\Api\Controllers\ColorHuntController;
use Sinclear\Api\Controllers\DoomlingsController;
use Sinclear\Api\Controllers\MinecraftIngestController;
use Sinclear\Api\Controllers\MinecraftChatController;
use Sinclear\Api\Controllers\MinecraftSessionController;
use Sinclear\Api\Controllers\MinecraftAdvancementController;
use Sinclear\Api\Controllers\MinecraftStatsController;
use Sinclear\Api\Middleware\ArcadeSessionMiddleware;
use Sinclear\Api\Middleware\AdminMiddleware;
use Sinclear\Api\Middleware\AdminApiMiddleware;
use Sinclear\Api\Middleware\AuthenticationMiddleware;
use Sinclear\Api\Middleware\CentrifugoProxyMiddleware;
use Sinclear\Api\Middleware\LaMetricTokenMiddleware;
use Sinclear\Api\Middleware\LoginThrottleMiddleware;
use Sinclear\Api\Middleware\McpApiKeyMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app): void {
    $container = $app->getContainer();
    $app->setBasePath('/api/v2');

    // Public app routes (no auth required)
    $app->get('/app/version', [AppController::class, 'version']);
    $app->get('/app/changelogs', [AppController::class, 'changelogs']);

    // MCP documentation endpoint (public, read-only, no auth required)
    $app->get('/mcp', [McpController::class, 'get']);
    $app->post('/mcp', [McpController::class, 'post'])
        ->add($container->get(McpApiKeyMiddleware::class));

    // MCP API key management (JWT auth required)
    $app->group('/mcp', function (RouteCollectorProxy $group) {
        $group->post('/keys', [McpController::class, 'createKey']);
        $group->get('/keys', [McpController::class, 'listKeys']);
        $group->delete('/keys/{id}', [McpController::class, 'deleteKey']);
    })->add($container->get(AuthenticationMiddleware::class));

    // LaMetric Time – Token-Verwaltung (JWT auth required)
    $app->group('/lametric', function (RouteCollectorProxy $group) {
        $group->get('/token', [LaMetricController::class, 'getToken']);
        $group->put('/token', [LaMetricController::class, 'saveToken']);
        $group->delete('/token', [LaMetricController::class, 'deleteToken']);
    })->add($container->get(AuthenticationMiddleware::class));

    // LaMetric Time – Notification-App (public, Token als Query-Parameter)
    $app->get('/lametric/notification', [LaMetricController::class, 'notification'])
        ->add($container->get(LaMetricTokenMiddleware::class));
    $app->get('/lametric/notification/', [LaMetricController::class, 'notification'])
        ->add($container->get(LaMetricTokenMiddleware::class));

    $app->group('/auth', function (RouteCollectorProxy $group) use ($container) {
        $group->group('/login', function (RouteCollectorProxy $login) use ($container) {

            $login->group('/otp', function (RouteCollectorProxy $otp) use ($container) {
                $otp->post('/request', [AuthController::class, 'loginOtpRequest']);
                $otp->post('/verify', [AuthController::class, 'loginOtpVerify']);
            })->add($container->get(LoginThrottleMiddleware::class));

            $login->post('/discord/start', [AuthController::class, 'loginDiscordStart']);
            $login->get('/discord/callback', [AuthController::class, 'loginDiscordCallback']);

        });

        $group->post('/refresh', [AuthController::class, 'refresh']);

        // Logout widerruft Refresh-Token + Access-Token (JTI-Blacklist). Als
        // auth.optional registriert, damit auch mit abgelaufenem Access-Token
        // serverseitig aufgeräumt werden kann.
        $group->post('/logout', [AuthController::class, 'logout'])
            ->add($container->get('auth.optional'));

        $group->group('/register', function (RouteCollectorProxy $register) use ($container) {
            $register->post('/discord/start', [AuthController::class, 'registerDiscordStart']);
            $register->get('/discord/callback', [AuthController::class, 'registerDiscordCallback']);
        });
    });

    // Explore — public read-only routes (no auth required, sensitive data stripped for anonymous users)
    $app->group('/public/explore', function (RouteCollectorProxy $group) {
        $group->get('/search', [ExploreController::class, 'search']);
        $group->get('/random', [ExploreController::class, 'random']);
        $group->get('', [ExploreController::class, 'list']);
        $group->get('/{id}', [ExploreController::class, 'get']);
    })->add($container->get('auth.optional'));

    // Explore — authenticated routes
    $app->group('/explore', function (RouteCollectorProxy $group) use ($container) {
        $group->get('/search', [ExploreController::class, 'search']);
        $group->get('/random', [ExploreController::class, 'random']);
        $group->post('/preview-category', [ExploreController::class, 'previewCategory']);
        $group->get('/osm-search', [ExploreController::class, 'searchOsm']);
        $group->get('/bookmarks', [ExploreController::class, 'listBookmarks']);
        $group->get('', [ExploreController::class, 'list']);
        $group->post('', [ExploreController::class, 'create']);
        $group->get('/submissions', [PlaceSubmissionController::class, 'list']);
        $group->post('/submissions', [PlaceSubmissionController::class, 'create']);
        $group->get('/submissions/{id}', [PlaceSubmissionController::class, 'get']);
        $group->put('/submissions/{id}', [PlaceSubmissionController::class, 'update']);
        $group->get('/{placeId}/reviews', [ReviewController::class, 'list']);
        $group->post('/{placeId}/reviews', [ReviewController::class, 'create']);
        $group->put('/{placeId}/reviews/{reviewId}', [ReviewController::class, 'update']);
        $group->delete('/{placeId}/reviews/{reviewId}', [ReviewController::class, 'delete']);
        $group->get('/{placeId}/reviews/{reviewId}/photo', [ReviewController::class, 'getPhoto']);
        $group->put('/{placeId}/reviews/{reviewId}/photo', [ReviewController::class, 'setPhoto']);
        $group->get('/{placeId}/photos', [ReviewController::class, 'listPlacePhotos']);
        $group->get('/{id}', [ExploreController::class, 'get']);
        $group->put('/{id}', [ExploreController::class, 'update']);
        $group->delete('/{id}', [ExploreController::class, 'delete']);
        $group->get('/{id}/bookmark', [ExploreController::class, 'getBookmark']);
        $group->post('/{id}/bookmark', [ExploreController::class, 'setBookmark']);
        $group->delete('/{id}/bookmark', [ExploreController::class, 'removeBookmark']);
    })->add($container->get(AuthenticationMiddleware::class));

    $app->group('/user', function (RouteCollectorProxy $group) use ($container) {
        $group->get('', [UserController::class, 'list']);
        $group->get('/me', [UserController::class, 'me']);
        $group->get('/me/base', [UserController::class, 'meBase']);
        $group->get('/me/social', [UserController::class, 'meSocial']);
        $group->get('/me/contact', [UserController::class, 'meContact']);
        $group->get('/me/close-friends', [UserController::class, 'listCloseFriends']);
        $group->put('/me/close-friends/{userId}', [UserController::class, 'addCloseFriend']);
        $group->delete('/me/close-friends/{userId}', [UserController::class, 'removeCloseFriend']);
        $group->put('/me/profile', [ProfileController::class, 'update']);
        $group->post('/me/email/request', [ProfileController::class, 'requestEmailChange']);
        $group->post('/me/email/verify', [ProfileController::class, 'verifyEmailChange'])
            ->add($container->get(LoginThrottleMiddleware::class));
        $group->post('/me/discord/start', [ProfileController::class, 'startDiscordRelink']);
        $group->get('/me/discord/callback', [ProfileController::class, 'discordCallback']);
        $group->post('/me/discord/verify', [ProfileController::class, 'verifyDiscordRelink'])
            ->add($container->get(LoginThrottleMiddleware::class));
        // @deprecated since 2026-07-19 — use PUT /user/me/preferences instead. Remove until 2026-09-19.
        $group->put('/me/discord/sync-avatar', [ProfileController::class, 'updateDiscordSyncAvatar']);
        $group->put('/me/visibility', [ProfileController::class, 'updateVisibility']);
        $group->put('/me/onboarding/complete', [ProfileController::class, 'completeOnboarding']);
        $group->get('/me/preferences', [UserPreferenceController::class, 'getPreferences']);
        $group->put('/me/preferences', [UserPreferenceController::class, 'updatePreferences']);
        $group->get('/me/games', [GameAccountController::class, 'listOwn']);
        $group->put('/me/games/{game}', [GameAccountController::class, 'link']);
        $group->delete('/me/games/{game}', [GameAccountController::class, 'unlink']);
        $group->get('/me/weather-locations', [UserWeatherLocationController::class, 'list']);
        $group->post('/me/weather-locations', [UserWeatherLocationController::class, 'create']);
        $group->put('/me/weather-locations', [UserWeatherLocationController::class, 'replaceAll']);
        $group->patch('/me/weather-locations/{id}', [UserWeatherLocationController::class, 'update']);
        $group->delete('/me/weather-locations/{id}', [UserWeatherLocationController::class, 'delete']);
        $group->post('/me/dav-tokens', [DavTokenController::class, 'createToken']);
        $group->get('/me/dav-tokens', [DavTokenController::class, 'listTokens']);
        $group->delete('/me/dav-tokens/{id}', [DavTokenController::class, 'deleteToken']);
        $group->get('/activity', [UserActivityController::class, 'getBulk']);
        $group->get('/{userId}/games', [GameAccountController::class, 'listForUser']);
        $group->get('/{userId}', [UserController::class, 'get']);
        $group->get('/{userId}/base', [UserController::class, 'getBase']);
        $group->get('/{userId}/social', [UserController::class, 'getSocial']);
        $group->get('/{userId}/contact', [UserController::class, 'getContact']);
    })->add($container->get(AuthenticationMiddleware::class));

    $app->group('/trips', function (RouteCollectorProxy $group) {
        $group->get('', [TravelController::class, 'listTrips']);
        $group->post('', [TravelController::class, 'createTrip']);
        // Laufende Reisen für Story-Erinnerungen (MUST come before /{id})
        $group->get('/ongoing', [TravelController::class, 'listOngoingTrips']);

        // Standalone-Events MUST come before /{id} to avoid route capture
        $group->get('/standaloneevents', [TravelController::class, 'listStandaloneEvents']);
        $group->post('/standaloneevents', [TravelController::class, 'createStandaloneEvent']);
        $group->get('/standaloneevents/{eventId}', [TravelController::class, 'getStandaloneEvent']);
        $group->patch('/standaloneevents/{eventId}', [TravelController::class, 'updateStandaloneEvent']);
        $group->delete('/standaloneevents/{eventId}', [TravelController::class, 'deleteStandaloneEvent']);
        $group->post('/standaloneevents/{eventId}/participants', [TravelController::class, 'addStandaloneEventParticipant']);
        $group->delete('/standaloneevents/{eventId}/participants/{userId}', [TravelController::class, 'removeStandaloneEventParticipant']);
        $group->put('/standaloneevents/{eventId}/participants/{userId}/role', [TravelController::class, 'setStandaloneEventParticipantRole']);

        // Ticket routes (static routes MUST come before parameterized routes)
        $group->get('/tickets/user', [TravelController::class, 'listUserTickets']);
        $group->post('/tickets/user', [TravelController::class, 'createUserTicket']);
        $group->put('/tickets/user/{ticketId}', [TravelController::class, 'updateUserTicket']);
        $group->delete('/tickets/user/{ticketId}', [TravelController::class, 'deleteUserTicket']);

        // Unified event lookup (standalone + trip events) MUST come before /{id}
        $group->get('/events/{eventId}', [TravelController::class, 'getEventById']);
        // Event tickets
        $group->get('/events/{eventId}/tickets', [TravelController::class, 'listEventTickets']);

        // Globaler Unterkunfts-Katalog (MUST come before /{id})
        $group->get('/accommodations', [TravelController::class, 'listAccommodationCatalog']);
        $group->delete('/accommodations/{accommodationId}', [TravelController::class, 'deleteAccommodationGlobally']);

        // Reiseplanung (MUST come before /{id}). Statische Untersegmente
        // (members/me) vor parametrisierten (members/{userId}).
        $group->group('/planning', function (RouteCollectorProxy $planning) {
            $planning->get('', [TravelPlanningController::class, 'listTrips']);
            $planning->post('', [TravelPlanningController::class, 'createTrip']);

            $planning->get('/{id}', [TravelPlanningController::class, 'getTrip']);
            $planning->patch('/{id}', [TravelPlanningController::class, 'updateTrip']);
            $planning->post('/{id}/activate', [TravelPlanningController::class, 'activateTrip']);

            // Mitglieder
            $planning->get('/{id}/members', [TravelPlanningController::class, 'listMembers']);
            $planning->post('/{id}/members', [TravelPlanningController::class, 'inviteMember']);
            $planning->put('/{id}/members/me', [TravelPlanningController::class, 'respondToInvitation']);
            $planning->patch('/{id}/members/{userId}', [TravelPlanningController::class, 'setMemberStatus']);
            $planning->delete('/{id}/members/{userId}', [TravelPlanningController::class, 'removeMember']);

            // Phasenthemen
            $planning->patch('/{id}/topics/{topic}', [TravelPlanningController::class, 'setTopicStatus']);

            // Terminoptionen
            $planning->get('/{id}/dates', [TravelPlanningController::class, 'listDateOptions']);
            $planning->post('/{id}/dates', [TravelPlanningController::class, 'createDateOption']);
            $planning->patch('/{id}/dates/{dateOptionId}', [TravelPlanningController::class, 'updateDateOption']);
            $planning->delete('/{id}/dates/{dateOptionId}', [TravelPlanningController::class, 'deleteDateOption']);
            $planning->put('/{id}/dates/{dateOptionId}/responses', [TravelPlanningController::class, 'setDateResponse']);
            $planning->post('/{id}/dates/{dateOptionId}/finalize', [TravelPlanningController::class, 'finalizeDateOption']);

            // Transport
            $planning->get('/{id}/transport', [TravelPlanningController::class, 'listTransport']);
            $planning->put('/{id}/transport', [TravelPlanningController::class, 'setTransport']);

            // Unterkunftsoptionen
            $planning->get('/{id}/accommodations', [TravelPlanningController::class, 'listAccommodationOptions']);
            $planning->post('/{id}/accommodations', [TravelPlanningController::class, 'createAccommodationOption']);
            $planning->patch('/{id}/accommodations/{optionId}', [TravelPlanningController::class, 'updateAccommodationOption']);
            $planning->delete('/{id}/accommodations/{optionId}', [TravelPlanningController::class, 'deleteAccommodationOption']);
            $planning->post('/{id}/accommodations/{optionId}/select', [TravelPlanningController::class, 'selectAccommodationOption']);

            // Tagesprogramm-Vorschlaege
            $planning->get('/{id}/events', [TravelPlanningController::class, 'listEventSuggestions']);
            $planning->post('/{id}/events', [TravelPlanningController::class, 'createEventSuggestion']);
            $planning->patch('/{id}/events/{suggestionId}', [TravelPlanningController::class, 'updateEventSuggestion']);
            $planning->delete('/{id}/events/{suggestionId}', [TravelPlanningController::class, 'deleteEventSuggestion']);
            $planning->put('/{id}/events/{suggestionId}/interest', [TravelPlanningController::class, 'setEventInterest']);
            $planning->post('/{id}/events/{suggestionId}/confirm', [TravelPlanningController::class, 'confirmEventSuggestion']);
        });

        $group->get('/{id}', [TravelController::class, 'getTrip']);
        $group->patch('/{id}', [TravelController::class, 'updateTrip']);
        $group->delete('/{id}', [TravelController::class, 'deleteTrip']);
        $group->get('/{id}/events', [TravelController::class, 'listEvents']);
        $group->post('/{id}/events', [TravelController::class, 'createTripEvent']);
        $group->get('/{id}/events/{eventId}', [TravelController::class, 'getEvent']);
        $group->patch('/{id}/events/{eventId}', [TravelController::class, 'updateTripEvent']);
        $group->delete('/{id}/events/{eventId}', [TravelController::class, 'deleteTripEvent']);
        $group->post('/{id}/events/{eventId}/participants', [TravelController::class, 'addTripEventParticipant']);
        $group->delete('/{id}/events/{eventId}/participants/{userId}', [TravelController::class, 'removeTripEventParticipant']);
        $group->get('/{id}/tickets', [TravelController::class, 'listTripTickets']);
        $group->get('/{id}/accommodations', [TravelController::class, 'listAccommodations']);
        $group->post('/{id}/accommodations', [TravelController::class, 'createAccommodation']);
        $group->get('/{id}/accommodations/{accommodationId}', [TravelController::class, 'getAccommodation']);
        $group->patch('/{id}/accommodations/{accommodationId}', [TravelController::class, 'updateAccommodation']);
        $group->delete('/{id}/accommodations/{accommodationId}', [TravelController::class, 'deleteAccommodation']);
        $group->get('/{id}/participants', [TravelController::class, 'listParticipants']);
        $group->post('/{id}/participants', [TravelController::class, 'addTripParticipant']);
        $group->delete('/{id}/participants/{userId}', [TravelController::class, 'removeTripParticipant']);
        $group->put('/{id}/participants/{userId}/role', [TravelController::class, 'setTripParticipantRole']);
        $group->put('/{id}/participants/{userId}/accommodation', [TravelController::class, 'setParticipantAccommodation']);
        $group->get('/{id}/subscriptions', [TravelController::class, 'getTripSubscriptions']);
        $group->get('/{id}/memories', [TravelController::class, 'listMemories']);
        $group->get('/{id}/memories/download', [TravelController::class, 'downloadMemories']);
        $group->post('/{id}/memories/download', [TravelController::class, 'downloadMemories']);
    })->add($container->get(AuthenticationMiddleware::class));

    $app->group('/calendar', function (RouteCollectorProxy $group) {
        $group->get('', [CalendarEventController::class, 'list']);
        $group->post('', [CalendarEventController::class, 'create']);

        $group->get('/all', [CalendarEventController::class, 'all']);

        $group->get('/{id}', [CalendarEventController::class, 'get']);
        $group->put('/{id}', [CalendarEventController::class, 'update']);
        $group->delete('/{id}', [CalendarEventController::class, 'delete']);

        $group->post('/{id}/participants', [CalendarEventController::class, 'addParticipant']);
        $group->delete('/{id}/participants/{userId}', [CalendarEventController::class, 'removeParticipant']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Recipes — public read-only routes (no auth required, sensitive data stripped for anonymous users)
    $app->group('/public/recipes', function (RouteCollectorProxy $group) {
        $group->get('', [RecipeController::class, 'list']);
        $group->get('/{id}', [RecipeController::class, 'get']);
    })->add($container->get('auth.optional'));

    // Public recipe HTML page for external parsers (e.g. Bring) — same data path as /public/recipes/{id}
    $app->get('/html/public/recipe', [RecipeController::class, 'publicHtml'])
        ->add($container->get('auth.optional'));

    // Recipes — authenticated routes
    $app->group('/recipes', function (RouteCollectorProxy $group) {
        // List bookmarks and drafts MUST come before /{id} to avoid route capture
        $group->get('/bookmarks', [RecipeController::class, 'listBookmarks']);
        $group->get('/drafts', [RecipeController::class, 'listDrafts']);

        $group->get('', [RecipeController::class, 'list']);
        $group->post('', [RecipeController::class, 'create']);
        $group->get('/{id}', [RecipeController::class, 'get']);
        $group->patch('/{id}', [RecipeController::class, 'update']);
        $group->delete('/{id}', [RecipeController::class, 'delete']);
        $group->post('/{id}/publish', [RecipeController::class, 'publish']);

        // Bookmarks
        $group->get('/{id}/bookmark', [RecipeController::class, 'getBookmark']);
        $group->post('/{id}/bookmark', [RecipeController::class, 'setBookmark']);
        $group->delete('/{id}/bookmark', [RecipeController::class, 'removeBookmark']);

        // Reviews
        $group->get('/{id}/reviews', [RecipeController::class, 'listReviews']);
        $group->post('/{id}/reviews', [RecipeController::class, 'createReview']);
        $group->patch('/{id}/reviews/{reviewId}', [RecipeController::class, 'updateReview']);
        $group->delete('/{id}/reviews/{reviewId}', [RecipeController::class, 'deleteReview']);
    })->add($container->get(AuthenticationMiddleware::class));

    $app->group('/location-sharing', function (RouteCollectorProxy $group) {
        // Static route MUST come before /{id}
        $group->get('/active', [LocationSharingController::class, 'listActive']);

        $group->get('/sessions', [LocationSharingController::class, 'listSessions']);
        $group->post('/sessions', [LocationSharingController::class, 'create']);
        $group->get('/sessions/{id}', [LocationSharingController::class, 'get']);
        $group->patch('/sessions/{id}', [LocationSharingController::class, 'update']);
        $group->delete('/sessions/{id}', [LocationSharingController::class, 'delete']);

        $group->post('/sessions/{id}/locations', [LocationSharingController::class, 'createLocation']);
        $group->get('/sessions/{id}/locations', [LocationSharingController::class, 'listLocations']);
    })->add($container->get(AuthenticationMiddleware::class));

    $app->group('/location-sharing/log', function (RouteCollectorProxy $group) {
        $group->get('/osmand/{token}[/{name}]', [LocationSharingIngressController::class, 'handleOsmAnd']);
        $group->get('/gpslogger/{token}[/{name}]', [LocationSharingIngressController::class, 'handleGpsLogger']);
        $group->post('/owntracks/{token}[/{name}]', [LocationSharingIngressController::class, 'handleOwntracks']);
        $group->get('/ulogger/{token}[/{name}]', [LocationSharingIngressController::class, 'handleUlogger']);
        $group->get('/traccar/{token}[/{name}]', [LocationSharingIngressController::class, 'handleTraccar']);
        $group->post('/traccar/{token}[/{name}]', [LocationSharingIngressController::class, 'handleTraccar']);
        $group->get('/opengts/{token}[/{name}]', [LocationSharingIngressController::class, 'handleOpenGTS']);
        $group->post('/overland/{token}[/{name}]', [LocationSharingIngressController::class, 'handleOverland']);
        $group->get('/locusmap/{token}[/{name}]', [LocationSharingIngressController::class, 'handleLocusMap']);
        $group->get('/get/{token}[/{name}]', [LocationSharingIngressController::class, 'handleGenericGet']);
        $group->post('/post/{token}[/{name}]', [LocationSharingIngressController::class, 'handleGenericPost']);
    });

    $app->group('/subscriptions', function (RouteCollectorProxy $group) {
        $group->get('', [SubscriptionController::class, 'list']);
        $group->get('/{id}', [SubscriptionController::class, 'get']);
        $group->get('/{id}/participants', [SubscriptionController::class, 'getParticipants']);
    })->add($container->get(AuthenticationMiddleware::class));

    $app->group('/feedback', function (RouteCollectorProxy $group) {
        $group->post('/bug-report', [FeedbackController::class, 'bugReport']);
        $group->get('/suggestions', [FeedbackController::class, 'list']);
        $group->post('/suggestions', [FeedbackController::class, 'create']);
        $group->delete('/suggestions/{id}', [FeedbackController::class, 'delete']);
        $group->post('/suggestions/{id}/vote', [FeedbackController::class, 'vote']);
        $group->delete('/suggestions/{id}/vote', [FeedbackController::class, 'removeVote']);
        $group->put('/suggestions/{id}/status', [FeedbackController::class, 'updateStatus']);
        $group->get('/suggestions/{id}/comments', [FeedbackController::class, 'listComments']);
        $group->post('/suggestions/{id}/comments', [FeedbackController::class, 'createComment']);
        $group->put('/suggestions/{id}/comments/{commentId}', [FeedbackController::class, 'updateComment']);
        $group->delete('/suggestions/{id}/comments/{commentId}', [FeedbackController::class, 'deleteComment']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Polls — Umfragen: Formular, Terminfindung, anonyme Abstimmung
    $app->group('/polls', function (RouteCollectorProxy $group) {
        $group->get('', [PollController::class, 'list']);
        $group->post('', [PollController::class, 'create']);

        // Statische Unterpfade MUST come before /{id}
        $group->get('/{id}/invites', [PollController::class, 'listInvites']);
        $group->post('/{id}/invites', [PollController::class, 'addInvites']);
        $group->delete('/{id}/invites/{userId}', [PollController::class, 'removeInvite']);

        $group->get('/{id}/responses/me', [PollController::class, 'getMyResponse']);
        $group->get('/{id}/responses', [PollController::class, 'listResponses']);
        $group->post('/{id}/responses', [PollController::class, 'submitResponse']);
        $group->patch('/{id}/responses/{responseId}', [PollController::class, 'updateResponse']);

        $group->post('/{id}/options', [PollAppointmentController::class, 'addCounterProposal']);
        $group->delete('/{id}/options/{optionId}', [PollAppointmentController::class, 'deleteCounterProposal']);
        $group->get('/{id}/availability', [PollAppointmentController::class, 'listAvailability']);
        $group->put('/{id}/availability', [PollAppointmentController::class, 'setAvailability']);
        $group->post('/{id}/finalize', [PollAppointmentController::class, 'finalize']);

        $group->get('/{id}/vote-status', [PollVoteController::class, 'voteStatus']);
        $group->post('/{id}/vote', [PollVoteController::class, 'vote']);
        $group->get('/{id}/results', [PollVoteController::class, 'results']);

        $group->get('/{id}', [PollController::class, 'get']);
        $group->patch('/{id}', [PollController::class, 'update']);
        $group->delete('/{id}', [PollController::class, 'delete']);
        $group->post('/{id}/close', [PollController::class, 'close']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Moderation requests — Melde- und Anfragensystem (Nutzer)
    $app->group('/moderation-requests', function (RouteCollectorProxy $group) {
        $group->post('', [ModerationRequestController::class, 'create']);
        $group->get('/mine', [ModerationRequestController::class, 'listMine']);
    })->add($container->get(AuthenticationMiddleware::class));

    $app->group('/forums', function (RouteCollectorProxy $group) {
        // Forum CRUD
        $group->get('', [ForumController::class, 'list']);
        $group->get('/feed', [ForumController::class, 'listFeed']);
        $group->post('', [ForumController::class, 'create']);
        $group->get('/{id}', [ForumController::class, 'get']);
        $group->put('/{id}', [ForumController::class, 'update']);
        $group->delete('/{id}', [ForumController::class, 'delete']);

        // Members
        $group->get('/{id}/members', [ForumController::class, 'listMembers']);
        $group->post('/{id}/members', [ForumController::class, 'join']);
        $group->delete('/{id}/members', [ForumController::class, 'leave']);
        $group->put('/{id}/members/notifications', [ForumController::class, 'updateNotifications']);

        // Posts
        $group->get('/{id}/posts/drafts', [ForumController::class, 'listDrafts']);
        $group->get('/{id}/posts', [ForumController::class, 'listPosts']);
        $group->post('/{id}/posts', [ForumController::class, 'createPost']);
        $group->get('/{id}/posts/{postId}', [ForumController::class, 'getPost']);
        $group->put('/{id}/posts/{postId}', [ForumController::class, 'updatePost']);
        $group->put('/{id}/posts/{postId}/retention', [ForumController::class, 'updatePostRetention']);
        $group->delete('/{id}/posts/{postId}', [ForumController::class, 'deletePost']);
        $group->post('/{id}/posts/{postId}/publish', [ForumController::class, 'publishPost']);

        // Votes
        $group->post('/{id}/posts/{postId}/vote', [ForumController::class, 'vote']);
        $group->delete('/{id}/posts/{postId}/vote', [ForumController::class, 'removeVote']);

        // Comments
        $group->get('/{id}/posts/{postId}/comments', [ForumController::class, 'listComments']);
        $group->post('/{id}/posts/{postId}/comments', [ForumController::class, 'createComment']);
        $group->put('/{id}/posts/{postId}/comments/{commentId}', [ForumController::class, 'updateComment']);
        $group->delete('/{id}/posts/{postId}/comments/{commentId}', [ForumController::class, 'deleteComment']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Public Transport (Transitious API)
    $app->group('/public-transport', function (RouteCollectorProxy $group) {
        // Stations
        $group->get('/stations', [PtController::class, 'searchStations']);
        $group->get('/stations/{id}/departures', [PtController::class, 'getDepartures']);

        // Journey search
        $group->get('/journeys', [PtController::class, 'findJourneys']);

        // Saved journeys
        $group->post('/journeys', [PtController::class, 'saveJourney']);
        $group->get('/journeys/list', [PtController::class, 'listJourneys']);
        $group->get('/journeys/{id}', [PtController::class, 'getJourney']);
        $group->patch('/journeys/{id}', [PtController::class, 'updateJourney']);
        $group->delete('/journeys/{id}', [PtController::class, 'deleteJourney']);

        // Refresh
        $group->post('/journeys/{id}/refresh', [PtController::class, 'refreshJourney']);

        // Legs (individual leg updates)
        $group->patch('/legs/{id}', [PtController::class, 'updateLeg']);

        // Participants
        $group->post('/journeys/{id}/participants', [PtController::class, 'addParticipant']);
        $group->delete('/journeys/{id}/participants/{userId}', [PtController::class, 'removeParticipant']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Notifications (public — no auth required)
    // Muss VOR der Variablen-Route `/notifications/{id}` registriert werden:
    // FastRoute lehnt eine statische Route ab, die von einer zuvor definierten
    // Variablen-Route überdeckt würde ("Static route ... is shadowed ...").
    $app->get('/notifications/vapid-public-key', [NotificationController::class, 'vapidPublicKey']);

    // Notifications (authenticated)
    $app->group('/notifications', function (RouteCollectorProxy $group) {
        $group->get('', [NotificationController::class, 'index']);
        $group->post('/read', [NotificationController::class, 'markRead']);
        $group->post('/push-subscription', [NotificationController::class, 'savePushSubscription']);
        $group->delete('/push-subscription', [NotificationController::class, 'deletePushSubscription']);
        $group->get('/preferences', [NotificationController::class, 'getPreferences']);
        $group->put('/preferences', [NotificationController::class, 'updatePreferences']);
        $group->get('/{id}', [NotificationController::class, 'get']);
    })->add($container->get(AuthenticationMiddleware::class));

    // External Data (weather, air quality, pollen, etc.)
    $app->group('/external-data', function (RouteCollectorProxy $group) {
        $group->get('/weather', [ExternalDataController::class, 'weather']);
        $group->get('/weather/warnings', [ExternalDataController::class, 'weatherWarnings']);
        $group->get('/pollen-uv', [ExternalDataController::class, 'pollenUv']);
        $group->get('/air-quality', [ExternalDataController::class, 'airQuality']);
        $group->get('/types', [ExternalDataController::class, 'availableTypes']);
        $group->get('/locations/search', [ExternalDataController::class, 'searchLocations']);
        $group->get('/locations', [ExternalDataController::class, 'listLocations']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Stories — 7-Tage-Stories (authenticated)
    $app->group('/stories', function (RouteCollectorProxy $group) {
        $group->get('', [StoryController::class, 'feed']);
        $group->post('', [StoryController::class, 'create']);
        $group->get('/{id}', [StoryController::class, 'get']);
        $group->delete('/{id}', [StoryController::class, 'delete']);
        $group->post('/{id}/view', [StoryController::class, 'markViewed']);
        $group->get('/{id}/viewers', [StoryController::class, 'getViewers']);
        $group->get('/{id}/reactions', [StoryController::class, 'getReactions']);
        $group->put('/{id}/reaction', [StoryController::class, 'react']);
        $group->delete('/{id}/reaction', [StoryController::class, 'unreact']);
        $group->put('/{id}/memory', [StoryController::class, 'setMemory']);
        $group->delete('/{id}/memory', [StoryController::class, 'removeMemory']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Photos — Unsplash-Fotos verlinkter Nutzer (authenticated)
    $app->group('/photos', function (RouteCollectorProxy $group) {
        $group->get('', [PhotoController::class, 'feed']);
        $group->get('/user/{id}', [PhotoController::class, 'userPhotos']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Medien — volle Qualität eines als Vorschaubild ausgelieferten Bildes
    // nachladen (authenticated). Der Hash ist content-addressed und stammt aus
    // dem `hash=`-Parameter des Vorschau-`data:`-URIs.
    $app->group('/media', function (RouteCollectorProxy $group) {
        $group->get('/{hash}', [MediaController::class, 'get']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Chat / Direktnachrichten (authenticated)
    $app->group('/chat', function (RouteCollectorProxy $group) {
        // Centrifugo connection token (SDK refresh endpoint)
        $group->get('/centrifugo/token', [ChatController::class, 'getCentrifugoToken']);

        // Presence endpoints (bulk MUST come before parameterized routes)
        $group->get('/presence', [PresenceController::class, 'getBulk']);
        $group->get('/presence/{userId}', [PresenceController::class, 'getUser']);

        // Message routes (static route MUST come before /{id})
        $group->patch('/messages/{id}', [ChatController::class, 'editMessage']);
        $group->delete('/messages/{id}', [ChatController::class, 'deleteMessage']);
        $group->get('/attachments/{id}/full', [ChatController::class, 'getAttachmentFull']);

        // Conversation routes
        $group->get('/conversations', [ChatController::class, 'listConversations']);
        $group->post('/conversations', [ChatController::class, 'openConversation']);
        $group->get('/conversations/{id}', [ChatController::class, 'getConversation']);
        $group->get('/conversations/{id}/messages', [ChatController::class, 'listMessages']);
        $group->post('/conversations/{id}/messages', [ChatController::class, 'sendMessage']);
        $group->post('/conversations/{id}/read', [ChatController::class, 'markRead']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Centrifugo proxy endpoints (no JWT — secured via shared secret header)
    $app->group('/centrifugo', function (RouteCollectorProxy $group) {
        $group->post('/subscribe', [CentrifugoProxyController::class, 'subscribe']);
        $group->post('/publish', [CentrifugoProxyController::class, 'publish']);
    })
        ->add($container->get(CentrifugoProxyMiddleware::class))
        ->add($container->get(\Sinclear\Api\Middleware\RequireHttpsMiddleware::class));

    // Minecraft-Server-Ingest (no JWT — secured via shared secret Bearer-Key).
    // Authentifizierung, Rate-Limit und Body-Limit übernimmt der globale
    // MinecraftIngestMiddleware-Guard (registriert in public/index.php).
    $app->post('/minecraft/stats', [MinecraftIngestController::class, 'ingest']);
    $app->post('/minecraft/sessions', [MinecraftIngestController::class, 'ingestSessions']);
    $app->post('/minecraft/advancements', [MinecraftIngestController::class, 'ingestAdvancements']);

    // Minecraft-Chat-Bridge (DM-Bridge ueber Centrifugo, BeyondMC-Plugin).
    // Auth per eigenem Shared Secret MINECRAFT_CHAT_KEY (MinecraftChatMiddleware,
    // registriert in public/index.php), kein JWT.
    $app->post('/minecraft/chat/session', [MinecraftChatController::class, 'session']);
    $app->post('/minecraft/chat/read', [MinecraftChatController::class, 'read']);
    $app->get('/minecraft/chat/players/{uuid}/conversations', [MinecraftChatController::class, 'conversations']);

    // Minecraft-Lese-Endpoints (JWT): aggregierte Quellen-Uebersicht, Sessions
    // und Advancements, optional auf einen Server gefiltert (?serverId=...).
    $app->get('/minecraft/sources', [MinecraftStatsController::class, 'sources'])
        ->add($container->get(AuthenticationMiddleware::class));
    $app->get('/minecraft/sessions', [MinecraftSessionController::class, 'recentSessions'])
        ->add($container->get(AuthenticationMiddleware::class));
    $app->get('/minecraft/activity', [MinecraftSessionController::class, 'activity'])
        ->add($container->get(AuthenticationMiddleware::class));
    $app->get('/minecraft/players/{uuid}/sessions', [MinecraftSessionController::class, 'playerSessions'])
        ->add($container->get(AuthenticationMiddleware::class));
    $app->get('/minecraft/advancements/ranking', [MinecraftAdvancementController::class, 'ranking'])
        ->add($container->get(AuthenticationMiddleware::class));
    $app->get('/minecraft/players/{uuid}/advancements', [MinecraftAdvancementController::class, 'playerAdvancements'])
        ->add($container->get(AuthenticationMiddleware::class));

    // Dashboard-Ankuendigungen (JWT): nur die aktuell gueltigen Meldungen.
    $app->get('/announcements', [AnnouncementController::class, 'index'])
        ->add($container->get(AuthenticationMiddleware::class));

    // On Fire — Interaktions- & Flammen-Stufensystem (JWT)
    $app->group('/on-fire', function (RouteCollectorProxy $group) {
        $group->get('/status', [OnFireController::class, 'statusBulk']);
        $group->get('/me', [OnFireController::class, 'me']);
        $group->post('/visit', [OnFireController::class, 'visit']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Spiele-Statistiken (authenticated). Statische Routen vor den
    // parametrisierten Stats-Routen registrieren.
    $app->group('/games', function (RouteCollectorProxy $group) {
        // Bowling (analoges Karriere-Spiel; statische Routen vor parametrisierten Routen)
        $group->group('/bowling', function (RouteCollectorProxy $bowling) {
            $bowling->get('/matches', [BowlingController::class, 'listMatches']);
            $bowling->post('/matches', [BowlingController::class, 'createMatch']);
            $bowling->get('/matches/{matchId}/photo', [BowlingController::class, 'getMatchPhoto']);
            $bowling->get('/matches/{matchId}', [BowlingController::class, 'getMatch']);
            $bowling->put('/matches/{matchId}', [BowlingController::class, 'updateMatch']);
            $bowling->delete('/matches/{matchId}', [BowlingController::class, 'deleteMatch']);
            $bowling->get('/leaderboard', [BowlingController::class, 'leaderboard']);
            $bowling->get('/stats/{userId}', [BowlingController::class, 'userStats']);
            $bowling->get('/compare', [BowlingController::class, 'compare']);
        });

        // Doomlings (Karriere-Statistiken & Tischrunden-Score-Rechner, analog Bowling)
        $group->group('/doomlings', function (RouteCollectorProxy $dl) {
            $dl->post('/score-preview', [DoomlingsController::class, 'scorePreview']);
            $dl->get('/tabletop-matches', [DoomlingsController::class, 'listTabletopMatches']);
            $dl->post('/tabletop-matches', [DoomlingsController::class, 'createTabletopMatch']);
            $dl->get('/tabletop-matches/{matchId}', [DoomlingsController::class, 'getTabletopMatch']);
            $dl->put('/tabletop-matches/{matchId}', [DoomlingsController::class, 'updateTabletopMatch']);
            $dl->delete('/tabletop-matches/{matchId}', [DoomlingsController::class, 'deleteTabletopMatch']);
            $dl->get('/leaderboard', [DoomlingsController::class, 'leaderboard']);
            $dl->get('/stats/{userId}', [DoomlingsController::class, 'userStats']);
            $dl->get('/compare', [DoomlingsController::class, 'compare']);
        });

        $group->get('/deadlock/matches/{matchId}', [GameStatsController::class, 'matchDetail']);
        $group->get('/siege/matches/{matchId}', [GameStatsController::class, 'siegeMatchDetail']);
        $group->get('/{game}/cache-meta', [GameStatsController::class, 'cacheMeta']);
        $group->get('/{game}/stats', [GameStatsController::class, 'batch']);
        $group->get('/{game}/stats/{userId}', [GameStatsController::class, 'single']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Arcade — selbst gehostete Browser-Spiele & Flutter-native Spiele (JWT)
    $app->group('/arcade', function (RouteCollectorProxy $group) {
        // Kennzeichensammler (Flutter-natives Arcade-Spiel; statische Pfade vor Variablen)
        $group->group('/license-plates', function (RouteCollectorProxy $lp) {
            $lp->get('/countries', [LicensePlateController::class, 'listCountries']);
            $lp->get('/catalog', [LicensePlateController::class, 'listCatalog']);
            $lp->get('/plates/{plateId}', [LicensePlateController::class, 'getPlate']);
            $lp->get('/catches/me', [LicensePlateController::class, 'listMyCatches']);
            $lp->post('/catches', [LicensePlateController::class, 'createCatch']);
            $lp->get('/catches/{catchId}/photo', [LicensePlateController::class, 'getCatchPhoto']);
            $lp->delete('/catches/{catchId}', [LicensePlateController::class, 'deleteCatch']);
            $lp->get('/map', [LicensePlateController::class, 'map']);
            $lp->get('/leaderboard', [LicensePlateController::class, 'leaderboard']);
            $lp->get('/users/{userId}', [LicensePlateController::class, 'getUserProfile']);
            $lp->post('/recognize', [LicensePlateController::class, 'recognize']);
            $lp->get('/settings', [LicensePlateController::class, 'getSettings']);
            $lp->put('/settings', [LicensePlateController::class, 'updateSettings']);
        });

        // Color Hunt (Flutter-natives Arcade-Spiel)
        $group->group('/color-hunt', function (RouteCollectorProxy $ch) {
            $ch->get('/palette', [ColorHuntController::class, 'palette']);
            $ch->get('/rounds', [ColorHuntController::class, 'listRounds']);
            $ch->post('/rounds', [ColorHuntController::class, 'createRound']);
            $ch->get('/rounds/{roundId}', [ColorHuntController::class, 'getRound']);
            $ch->post('/rounds/{roundId}/join', [ColorHuntController::class, 'joinRound']);
            $ch->post('/rounds/{roundId}/decline', [ColorHuntController::class, 'declineRound']);
            $ch->post('/rounds/{roundId}/invite', [ColorHuntController::class, 'inviteUsers']);
            $ch->post('/rounds/{roundId}/reroll-color', [ColorHuntController::class, 'rerollColor']);
            $ch->post('/rounds/{roundId}/finish', [ColorHuntController::class, 'finishRound']);
            $ch->delete('/rounds/{roundId}', [ColorHuntController::class, 'deleteRound']);
            $ch->put('/rounds/{roundId}/slots/{slotIndex}', [ColorHuntController::class, 'uploadSlotPhoto']);
            $ch->delete('/rounds/{roundId}/slots/{slotIndex}', [ColorHuntController::class, 'deleteSlotPhoto']);
            $ch->get('/rounds/{roundId}/players/{userId}', [ColorHuntController::class, 'getPlayerBoard']);
            $ch->get('/entries/{entryId}/photo', [ColorHuntController::class, 'getEntryPhoto']);
        });

        // Doomlings (1st Edition Base Game – Compendium, geschuetzte Kartenbilder & Online-Multiplayer)
        $group->group('/doomlings', function (RouteCollectorProxy $dl) {
            $dl->get('/pack-meta', [DoomlingsController::class, 'packMeta']);
            $dl->get('/cards', [DoomlingsController::class, 'listCards']);
            $dl->get('/cards/{cardKey}/image', [DoomlingsController::class, 'cardImage']);
            $dl->get('/assets/{assetKey}', [DoomlingsController::class, 'assetImage']);
            $dl->get('/matches', [DoomlingsController::class, 'listMatches']);
            $dl->post('/matches', [DoomlingsController::class, 'createMatch']);
            $dl->get('/matches/{matchId}', [DoomlingsController::class, 'getMatch']);
            $dl->post('/matches/{matchId}/join', [DoomlingsController::class, 'joinMatch']);
            $dl->post('/matches/{matchId}/decline', [DoomlingsController::class, 'declineMatch']);
            $dl->post('/matches/{matchId}/leave', [DoomlingsController::class, 'leaveMatch']);
            $dl->post('/matches/{matchId}/invite', [DoomlingsController::class, 'inviteMatch']);
            $dl->post('/matches/{matchId}/start', [DoomlingsController::class, 'startMatch']);
            $dl->post('/matches/{matchId}/actions', [DoomlingsController::class, 'applyAction']);
            $dl->delete('/matches/{matchId}', [DoomlingsController::class, 'deleteMatch']);
        });

        $group->get('/games', [ArcadeGameController::class, 'listGames']);
        $group->get('/games/{slug}/leaderboard', [ArcadeGameController::class, 'leaderboard']);
        $group->get('/games/{slug}/scores/{userId}', [ArcadeGameController::class, 'history']);
        $group->get('/games/{slug}/progress', [ArcadeGameController::class, 'progress']);
        $group->get('/games/{slug}/daily', [ArcadeGameController::class, 'daily']);
        $group->get('/games/{slug}', [ArcadeGameController::class, 'getGame']);
        $group->post('/games/{slug}/session', [ArcadeSessionController::class, 'create']);
        $group->delete('/games/{slug}/session', [ArcadeSessionController::class, 'revoke']);
    })->add($container->get(AuthenticationMiddleware::class));

    // Arcade — spiel-interne Endpunkte (Session-Token statt JWT)
    $app->post('/arcade/session/renew', [ArcadeSessionController::class, 'renew'])
        ->add($container->get(ArcadeSessionMiddleware::class));
    $app->post('/arcade/scores', [ArcadeScoreController::class, 'submit'])
        ->add($container->get(ArcadeSessionMiddleware::class));
    $app->get('/arcade/progress', [ArcadeProgressController::class, 'list'])
        ->add($container->get(ArcadeSessionMiddleware::class));
    $app->put('/arcade/progress/levels/{boardSize}/{levelNumber}', [ArcadeProgressController::class, 'submit'])
        ->add($container->get(ArcadeSessionMiddleware::class));
    $app->get('/arcade/daily', [ArcadeDailyController::class, 'status'])
        ->add($container->get(ArcadeSessionMiddleware::class));
    $app->post('/arcade/daily/start', [ArcadeDailyController::class, 'start'])
        ->add($container->get(ArcadeSessionMiddleware::class));
    $app->put('/arcade/daily/state', [ArcadeDailyController::class, 'saveState'])
        ->add($container->get(ArcadeSessionMiddleware::class));
    $app->post('/arcade/daily/complete', [ArcadeDailyController::class, 'complete'])
        ->add($container->get(ArcadeSessionMiddleware::class));

    // Admin routes (unprotected login/logout)
    $app->get('/admin/login', [AdminController::class, 'loginPage']);
    $app->post('/admin/login/otp/request', [AdminController::class, 'loginOtpRequest'])
        ->add($container->get(LoginThrottleMiddleware::class));
    $app->post('/admin/login/otp/verify', [AdminController::class, 'loginOtpVerify'])
        ->add($container->get(LoginThrottleMiddleware::class));
    $app->get('/admin/logout', [AdminController::class, 'logout']);

    // Admin routes (protected)
    $app->group('/admin', function (RouteCollectorProxy $group) {
        $group->get('[/]', [AdminController::class, 'dashboard']);
        $group->get('/users', [AdminController::class, 'users']);
        $group->post('/users', [AdminController::class, 'createUser']);
        $group->get('/users/json', [AdminController::class, 'adminUsersJson']);
        $group->get('/users/{id}', [AdminController::class, 'userDetail']);
        $group->get('/forums', [AdminController::class, 'forums']);
        $group->get('/forums/json', [AdminController::class, 'adminForumsJson']);
        $group->post('/forums', [AdminController::class, 'createForum']);
        $group->get('/forums/{id}', [AdminController::class, 'forumDetail']);
        $group->put('/forums/{id}', [AdminController::class, 'updateForum']);
        $group->delete('/forums/{id}', [AdminController::class, 'deleteForum']);
        $group->post('/forums/{id}/members', [AdminController::class, 'addForumMember']);
        $group->delete('/forums/{id}/members/{userId}', [AdminController::class, 'removeForumMember']);
        $group->put('/forums/{id}/posts/{postId}/retention', [AdminController::class, 'updateForumPostRetention']);
        $group->get('/arcade', [AdminController::class, 'arcade']);
        $group->get('/arcade/json', [AdminController::class, 'adminArcadeJson']);
        $group->post('/arcade', [AdminController::class, 'createArcadeGame']);
        $group->put('/arcade/{id}', [AdminController::class, 'updateArcadeGame']);
        $group->delete('/arcade/{id}', [AdminController::class, 'deleteArcadeGame']);
        $group->get('/license-plates', [AdminController::class, 'licensePlates']);
        $group->post('/license-plates/countries', [AdminController::class, 'createLicensePlateCountry']);
        $group->put('/license-plates/countries/{code}', [AdminController::class, 'updateLicensePlateCountry']);
        $group->delete('/license-plates/countries/{code}', [AdminController::class, 'deleteLicensePlateCountry']);
        $group->post('/license-plates/catalog', [AdminController::class, 'createLicensePlate']);
        $group->put('/license-plates/catalog/{id}', [AdminController::class, 'updateLicensePlate']);
        $group->delete('/license-plates/catalog/{id}', [AdminController::class, 'deleteLicensePlate']);
        $group->get('/license-plates/catches/{catchId}/photo', [AdminController::class, 'getLicensePlateCatchPhoto']);
        $group->get('/announcements', [AdminController::class, 'announcements']);
        $group->get('/announcements/json', [AdminController::class, 'adminAnnouncementsJson']);
        $group->post('/announcements', [AdminController::class, 'createAnnouncement']);
        $group->put('/announcements/{id}', [AdminController::class, 'updateAnnouncement']);
        $group->delete('/announcements/{id}', [AdminController::class, 'deleteAnnouncement']);
        $group->get('/recipes', [AdminController::class, 'recipes']);
        $group->delete('/recipes/{id}', [AdminController::class, 'deleteRecipe']);
        $group->get('/polls', [AdminController::class, 'polls']);
        $group->get('/polls/json', [AdminController::class, 'adminPollsJson']);
        $group->get('/polls/{id}', [AdminController::class, 'pollDetail']);
        $group->post('/polls/{id}/close', [AdminController::class, 'closePoll']);
        $group->delete('/polls/{id}', [AdminController::class, 'deletePoll']);
        $group->get('/travel', [AdminController::class, 'travel']);
        $group->post('/travel/trips', [AdminController::class, 'createTrip']);
        $group->put('/travel/trips/{id}', [AdminController::class, 'updateTrip']);
        $group->delete('/travel/trips/{id}', [AdminController::class, 'deleteTrip']);
        $group->get('/travel/trips/{id}', [AdminController::class, 'tripDetail']);
        $group->post('/travel/trips/{id}/chat', [AdminController::class, 'createTripChat']);
        $group->delete('/travel/trips/{id}/chat', [AdminController::class, 'deleteTripChat']);
        $group->patch('/travel/trips/{id}/chat', [AdminController::class, 'updateTripChatImage']);
        $group->post('/travel/trips/{id}/participants', [AdminController::class, 'addTripParticipant']);
        $group->delete('/travel/trips/{id}/participants/{userId}', [AdminController::class, 'removeTripParticipant']);
        $group->put('/travel/trips/{id}/participants/{userId}/role', [AdminController::class, 'setTripParticipantRole']);
        $group->put('/travel/trips/{id}/participants/{userId}/accommodation', [AdminController::class, 'updateParticipantAccommodation']);
        $group->put('/travel/trips/{id}/forum', [AdminController::class, 'linkTripForum']);
        $group->post('/travel/trips/{id}/subscriptions', [AdminController::class, 'linkTripSubscription']);
        $group->delete('/travel/trips/{id}/subscriptions/{subscriptionId}', [AdminController::class, 'unlinkTripSubscription']);
        $group->post('/travel/trips/{id}/accommodations', [AdminController::class, 'createTripAccommodation']);
        $group->put('/travel/trips/{id}/accommodations/{accId}', [AdminController::class, 'updateTripAccommodation']);
        $group->delete('/travel/trips/{id}/accommodations/{accId}', [AdminController::class, 'deleteTripAccommodation']);
        $group->delete('/travel/accommodations/{id}', [AdminController::class, 'deleteAccommodationGlobally']);
        $group->post('/travel/events', [AdminController::class, 'createEvent']);
        $group->put('/travel/events/{id}', [AdminController::class, 'updateEvent']);
        $group->delete('/travel/events/{id}', [AdminController::class, 'deleteEvent']);
        $group->get('/travel/events/{id}', [AdminController::class, 'eventDetail']);
        $group->post('/travel/events/{id}/chat', [AdminController::class, 'createEventChat']);
        $group->delete('/travel/events/{id}/chat', [AdminController::class, 'deleteEventChat']);
        $group->patch('/travel/events/{id}/chat', [AdminController::class, 'updateEventChatImage']);
        $group->post('/travel/events/{id}/participants', [AdminController::class, 'addEventParticipant']);
        $group->delete('/travel/events/{id}/participants/{userId}', [AdminController::class, 'removeEventParticipant']);
        $group->put('/travel/events/{id}/participants/{userId}/role', [AdminController::class, 'setEventParticipantRole']);
        $group->patch('/travel/events/{id}/trip', [AdminController::class, 'convertEventTrip']);
        $group->post('/travel/tickets', [AdminController::class, 'createTicket']);
        $group->put('/travel/tickets/{id}', [AdminController::class, 'updateTicket']);
        $group->delete('/travel/tickets/{id}', [AdminController::class, 'deleteTicket']);
        $group->get('/explore/submissions', [AdminController::class, 'submissions']);
        $group->get('/explore/submissions/{id}', [AdminController::class, 'submissionDetail']);
        $group->post('/explore/submissions/{id}/approve', [AdminController::class, 'submissionApprove']);
        $group->post('/explore/submissions/{id}/reject', [AdminController::class, 'submissionReject']);
        $group->get('/subscriptions', [AdminController::class, 'subscriptions']);
        $group->get('/subscriptions/json', [AdminController::class, 'adminSubscriptionsJson']);
        $group->post('/subscriptions', [AdminController::class, 'createSubscription']);
        $group->get('/subscriptions/{id}', [AdminController::class, 'subscriptionDetail']);
        $group->put('/subscriptions/{id}', [AdminController::class, 'updateSubscription']);
        $group->delete('/subscriptions/{id}', [AdminController::class, 'deleteSubscription']);
        $group->post('/subscriptions/{id}/participants', [AdminController::class, 'addSubscriptionParticipant']);
        $group->put('/subscriptions/{id}/participants/{participantId}', [AdminController::class, 'updateSubscriptionParticipant']);
        $group->delete('/subscriptions/{id}/participants/{participantId}', [AdminController::class, 'removeSubscriptionParticipant']);
        $group->get('/moderation-requests', [AdminController::class, 'moderationRequests']);
        $group->get('/moderation-requests/{id}', [AdminController::class, 'moderationRequestDetail']);
        $group->post('/moderation-requests/{id}/update', [AdminController::class, 'moderationRequestUpdate']);
        $group->post('/moderation-requests/{id}/delete-object', [AdminController::class, 'moderationRequestDeleteObject']);
        $group->get('/notifications', [AdminController::class, 'notifications']);
        $group->get('/notifications/json', [AdminController::class, 'adminNotificationsJson']);
        $group->post('/notifications/send', [AdminController::class, 'sendTestNotification']);
        $group->get('/on-fire', [AdminController::class, 'onFire']);
        $group->put('/on-fire/config', [AdminController::class, 'updateOnFireConfig']);
        $group->put('/on-fire/rules/{actionKey}', [AdminController::class, 'updateOnFireRule']);
        $group->get('/external-data-cache', [AdminController::class, 'externalDataCache']);
        $group->get('/external-data-cache/json', [AdminController::class, 'adminExternalDataCacheJson']);
        $group->delete('/external-data-cache/{id}', [AdminController::class, 'deleteExternalDataCacheEntry']);
        $group->delete('/external-data-cache', [AdminController::class, 'clearExternalDataCache']);
        $group->get('/doomlings', [AdminController::class, 'doomlings']);
        $group->get('/doomlings/pack/export', [AdminController::class, 'doomlingsExportPack']);
        $group->post('/doomlings/pack/import', [AdminController::class, 'doomlingsImportPack']);
        $group->post('/doomlings/pack/invalidate-cache', [AdminController::class, 'doomlingsInvalidateCache']);
    })->add($container->get(AdminMiddleware::class));

    // Admin-JSON-API fuer den Flutter-Client (`/admin-api/*`).
    //
    // Lese-Zugriffe + Step-up-Auth verlangen einen normalen Access-Token mit
    // isAdmin=true; Schreibzugriffe verlangen einen kurzlebigen
    // Step-up-Admin-Token (scope='admin'). HTTPS wird erzwungen.

    $adminApiRead = $container->get('admin.api.read');
    $adminApiWrite = $container->get('admin.api.write');
    $requireHttps = $container->get(\Sinclear\Api\Middleware\RequireHttpsMiddleware::class);

    $app->group('/admin-api', function (RouteCollectorProxy $group) use ($container) {
        // Step-up-Authentifizierung
        $group->post('/auth/otp/request', [AdminApiAuthController::class, 'otpRequest'])
            ->add($container->get(LoginThrottleMiddleware::class));
        $group->post('/auth/otp/verify', [AdminApiAuthController::class, 'otpVerify'])
            ->add($container->get(LoginThrottleMiddleware::class));

        // Lesen
        $group->get('/dashboard', [AdminApiDashboardController::class, 'dashboard']);
        $group->get('/users', [AdminApiUserController::class, 'index']);
        $group->get('/users/{id}', [AdminApiUserController::class, 'detail']);
        $group->get('/forums', [AdminApiForumController::class, 'index']);
        $group->get('/forums/{id}', [AdminApiForumController::class, 'detail']);
        $group->get('/arcade', [AdminApiArcadeController::class, 'index']);
        $group->get('/doomlings/pack/status', [AdminApiDoomlingsController::class, 'status']);
        $group->get('/doomlings/pack/export', [AdminApiDoomlingsController::class, 'exportPack']);
        $group->get('/license-plates/countries', [AdminApiLicensePlateController::class, 'listCountries']);
        $group->get('/license-plates/catalog', [AdminApiLicensePlateController::class, 'listCatalog']);
        $group->get('/announcements', [AdminApiAnnouncementController::class, 'index']);
        $group->get('/recipes', [AdminApiRecipeController::class, 'index']);
        $group->get('/polls', [AdminApiPollController::class, 'index']);
        $group->get('/polls/{id}', [AdminApiPollController::class, 'detail']);
        $group->get('/travel', [AdminApiTravelController::class, 'travel']);
        $group->get('/travel/trips/{id}', [AdminApiTravelController::class, 'tripDetail']);
        $group->get('/travel/events/{id}', [AdminApiTravelController::class, 'eventDetail']);
        $group->get('/explore/submissions', [AdminApiSubmissionController::class, 'index']);
        $group->get('/explore/submissions/{id}', [AdminApiSubmissionController::class, 'detail']);
        $group->get('/subscriptions', [AdminApiSubscriptionController::class, 'index']);
        $group->get('/subscriptions/{id}', [AdminApiSubscriptionController::class, 'detail']);
        $group->get('/moderation-requests', [AdminApiModerationRequestController::class, 'index']);
        $group->get('/moderation-requests/{id}', [AdminApiModerationRequestController::class, 'detail']);
        $group->get('/notifications', [AdminApiNotificationController::class, 'index']);
        $group->get('/on-fire', [AdminApiOnFireController::class, 'index']);
        $group->get('/external-data-cache', [AdminApiExternalDataCacheController::class, 'index']);
    })->add($adminApiRead)->add($requireHttps);

    $app->group('/admin-api', function (RouteCollectorProxy $group) {
        // Nutzer
        $group->post('/users', [AdminApiUserController::class, 'create']);

        // Reisen & Events
        $group->post('/travel/trips', [AdminApiTravelController::class, 'createTrip']);
        $group->put('/travel/trips/{id}', [AdminApiTravelController::class, 'updateTrip']);
        $group->delete('/travel/trips/{id}', [AdminApiTravelController::class, 'deleteTrip']);
        $group->post('/travel/trips/{id}/chat', [AdminApiTravelController::class, 'createTripChat']);
        $group->delete('/travel/trips/{id}/chat', [AdminApiTravelController::class, 'deleteTripChat']);
        $group->patch('/travel/trips/{id}/chat', [AdminApiTravelController::class, 'updateTripChatImage']);
        $group->post('/travel/trips/{id}/participants', [AdminApiTravelController::class, 'addTripParticipant']);
        $group->delete('/travel/trips/{id}/participants/{userId}', [AdminApiTravelController::class, 'removeTripParticipant']);
        $group->put('/travel/trips/{id}/participants/{userId}/role', [AdminApiTravelController::class, 'setTripParticipantRole']);
        $group->put('/travel/trips/{id}/participants/{userId}/accommodation', [AdminApiTravelController::class, 'updateParticipantAccommodation']);
        $group->put('/travel/trips/{id}/forum', [AdminApiTravelController::class, 'linkTripForum']);
        $group->post('/travel/trips/{id}/subscriptions', [AdminApiTravelController::class, 'linkTripSubscription']);
        $group->delete('/travel/trips/{id}/subscriptions/{subscriptionId}', [AdminApiTravelController::class, 'unlinkTripSubscription']);
        $group->post('/travel/trips/{id}/accommodations', [AdminApiTravelController::class, 'createTripAccommodation']);
        $group->put('/travel/trips/{id}/accommodations/{accId}', [AdminApiTravelController::class, 'updateTripAccommodation']);
        $group->delete('/travel/trips/{id}/accommodations/{accId}', [AdminApiTravelController::class, 'deleteTripAccommodation']);
        $group->delete('/travel/accommodations/{id}', [AdminApiTravelController::class, 'deleteAccommodationGlobally']);
        $group->post('/travel/events', [AdminApiTravelController::class, 'createEvent']);
        $group->put('/travel/events/{id}', [AdminApiTravelController::class, 'updateEvent']);
        $group->delete('/travel/events/{id}', [AdminApiTravelController::class, 'deleteEvent']);
        $group->post('/travel/events/{id}/chat', [AdminApiTravelController::class, 'createEventChat']);
        $group->delete('/travel/events/{id}/chat', [AdminApiTravelController::class, 'deleteEventChat']);
        $group->patch('/travel/events/{id}/chat', [AdminApiTravelController::class, 'updateEventChatImage']);
        $group->post('/travel/events/{id}/participants', [AdminApiTravelController::class, 'addEventParticipant']);
        $group->delete('/travel/events/{id}/participants/{userId}', [AdminApiTravelController::class, 'removeEventParticipant']);
        $group->put('/travel/events/{id}/participants/{userId}/role', [AdminApiTravelController::class, 'setEventParticipantRole']);
        $group->patch('/travel/events/{id}/trip', [AdminApiTravelController::class, 'convertEventTrip']);
        $group->post('/travel/tickets', [AdminApiTravelController::class, 'createTicket']);
        $group->put('/travel/tickets/{id}', [AdminApiTravelController::class, 'updateTicket']);
        $group->delete('/travel/tickets/{id}', [AdminApiTravelController::class, 'deleteTicket']);

        // Foren
        $group->post('/forums', [AdminApiForumController::class, 'create']);
        $group->put('/forums/{id}', [AdminApiForumController::class, 'update']);
        $group->delete('/forums/{id}', [AdminApiForumController::class, 'delete']);
        $group->post('/forums/{id}/members', [AdminApiForumController::class, 'addMember']);
        $group->delete('/forums/{id}/members/{userId}', [AdminApiForumController::class, 'removeMember']);

        // Subscriptions
        $group->post('/subscriptions', [AdminApiSubscriptionController::class, 'create']);
        $group->put('/subscriptions/{id}', [AdminApiSubscriptionController::class, 'update']);
        $group->delete('/subscriptions/{id}', [AdminApiSubscriptionController::class, 'delete']);
        $group->post('/subscriptions/{id}/participants', [AdminApiSubscriptionController::class, 'addParticipant']);
        $group->put('/subscriptions/{id}/participants/{participantId}', [AdminApiSubscriptionController::class, 'updateParticipant']);
        $group->delete('/subscriptions/{id}/participants/{participantId}', [AdminApiSubscriptionController::class, 'removeParticipant']);

        // Polls
        $group->post('/polls/{id}/close', [AdminApiPollController::class, 'close']);
        $group->delete('/polls/{id}', [AdminApiPollController::class, 'delete']);

        // Einreichungen
        $group->post('/explore/submissions/{id}/approve', [AdminApiSubmissionController::class, 'approve']);
        $group->post('/explore/submissions/{id}/reject', [AdminApiSubmissionController::class, 'reject']);

        // Moderation
        $group->post('/moderation-requests/{id}/update', [AdminApiModerationRequestController::class, 'update']);

        // Notifications
        $group->post('/notifications/send', [AdminApiNotificationController::class, 'send']);

        // On Fire
        $group->put('/on-fire/config', [AdminApiOnFireController::class, 'updateConfig']);
        $group->put('/on-fire/rules/{actionKey}', [AdminApiOnFireController::class, 'updateRule']);

        // Arcade
        $group->post('/arcade', [AdminApiArcadeController::class, 'create']);
        $group->put('/arcade/{id}', [AdminApiArcadeController::class, 'update']);
        $group->delete('/arcade/{id}', [AdminApiArcadeController::class, 'delete']);

        // Doomlings Kartenpaket & Remote-Cache-Invalidierung
        $group->post('/doomlings/pack/import', [AdminApiDoomlingsController::class, 'importPack']);
        $group->post('/doomlings/pack/invalidate-cache', [AdminApiDoomlingsController::class, 'invalidateCache']);

        // Kennzeichensammler
        $group->post('/license-plates/countries', [AdminApiLicensePlateController::class, 'createCountry']);
        $group->put('/license-plates/countries/{code}', [AdminApiLicensePlateController::class, 'updateCountry']);
        $group->delete('/license-plates/countries/{code}', [AdminApiLicensePlateController::class, 'deleteCountry']);
        $group->post('/license-plates/catalog', [AdminApiLicensePlateController::class, 'createPlate']);
        $group->put('/license-plates/catalog/{id}', [AdminApiLicensePlateController::class, 'updatePlate']);
        $group->delete('/license-plates/catalog/{id}', [AdminApiLicensePlateController::class, 'deletePlate']);
        $group->delete('/license-plates/catches/{catchId}', [AdminApiLicensePlateController::class, 'deleteCatch']);

        // Ankündigungen
        $group->post('/announcements', [AdminApiAnnouncementController::class, 'create']);
        $group->put('/announcements/{id}', [AdminApiAnnouncementController::class, 'update']);
        $group->delete('/announcements/{id}', [AdminApiAnnouncementController::class, 'delete']);

        // Rezepte
        $group->delete('/recipes/{id}', [AdminApiRecipeController::class, 'delete']);
        $group->delete('/recipes/{recipeId}/reviews/{reviewId}', [AdminApiRecipeController::class, 'deleteReview']);

        // Entdecken
        $group->delete('/explore/{id}', [AdminApiExploreController::class, 'deletePlace']);
        $group->delete('/explore/{placeId}/reviews/{reviewId}', [AdminApiExploreController::class, 'deleteReview']);

        // Forum-Inhalte
        $group->put('/forums/{forumId}/posts/{postId}/retention', [AdminApiForumController::class, 'updatePostRetention']);
        $group->delete('/forums/{forumId}/posts/{postId}', [AdminApiForumController::class, 'deletePost']);
        $group->delete('/forums/{forumId}/posts/{postId}/comments/{commentId}', [AdminApiForumController::class, 'deleteComment']);

        // Feedback
        $group->delete('/feedback/suggestions/{id}', [AdminApiFeedbackController::class, 'deleteSuggestion']);
        $group->delete('/feedback/suggestions/{suggestionId}/comments/{commentId}', [AdminApiFeedbackController::class, 'deleteComment']);

        // Kalender, Stories, Chat
        $group->delete('/calendar/events/{id}', [AdminApiCalendarController::class, 'delete']);
        $group->delete('/stories/{id}', [AdminApiStoryController::class, 'delete']);
        $group->delete('/chat/messages/{id}', [AdminApiChatController::class, 'deleteMessage']);

        // Externe Daten – Cache
        $group->delete('/external-data-cache/{id}', [AdminApiExternalDataCacheController::class, 'deleteEntry']);
        $group->delete('/external-data-cache', [AdminApiExternalDataCacheController::class, 'clear']);
    })->add($adminApiWrite)->add($requireHttps);
};
