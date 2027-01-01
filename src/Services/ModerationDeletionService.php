<?php

namespace Sinclear\Api\Services;

use Sinclear\Api\Repository\CalendarEventRepository;
use Sinclear\Api\Repository\DirectMessageRepository;
use Sinclear\Api\Repository\DiscoverReviewRepository;
use Sinclear\Api\Repository\FeedbackCommentRepository;
use Sinclear\Api\Repository\FeedbackSuggestionRepository;
use Sinclear\Api\Repository\FeedPostCommentRepository;
use Sinclear\Api\Repository\FeedPostRepository;
use Sinclear\Api\Repository\LicensePlateCatchRepository;
use Sinclear\Api\Repository\ColorHuntRepository;
use Sinclear\Api\Repository\RecipeRepository;
use Sinclear\Api\Repository\RecipeReviewRepository;
use Sinclear\Api\Repository\StoryRepository;
use Sinclear\Api\Repository\SubscriptionRepository;
use Sinclear\Api\Repository\TravelAccommodationRepository;
use Sinclear\Api\Repository\TravelEventRepository;
use Sinclear\Api\Repository\TravelTicketRepository;
use Sinclear\Api\Repository\TravelTripRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;

/**
 * Zentrale Loeschlogik fuer Moderations-Anfragen.
 *
 * Die ressourcen-nahen Admin-Endpunkte delegieren hierher, ebenso der
 * session-basierte HTML-Endpunkt. Fehlende Objekte gelten als bereits
 * geloescht (idempotent); falsche Parent-Zuordnungen werden als
 * object_not_found abgewiesen.
 */
