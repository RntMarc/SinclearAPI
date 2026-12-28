<?php

namespace Sinclear\Api\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Sinclear\Api\Application\ResponseFactory;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Repository\TravelRelationRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\StoryPolicy;
use Sinclear\Api\Services\ImageService;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Services\OnFireService;
use Sinclear\Api\Services\StoryOverlayService;
use Sinclear\Api\Services\StoryReactionService;
use Sinclear\Api\Services\TripMemoryService;
use Sinclear\Api\Support\DateTimeValue;

final readonly class StoryController
{
    private const int MAX_IMAGE_SIZE = 1024 * 1024;
    private const int MAX_IMAGE_DIMENSION = 2000;
    private const int MAX_CAPTION_LENGTH = 1000;

    private const array ERROR_MAP = [
        'invalid_image' => ['error' => 'invalid_image', 'status' => 400],
        'invalid_image_encoding' => ['error' => 'invalid_image_encoding', 'status' => 400],
        'image_too_large' => ['error' => 'image_too_large', 'status' => 400],
        'invalid_image_format' => ['error' => 'invalid_image_format', 'status' => 400],
        'unsupported_image_format' => ['error' => 'unsupported_image_format', 'status' => 400],
        'image_dimensions_too_large' => ['error' => 'image_dimensions_too_large', 'status' => 400],
        'invalid_caption' => ['error' => 'invalid_caption', 'status' => 400],
        'invalid_emoji' => ['error' => 'invalid_emoji', 'status' => 400],
        'invalid_trip_id' => ['error' => 'invalid_trip_id', 'status' => 400],
        'invalid_overlays' => ['error' => 'invalid_overlays', 'status' => 400],
        'overlay_target_not_found' => ['error' => 'overlay_target_not_found', 'status' => 404],
        'overlay_target_not_public' => ['error' => 'overlay_target_not_public', 'status' => 403],
        'story_not_found' => ['error' => 'story_not_found', 'status' => 404],
        'trip_not_found' => ['error' => 'trip_not_found', 'status' => 404],
        'trip_not_ongoing' => ['error' => 'trip_not_ongoing', 'status' => 409],
        'forbidden' => ['error' => 'forbidden', 'status' => 403],
    ];

    public function __construct(
        private StoryRepository $storyRepo,
        private StoryPolicy $policy,
        private ImageService $imageService,
        private UserRepository $userRepo,
        private NotificationService $notificationService,
        private StoryReactionService $reactionService,
        private TravelRelationRepository $travelRelationRepo,
        private TripMemoryService $tripMemoryService,
        private StoryOverlayService $overlayService,
        private ?OnFireService $onFireService = null,
    ) {}

    public function feed(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);

        $stories = $this->storyRepo->findActive();
        $storyIds = array_values(array_map(
            static fn (array $s): string => (string) $s['id'],
            $stories,
        ));
        $viewedIds = $this->storyRepo->findViewedStoryIds(
            $user->id,
            $storyIds,
        );
        $viewedSet = array_fill_keys($viewedIds, true);
        $overlaysByStory = $this->overlayService->forStories($storyIds);

        $groups = [];
        foreach ($stories as $story) {
            $userId = $story['userId'];
            if (!isset($groups[$userId])) {
                $groups[$userId] = [
                    'userId' => $userId,
                    'displayName' => $story['displayName'] ?? null,
                    'avatar' => $story['userImage'] ?? null,
                    'stories' => [],
                ];
            }

            $groups[$userId]['stories'][] = [
                'id' => $story['id'],
                'tripId' => $story['tripId'] ?? null,
                'image' => $story['image'],
                'caption' => $story['caption'],
                'overlays' => $overlaysByStory[(string) $story['id']] ?? [],
                'createdAt' => self::stripFractionalSeconds($story['createdAt']),
                'expiresAt' => self::stripFractionalSeconds($story['expiresAt']),
                'viewed' => isset($viewedSet[$story['id']]),
            ];
        }

        return ResponseFactory::json(['data' => array_values($groups)], 200, $response);
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->requireUser($request);
        $body = $request->getParsedBody();

        if (empty($body['image']) || !is_string($body['image'])) {
            return ResponseFactory::json(['error' => 'invalid_image'], 400, $response);
        }

        $caption = null;
        if (isset($body['caption']) && $body['caption'] !== '') {
            if (!is_string($body['caption'])) {
                return ResponseFactory::json(['error' => 'invalid_caption'], 400, $response);
            }
            $caption = trim($body['caption']);
            if ($caption === '') {
                $caption = null;
            } elseif (strlen($caption) > self::MAX_CAPTION_LENGTH) {
                return ResponseFactory::json(['error' => 'invalid_caption'], 400, $response);
            }
        }

        $tripId = null;
        if (array_key_exists('tripId', $body) && $body['tripId'] !== null && $body['tripId'] !== '') {
            if (!is_string($body['tripId'])) {
                return ResponseFactory::json(['error' => 'invalid_trip_id'], 400, $response);
            }
            $tripId = trim($body['tripId']);
            if ($tripId === '') {
                $tripId = null;
            } else {
                try {
                    $this->tripMemoryService->assertCanAttachToTrip(
                        $user,
                        $tripId,
                        new DateTimeImmutable('now', new DateTimeZone('UTC')),
                    );
                } catch (\RuntimeException $e) {
                    return $this->errorResponse($e->getMessage(), $response);
                }
            }
        }

        $preparedOverlays = [];
        if (is_array($body) && array_key_exists('overlays', $body) && $body['overlays'] !== null) {
            try {
                $preparedOverlays = $this->overlayService->validateAndPrepare($body['overlays']);
            } catch (\RuntimeException $e) {
                return $this->errorResponse($e->getMessage(), $response);
            }
        }

        try {
            $image = $this->imageService->validate(
                $body['image'],
                self::MAX_IMAGE_SIZE,
                self::MAX_IMAGE_DIMENSION,
            );
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        $result = $this->storyRepo->createUnlessDuplicate(
            $user->id,
            $image,
            $caption,
            hash('sha256', (string) base64_decode($image, true)),
            $tripId,
            $preparedOverlays,
        );

        $story = $this->storyRepo->findById($result['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        // Identisches Bild wie die letzte eigene Story: Retry nach Timeout.
        // Bestehende Story zurückgeben, keinen zweiten Eintrag und keine
        // zweite Notification erzeugen.
        if (!$result['created']) {
            return ResponseFactory::json(['data' => $this->formatStory($story, $user)], 200, $response);
        }

        $response = ResponseFactory::json(['data' => $this->formatStory($story, $user)], 201, $response);

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        try {
            $mentionedUserIds = StoryOverlayService::extractMentionedUserIds($preparedOverlays, $user->id);
            $this->notifyOnStoryCreated($user->id, $result['id'], $mentionedUserIds);
        } catch (\Throwable) {
        }

        $this->onFireService?->record($user->id, 'story_post');

        return $response;
    }

    public function get(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        if (!$this->canAccess($user, $story)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json(['data' => $this->formatStory($story, $user)], 200, $response);
    }

    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        if (!$this->policy->canDelete($user, $story['userId'])) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $this->storyRepo->delete($story['id']);
        return ResponseFactory::noContent($response);
    }

    public function setMemory(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        if (!$this->policy->canAttachMemory($user, $story['userId'])) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $body = $request->getParsedBody();
        $tripId = is_array($body) && isset($body['tripId']) && is_string($body['tripId'])
            ? trim($body['tripId'])
            : '';
        if ($tripId === '') {
            return ResponseFactory::json(['error' => 'invalid_trip_id'], 400, $response);
        }

        $createdAtUtc = DateTimeValue::fromDatabase((string) $story['createdAt'])
            ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));

        try {
            $this->tripMemoryService->assertCanAttachToTrip($user, $tripId, $createdAtUtc);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        $this->storyRepo->setTripId($story['id'], $tripId);
        $updated = $this->storyRepo->findById($story['id']);
        if ($updated === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        return ResponseFactory::json(['data' => $this->formatStory($updated, $user)], 200, $response);
    }

    public function removeMemory(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        $tripId = $story['tripId'] ?? null;
        $tripRole = is_string($tripId) && $tripId !== ''
            ? $this->travelRelationRepo->getRole($user->id, $tripId)
            : null;

        if (!$this->policy->canDetachMemory($user, $story['userId'], $tripRole)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $this->storyRepo->setTripId($story['id'], null);

        return ResponseFactory::noContent($response);
    }

    public function markViewed(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        if (!$this->canAccess($user, $story)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $this->storyRepo->markViewed($story['id'], $user->id);
        if (($story['userId'] ?? '') !== $user->id) {
            $this->onFireService?->record($user->id, 'story_view', (string) $story['userId']);
        }

        return ResponseFactory::json(['data' => ['viewed' => true]], 200, $response);
    }

    public function getViewers(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        if (!$this->policy->canViewViewers($user, $story['userId'])) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $viewers = $this->storyRepo->findViewers($story['id']);

        $formatted = array_map(function (array $v): array {
            return [
                'userId' => $v['userId'],
                'displayName' => $v['displayName'] ?? null,
                'avatar' => $v['image'] ?? null,
                'viewedAt' => self::stripFractionalSeconds($v['viewedAt']),
            ];
        }, $viewers);

        return ResponseFactory::json(['data' => $formatted], 200, $response);
    }

    public function getReactions(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        if (!$this->canAccess($user, $story)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json(
            ['data' => $this->reactionService->forStory($story['id'])],
            200,
            $response,
        );
    }

    public function react(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        if (!$this->canAccess($user, $story)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        if (!$this->policy->canReact($user, $story['userId'])) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        $body = $request->getParsedBody();
        $emoji = is_array($body) && isset($body['emoji']) && is_string($body['emoji'])
            ? $body['emoji']
            : '';

        try {
            $reactions = $this->reactionService->react($story['id'], $user->id, $emoji);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), $response);
        }

        if (($story['userId'] ?? '') !== $user->id) {
            $this->onFireService?->record($user->id, 'story_reaction', (string) $story['userId']);
        }

        return ResponseFactory::json(['data' => $reactions], 200, $response);
    }

    public function unreact(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->requireUser($request);

        $story = $this->storyRepo->findById($args['id']);
        if ($story === null) {
            return ResponseFactory::json(['error' => 'story_not_found'], 404, $response);
        }

        if (!$this->canAccess($user, $story)) {
            return ResponseFactory::json(['error' => 'forbidden'], 403, $response);
        }

        return ResponseFactory::json(
            ['data' => $this->reactionService->unreact($story['id'], $user->id)],
            200,
            $response,
        );
    }

    /**
     * @param array<string, mixed> $story
     */
    private function canAccess(AuthenticatedUser $user, array $story): bool
    {
        $tripId = isset($story['tripId']) && is_string($story['tripId']) && $story['tripId'] !== ''
            ? $story['tripId']
            : null;
        $expiresAt = DateTimeValue::fromDatabase(isset($story['expiresAt']) ? (string) $story['expiresAt'] : null);
        $isExpired = $expiresAt !== null && $expiresAt <= new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $isParticipant = false;
        if ($isExpired && $tripId !== null && !$user->isAdmin) {
            $isParticipant = $this->travelRelationRepo->isParticipant($user->id, $tripId);
        }

        return $this->policy->canAccessStory($user, $tripId, $isExpired, $isParticipant);
    }

    /**
     * @param list<string> $mentionedUserIds
     */
    private function notifyOnStoryCreated(string $authorId, string $storyId, array $mentionedUserIds = []): void
    {
        $mentionedSet = [];
        foreach ($mentionedUserIds as $mentionedId) {
            if ($mentionedId !== '' && $mentionedId !== $authorId) {
                $mentionedSet[$mentionedId] = true;
            }
        }

        $author = $this->userRepo->findById($authorId);
        $authorName = isset($author['displayName']) ? trim((string) $author['displayName']) : '';

        $mentionBody = $authorName !== ''
            ? $authorName . ' hat dich in einer Story erwähnt.'
            : '';

        foreach (array_keys($mentionedSet) as $mentionedUserId) {
            $this->notificationService->create(
                userId: $mentionedUserId,
                type: 'story_mention',
                title: '',
                body: $mentionBody,
                data: [
                    ['relation' => 'story_author', 'object' => 'User', 'identifier' => $authorId],
                    ['relation' => 'story', 'object' => 'Story', 'identifier' => $storyId],
                    ['relation' => 'mentioned_user', 'object' => 'User', 'identifier' => $mentionedUserId],
                ],
            );
        }

        $recipientIds = array_filter(
            $this->userRepo->findAllIds(),
            static fn (string $id): bool => $id !== $authorId && !isset($mentionedSet[$id]),
        );

        $body = $authorName !== ''
            ? $authorName . ' hat eine neue Story veröffentlicht.'
            : '';

        foreach ($recipientIds as $recipientId) {
            $this->notificationService->create(
                userId: $recipientId,
                type: 'story_post',
                title: '',
                body: $body,
                data: [
                    ['relation' => 'story_author', 'object' => 'User', 'identifier' => $authorId],
                    ['relation' => 'story', 'object' => 'Story', 'identifier' => $storyId],
                ],
            );
        }
    }

    /**
     * @param array<string, mixed> $story Raw story row incl. userDisplayName/userImage/tripName
     */
    private function formatStory(array $story, AuthenticatedUser $user): array
    {
        $storyId = (string) $story['id'];
        $viewedIds = $this->storyRepo->findViewedStoryIds($user->id, [$storyId]);
        $overlays = $this->overlayService->forStories([$storyId])[$storyId] ?? [];

        return [
            'id' => $storyId,
            'tripId' => $story['tripId'] ?? null,
            'tripName' => $story['tripName'] ?? null,
            'userId' => $story['userId'],
            'user' => [
                'id' => $story['userId'],
                'displayName' => $story['userDisplayName'] ?? null,
                'avatar' => $story['userImage'] ?? null,
            ],
            'image' => $story['image'],
            'caption' => $story['caption'],
            'overlays' => $overlays,
            'createdAt' => self::stripFractionalSeconds($story['createdAt']),
            'expiresAt' => self::stripFractionalSeconds($story['expiresAt']),
            'viewed' => $viewedIds !== [],
            'viewCount' => $this->storyRepo->countViews($storyId),
        ];
    }

    /**
     * Strip fractional seconds from datetime(3) values.
     * MySQL datetime(3) returns "YYYY-MM-DD HH:MM:SS.fff"; the API
     * contracts require "YYYY-MM-DD HH:MM:SS" (no milliseconds).
     */
    private static function stripFractionalSeconds(string $datetime): string
    {
        $dot = strpos($datetime, '.');
        return $dot !== false ? substr($datetime, 0, $dot) : $datetime;
    }

    private function errorResponse(string $message, ResponseInterface $response): ResponseInterface
    {
        $mapped = self::ERROR_MAP[$message] ?? null;
        if ($mapped !== null) {
            return ResponseFactory::json(['error' => $mapped['error']], $mapped['status'], $response);
        }
        return ResponseFactory::json(['error' => 'internal_error'], 500, $response);
    }

    private function requireUser(ServerRequestInterface $request): AuthenticatedUser
    {
        $user = $request->getAttribute(AuthenticatedUser::class);
        if (!$user instanceof AuthenticatedUser) {
            throw new \RuntimeException('Authentication required');
        }
        return $user;
    }
}