final readonly class ModerationDeletionService
{
    private const array LABELS = [
        'user' => 'Nutzerprofil',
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

    public function __construct(
        private UserRepository $userRepo,
        private RecipeRepository $recipeRepo,
        private ExploreService $exploreService,
        private FeedPostRepository $postRepo,
        private FeedPostCommentRepository $postCommentRepo,
        private ForumService $forumService,
        private RecipeService $recipeService,
        private RecipeReviewRepository $recipeReviewRepo,
        private DiscoverReviewRepository $discoverReviewRepo,
        private ReviewService $reviewService,
        private FeedbackService $feedbackService,
        private FeedbackSuggestionRepository $feedbackSuggestionRepo,
        private FeedbackCommentRepository $feedbackCommentRepo,
        private TravelTripRepository $tripRepo,
        private TravelEventRepository $travelEventRepo,
        private TravelAccommodationRepository $accommodationRepo,
        private TravelTicketRepository $ticketRepo,
        private TravelService $travelService,
        private SubscriptionRepository $subscriptionRepo,
        private SubscriptionService $subscriptionService,
        private CalendarEventRepository $calendarEventRepo,
        private CalendarEventService $calendarEventService,
        private StoryRepository $storyRepo,
        private DirectMessageRepository $directMessageRepo,
        private DirectMessageService $directMessageService,
        private LicensePlateCatchRepository $licensePlateCatchRepo,
        private LicensePlateService $licensePlateService,
        private ColorHuntRepository $colorHuntRepo,
        private ColorHuntService $colorHuntService,
    ) {}

    /**
     * Liefert die Loesch-Metadaten fuer eine Moderations-Anfrage.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function resolveTarget(array $request): array
    {
        $objectType = (string) ($request['objectType'] ?? '');
        $objectId = (string) ($request['objectId'] ?? '');
        $label = self::LABELS[$objectType] ?? $objectType;

        if ($objectType === 'user') {
            return [
                'objectType' => $objectType,
                'objectId' => $objectId,
                'label' => $label,
                'exists' => $this->userRepo->findById($objectId) !== null,
                'deletable' => false,
                'method' => null,
                'path' => null,
                'reason' => 'user_account_deletion_not_supported',
            ];
        }

        if (!array_key_exists($objectType, self::LABELS)) {
            return [
                'objectType' => $objectType,
                'objectId' => $objectId,
                'label' => $label,
                'exists' => false,
                'deletable' => false,
                'method' => null,
                'path' => null,
                'reason' => 'unsupported_object_type',
            ];
        }

        $resolved = $this->resolveObject($objectType, $objectId);

        return [
            'objectType' => $objectType,
            'objectId' => $objectId,
            'label' => $label,
            'exists' => $resolved['exists'],
            'deletable' => true,
            'method' => 'DELETE',
            'path' => $resolved['path'],
            'reason' => null,
        ];
    }

    /**
     * Loescht das referenzierte Objekt einer Moderations-Anfrage.
     *
     * @param array<string, mixed> $request
     * @return array{deleted: bool, alreadyDeleted: bool}
     */
    public function deleteForRequest(array $request, AuthenticatedUser $admin): array
    {
        $deleted = $this->deleteByType(
            (string) ($request['objectType'] ?? ''),
            (string) ($request['objectId'] ?? ''),
            $admin,
        );

        return [
            'deleted' => $deleted,
            'alreadyDeleted' => !$deleted,
        ];
    }

    /**
     * Ressourcen-nahe Loeschung. Gibt false zurueck, wenn das Objekt bereits
     * fehlt; wirft object_not_found bei inkonsistenten Parent-IDs.
     */
    public function deleteByType(string $objectType, string $objectId, AuthenticatedUser $admin): bool
    {
        return match ($objectType) {
            'recipe' => $this->deleteRecipe($objectId),
            'explore_place' => $this->deleteExplorePlace($objectId),
            'forum_post' => $this->deleteForumPost($objectId),
            'recipe_review' => $this->deleteRecipeReview($objectId),
            'forum_comment' => $this->deleteForumComment($objectId),
            'explore_comment' => $this->deleteExploreComment($objectId),
            'feedback_suggestion' => $this->deleteFeedbackSuggestion($objectId, $admin),
            'feedback_comment' => $this->deleteFeedbackComment($objectId, $admin),
            'travel_trip' => $this->deleteTrip($objectId),
            'travel_event' => $this->deleteEvent($objectId),
            'travel_accommodation' => $this->deleteAccommodation($objectId, $admin),
            'travel_ticket' => $this->deleteTicket($objectId),
            'subscription' => $this->deleteSubscription($objectId),
            'calendar_event' => $this->calendarEventService->deleteAsAdmin($objectId),
            'story' => $this->deleteStory($objectId),
            'chat_message' => $this->directMessageService->hardDeleteMessageAsAdmin($objectId),
            'license_plate_entry' => $this->licensePlateService->deleteCatchAsAdmin($objectId),
            'color_hunt_entry' => $this->colorHuntService->deleteEntryAsAdmin($objectId),
            'user' => throw new \RuntimeException('unsupported_object_type'),
            default => throw new \RuntimeException('unsupported_object_type'),
        };
    }

    /** @return array{exists: bool, path: ?string} */
    private function resolveObject(string $objectType, string $objectId): array
    {
        return match ($objectType) {
            'recipe' => [
                'exists' => $this->recipeRepo->findById($objectId) !== null,
                'path' => '/admin-api/recipes/' . $objectId,
            ],
            'explore_place' => [
                'exists' => $this->exploreService->getPlace($objectId) !== null,
                'path' => '/admin-api/explore/' . $objectId,
            ],
            'forum_post' => $this->resolveForumPost($objectId),
            'recipe_review' => $this->resolveRecipeReview($objectId),
            'forum_comment' => $this->resolveForumComment($objectId),
            'explore_comment' => $this->resolveExploreComment($objectId),
            'feedback_suggestion' => [
                'exists' => $this->feedbackSuggestionRepo->findById($objectId) !== null,
                'path' => '/admin-api/feedback/suggestions/' . $objectId,
            ],
            'feedback_comment' => $this->resolveFeedbackComment($objectId),
            'travel_trip' => [
                'exists' => $this->tripRepo->findById($objectId) !== null,
                'path' => '/admin-api/travel/trips/' . $objectId,
            ],
            'travel_event' => [
                'exists' => $this->travelEventRepo->findById($objectId) !== null,
                'path' => '/admin-api/travel/events/' . $objectId,
            ],
            'travel_accommodation' => [
                'exists' => $this->accommodationRepo->findById($objectId) !== null,
                'path' => '/admin-api/travel/accommodations/' . $objectId,
            ],
            'travel_ticket' => [
                'exists' => $this->ticketRepo->findById($objectId) !== null,
                'path' => '/admin-api/travel/tickets/' . $objectId,
            ],
            'subscription' => [
                'exists' => $this->subscriptionRepo->findById($objectId) !== null,
                'path' => '/admin-api/subscriptions/' . $objectId,
            ],
            'calendar_event' => [
                'exists' => $this->calendarEventRepo->findById($objectId) !== null,
                'path' => '/admin-api/calendar/events/' . $objectId,
            ],
            'story' => [
                'exists' => $this->storyRepo->findById($objectId) !== null,
                'path' => '/admin-api/stories/' . $objectId,
            ],
            'chat_message' => $this->resolveChatMessage($objectId),
            'license_plate_entry' => [
                'exists' => $this->licensePlateCatchRepo->findById($objectId) !== null,
                'path' => '/admin-api/license-plates/catches/' . $objectId,
            ],
            'color_hunt_entry' => [
                'exists' => $this->colorHuntRepo->findEntryById($objectId) !== null,
                'path' => null,
            ],
            default => ['exists' => false, 'path' => null],
        };
    }

    /** @return array{exists: bool, path: ?string} */
    private function resolveForumPost(string $postId): array
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null) {
            return ['exists' => false, 'path' => null];
        }

        return [
            'exists' => true,
            'path' => '/admin-api/forums/' . (string) $post['forumId'] . '/posts/' . $postId,
        ];
    }

    /** @return array{exists: bool, path: ?string} */
    private function resolveRecipeReview(string $reviewId): array
    {
        $review = $this->recipeReviewRepo->findById($reviewId);
        if ($review === null) {
            return ['exists' => false, 'path' => null];
        }

        return [
            'exists' => true,
            'path' => '/admin-api/recipes/' . (string) $review['recipeId'] . '/reviews/' . $reviewId,
        ];
    }

    /** @return array{exists: bool, path: ?string} */
    private function resolveForumComment(string $commentId): array
    {
        $comment = $this->postCommentRepo->findById($commentId);
        if ($comment === null) {
            return ['exists' => false, 'path' => null];
        }

        $post = $this->postRepo->findById((string) $comment['postId']);
        if ($post === null) {
            return ['exists' => false, 'path' => null];
        }

        return [
            'exists' => true,
            'path' => '/admin-api/forums/' . (string) $post['forumId']
                . '/posts/' . (string) $comment['postId']
                . '/comments/' . $commentId,
        ];
    }

    /** @return array{exists: bool, path: ?string} */
    private function resolveExploreComment(string $reviewId): array
    {
        $review = $this->discoverReviewRepo->findById($reviewId);
        if ($review === null) {
            return ['exists' => false, 'path' => null];
        }

        return [
            'exists' => true,
            'path' => '/admin-api/explore/' . (string) $review['placeId'] . '/reviews/' . $reviewId,
        ];
    }

    /** @return array{exists: bool, path: ?string} */
    private function resolveFeedbackComment(string $commentId): array
    {
        $comment = $this->feedbackCommentRepo->findById($commentId);
        if ($comment === null) {
            return ['exists' => false, 'path' => null];
        }

        return [
            'exists' => true,
            'path' => '/admin-api/feedback/suggestions/' . (string) $comment['suggestionId']
                . '/comments/' . $commentId,
        ];
    }

    /** @return array{exists: bool, path: ?string} */
    private function resolveChatMessage(string $messageId): array
    {
        $message = $this->directMessageRepo->findById($messageId);
        $exists = $message !== null && ($message['deletedAt'] ?? null) === null;

        return [
            'exists' => $exists,
            'path' => '/admin-api/chat/messages/' . $messageId,
        ];
    }

    private function deleteRecipe(string $id): bool
    {
        if ($this->recipeRepo->findById($id) === null) {
            return false;
        }

        $this->recipeRepo->delete($id);

        return true;
    }

    private function deleteExplorePlace(string $id): bool
    {
        if ($this->exploreService->getPlace($id) === null) {
            return false;
        }

        $this->exploreService->deletePlace($id);

        return true;
    }

    private function deleteForumPost(string $postId): bool
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null) {
            return false;
        }

        $this->forumService->deletePost((string) $post['forumId'], $postId);

        return true;
    }

    private function deleteRecipeReview(string $reviewId): bool
    {
        if ($this->recipeReviewRepo->findById($reviewId) === null) {
            return false;
        }

        $this->recipeService->deleteReview($reviewId);

        return true;
    }

    private function deleteForumComment(string $commentId): bool
    {
        $comment = $this->postCommentRepo->findById($commentId);
        if ($comment === null) {
            return false;
        }

        $post = $this->postRepo->findById((string) $comment['postId']);
        if ($post === null) {
            throw new \RuntimeException('object_not_found');
        }

        $this->forumService->deleteComment((string) $comment['postId'], $commentId);

        return true;
    }

    private function deleteExploreComment(string $reviewId): bool
    {
        if ($this->discoverReviewRepo->findById($reviewId) === null) {
            return false;
        }

        $this->reviewService->deleteReview($reviewId);

        return true;
    }

    private function deleteFeedbackSuggestion(string $id, AuthenticatedUser $admin): bool
    {
        if ($this->feedbackSuggestionRepo->findById($id) === null) {
            return false;
        }

        $this->feedbackService->deleteSuggestion($id, $admin->id, true);

        return true;
    }

    private function deleteFeedbackComment(string $commentId, AuthenticatedUser $admin): bool
    {
        $comment = $this->feedbackCommentRepo->findById($commentId);
        if ($comment === null) {
            return false;
        }

        $this->feedbackService->deleteComment(
            (string) $comment['suggestionId'],
            $commentId,
            $admin->id,
            true,
        );

        return true;
    }

    private function deleteTrip(string $id): bool
    {
        if ($this->tripRepo->findById($id) === null) {
            return false;
        }

        $this->travelService->deleteTripAsAdmin($id);

        return true;
    }

    private function deleteEvent(string $id): bool
    {
        if ($this->travelEventRepo->findById($id) === null) {
            return false;
        }

        $this->travelService->deleteEventAsAdmin($id);

        return true;
    }

    private function deleteAccommodation(string $id, AuthenticatedUser $admin): bool
    {
        if ($this->accommodationRepo->findById($id) === null) {
            return false;
        }

        $this->travelService->deleteAccommodationGlobally($admin, $id);

        return true;
    }

    private function deleteTicket(string $id): bool
    {
        if ($this->ticketRepo->findById($id) === null) {
            return false;
        }

        $this->ticketRepo->delete($id);

        return true;
    }

    private function deleteSubscription(string $id): bool
    {
        if ($this->subscriptionRepo->findById($id) === null) {
            return false;
        }

        $this->subscriptionService->delete($id);

        return true;
    }

    private function deleteStory(string $id): bool
    {
        if ($this->storyRepo->findById($id) === null) {
            return false;
        }

        $this->storyRepo->delete($id);

        return true;
    }
}
