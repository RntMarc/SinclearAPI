<?php

namespace Sinclear\Api\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ResponseException;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\NotificationRepository;
use Sinclear\Api\Repository\PushSubscriptionRepository;

final readonly class NotificationService
{
    private const CONTENT_TEMPLATES = [
        'forum_reply' => [
            'title' => 'Neue Antwort auf deinen Kommentar',
            'text' => 'Jemand hat auf deinen Kommentar geantwortet.',
        ],
        'forum_comment' => [
            'title' => 'Neuer Kommentar zu deinem Beitrag',
            'text' => 'Jemand hat deinen Beitrag kommentiert.',
        ],
        'story_post' => [
            'title' => 'Neue Story',
            'text' => 'Jemand hat eine neue Story veröffentlicht.',
        ],
        'story_mention' => [
            'title' => 'Du wurdest in einer Story erwähnt',
            'text' => 'Jemand hat dich in einer Story erwähnt.',
        ],
        'trip_user_added' => [
            'title' => 'Du wurdest zu einer Reise hinzugefügt',
            'text' => '',
        ],
        'trip_user_added_others' => [
            'title' => 'Neuer Teilnehmer auf der Reise',
            'text' => '',
        ],
        'standalone_event_user_added' => [
            'title' => 'Du wurdest zu einem Event hinzugefügt',
            'text' => '',
        ],
        'standalone_event_user_added_others' => [
            'title' => 'Neuer Teilnehmer beim Event',
            'text' => '',
        ],
        'trip_event_user_added' => [
            'title' => 'Du wurdest zu einem Event hinzugefügt',
            'text' => '',
        ],
        'trip_event_user_added_others' => [
            'title' => 'Neuer Teilnehmer beim Event',
            'text' => '',
        ],
        'trip_event_added' => [
            'title' => 'Neues Event auf der Reise',
            'text' => '',
        ],
        'trip_ticket_added' => [
            'title' => 'Neues Ticket für die Reise',
            'text' => '',
        ],
        'standalone_event_ticket_added' => [
            'title' => 'Neues Ticket für das Event',
            'text' => '',
        ],
        'trip_event_ticket_added' => [
            'title' => 'Neues Ticket für das Event',
            'text' => '',
        ],
        'trip_accommodation_added' => [
            'title' => 'Hotel-Zuweisung',
            'text' => '',
        ],
        'trip_info_changed' => [
            'title' => 'Reise-Informationen geändert',
            'text' => '',
        ],
        'standalone_event_info_changed' => [
            'title' => 'Event-Informationen geändert',
            'text' => '',
        ],
        'trip_event_info_changed' => [
            'title' => 'Event-Informationen geändert',
            'text' => '',
        ],
        'trip_subscription_added' => [
            'title' => 'Neues Abo verknüpft',
            'text' => '',
        ],
        'direct_message' => [
            'title' => 'Neue Nachricht',
            'text' => '',
        ],
        'forum_post' => [
            'title' => 'Neuer Beitrag im Forum',
            'text' => 'Jemand hat einen neuen Beitrag im Forum veröffentlicht.',
        ],
        'forum_upvote' => [
            'title' => 'Neue Bewertung',
            'text' => 'Jemand hat deinen Beitrag positiv bewertet.',
        ],
        'poll_invite' => [
            'title' => 'Neue Umfrage-Einladung',
            'text' => '',
        ],
        'poll_counter_proposal' => [
            'title' => 'Neuer Gegenvorschlag',
            'text' => '',
        ],
        'poll_finalized' => [
            'title' => 'Umfrage aktualisiert',
            'text' => '',
        ],
        'poll_deadline_reminder' => [
            'title' => 'Erinnerung: Umfrage endet bald',
            'text' => '',
        ],
        'trip_leader_appointed' => [
            'title' => 'Du bist jetzt Reiseleiter',
            'text' => '',
        ],
        'trip_leader_appointed_others' => [
            'title' => 'Neuer Reiseleiter auf der Reise',
            'text' => '',
        ],
        'trip_leader_removed' => [
            'title' => 'Du bist nicht mehr Reiseleiter',
            'text' => '',
        ],
        'trip_leader_removed_others' => [
            'title' => 'Reiseleiter geändert',
            'text' => '',
        ],
        'standalone_event_leader_appointed' => [
            'title' => 'Du bist jetzt Veranstalter',
            'text' => '',
        ],
        'standalone_event_leader_appointed_others' => [
            'title' => 'Neuer Veranstalter beim Event',
            'text' => '',
        ],
        'standalone_event_leader_removed' => [
            'title' => 'Du bist nicht mehr Veranstalter',
            'text' => '',
        ],
        'standalone_event_leader_removed_others' => [
            'title' => 'Veranstalter geändert',
            'text' => '',
        ],
        'standalone_event_converted_to_trip' => [
            'title' => 'Event wurde zu einer Reise hinzugefügt',
            'text' => '',
        ],
        'trip_event_converted_to_standalone' => [
            'title' => 'Event wurde von der Reise gelöst',
            'text' => '',
        ],
        'trip_planning_invite' => [
            'title' => 'Einladung zur Reiseplanung',
            'text' => '',
        ],
        'trip_planning_response' => [
            'title' => 'Rückmeldung zur Reiseplanung',
            'text' => '',
        ],
        'trip_planning_finalized' => [
            'title' => 'Festlegung in der Reiseplanung',
            'text' => '',
        ],
        'trip_planning_activated' => [
            'title' => 'Reiseplanung abgeschlossen',
            'text' => '',
        ],
        'announcement' => [
            'title' => 'Neue Ankündigung',
            'text' => 'Eine neue Ankündigung ist verfügbar.',
        ],
        'license_plate_found' => [
            'title' => 'Neues Kennzeichen gesichtet',
            'text' => 'Jemand hat ein neues Kennzeichen gesammelt.',
        ],
        'license_plate_daily_digest' => [
            'title' => 'Tageszusammenfassung Kennzeichensammler',
            'text' => 'Neue Kennzeichen wurden heute gesammelt.',
        ],
        'bowling_match_added' => [
            'title' => 'Neues Bowling-Match',
            'text' => 'Du wurdest in einem Bowling-Match eingetragen.',
        ],
        'color_hunt_invite' => [
            'title' => 'Einladung zu Color Hunt',
            'text' => 'Du wurdest zu einer Color-Hunt-Runde eingeladen.',
        ],
        'color_hunt_ended' => [
            'title' => 'Color Hunt beendet',
            'text' => 'Eine Color-Hunt-Runde ist beendet — alle Boards sind freigeschaltet.',
        ],
        'doomlings_invite' => [
            'title' => 'Einladung zu Doomlings',
            'text' => 'Du wurdest zu einer Doomlings-Partie eingeladen.',
        ],
        'doomlings_your_turn' => [
            'title' => 'Du bist dran in Doomlings!',
            'text' => 'Deine Mitspieler warten auf deinen nächsten Zug.',
        ],
        'doomlings_match_ended' => [
            'title' => 'Doomlings-Partie beendet',
            'text' => 'Die Welt ist untergegangen – schau dir den Endstand an.',
        ],
        'doomlings_tabletop_added' => [
            'title' => 'Neue Doomlings-Tischrunde',
            'text' => 'Du wurdest in einer Doomlings-Tischrunde eingetragen.',
        ],
    ];

    public function __construct(
        private NotificationRepository $notificationRepo,
        private PushSubscriptionRepository $pushSubRepo,
        private NotificationPreferenceService $preferenceService,
        private ?WebPush $webPush = null,
        private ?Client $httpClient = null,
        private ?LoggerInterface $logger = null,
        private ?FcmPushService $fcmPush = null,
    ) {}

    public function create(string $userId, string $type, string $title, string $body, ?array $data = null, bool $respectPreferences = true, ?string $dedupeKey = null, bool $suppressPush = false): ?string
    {
        $type = trim($type);
        $title = trim($title);
        $body = trim($body);

        if ($type === '') {
            throw new \InvalidArgumentException('type is required');
        }

        if ($respectPreferences && !$this->preferenceService->shouldSend($userId, $type, $data)) {
            return null;
        }

        $data = $this->normalizeData($type, $data);

        $template = self::CONTENT_TEMPLATES[$type] ?? [];
        $generatedTitle = $template['title'] ?? '';
        $generatedText = $template['text'] ?? '';
        $title = $title !== '' ? $title : $generatedTitle;
        $text = $body !== '' ? $body : $generatedText;

        $recordData = [
            'userId' => $userId,
            'type' => $type,
            'title' => $title,
            'body' => $text,
            'data' => $data,
            'dedupeKey' => $dedupeKey,
        ];

        // Coalesced upsert when dedupeKey is provided
        if ($dedupeKey !== null) {
            $existing = $this->notificationRepo->findUnreadByDedupeKey($userId, $dedupeKey);
            $record = $this->notificationRepo->coalescedUpsert($recordData, $existing);
        } else {
            $record = $this->notificationRepo->create($recordData);
        }

        $notification = [
            'id' => $record['id'],
            'type' => $type,
            'title' => $title,
            'text' => $text,
            'data' => $data,
            'createdAt' => $record['createdAt'],
        ];

        if (!$suppressPush) {
            $this->sendWebPush($userId, $notification);
            $this->sendUnifiedPush($userId, $notification);
            $this->fcmPush?->sendWakeupToUser($userId, $record['id']);
        }

        return $record['id'];
    }


    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>|null
     */
    private function normalizeData(string $type, ?array $data): ?array
    {
        return match ($type) {
            'forum_reply' => $this->normalizeForumReplyData($data),
            'forum_comment' => $this->normalizeForumCommentData($data),
            'story_post' => $this->normalizeStoryPostData($data),
            'story_mention' => $this->normalizeSimpleRelations(
                $type,
                $data,
                [
                    'story_author' => 'User',
                    'story' => 'Story',
                    'mentioned_user' => 'User',
                ],
            ),
            'trip_user_added', 'trip_user_added_others' => $this->normalizeTripUserAddedData($data),
            'standalone_event_user_added', 'standalone_event_user_added_others' => $this->normalizeStandaloneEventUserAddedData($data),
            'trip_event_user_added', 'trip_event_user_added_others' => $this->normalizeTripEventUserAddedData($data),
            'trip_event_added' => $this->normalizeTripEventAddedData($data),
            'trip_ticket_added' => $this->normalizeTripTicketAddedData($data),
            'standalone_event_ticket_added' => $this->normalizeStandaloneEventTicketAddedData($data),
            'trip_event_ticket_added' => $this->normalizeTripEventTicketAddedData($data),
            'trip_accommodation_added' => $this->normalizeTripAccommodationAddedData($data),
            'trip_info_changed' => $this->normalizeTripInfoChangedData($data),
            'standalone_event_info_changed' => $this->normalizeStandaloneEventInfoChangedData($data),
            'trip_event_info_changed' => $this->normalizeTripEventInfoChangedData($data),
            'trip_subscription_added' => $this->normalizeTripSubscriptionAddedData($data),
            'direct_message' => $this->normalizeDirectMessageData($data),
            'forum_post' => $this->normalizeForumPostData($data),
            'forum_upvote' => $this->normalizeForumUpvoteData($data),
            'poll_invite' => $this->normalizePollInviteData($data),
            'poll_counter_proposal' => $this->normalizePollCounterProposalData($data),
            'poll_finalized' => $this->normalizePollFinalizedData($data),
            'poll_deadline_reminder' => $this->normalizePollDeadlineReminderData($data),
            'trip_leader_appointed', 'trip_leader_appointed_others',
            'trip_leader_removed', 'trip_leader_removed_others' => $this->normalizeTravelRoleChangedData($type, $data),
            'standalone_event_leader_appointed', 'standalone_event_leader_appointed_others',
            'standalone_event_leader_removed', 'standalone_event_leader_removed_others' => $this->normalizeTravelRoleChangedData($type, $data),
            'standalone_event_converted_to_trip' => $this->normalizeTravelConvertedData($type, $data, true),
            'trip_event_converted_to_standalone' => $this->normalizeTravelConvertedData($type, $data, false),
            'trip_planning_invite' => $this->normalizeSimpleRelations(
                $type,
                $data,
                ['trip' => 'Trip', 'inviter' => 'User'],
            ),
            'trip_planning_response' => $this->normalizeSimpleRelations(
                $type,
                $data,
                ['trip' => 'Trip', 'responder' => 'User'],
            ),
            'trip_planning_finalized' => $this->normalizeSimpleRelations(
                $type,
                $data,
                ['trip' => 'Trip'],
                [
                    'date_option' => 'TravelPlanDateOption',
                    'accommodation_option' => 'TravelPlanAccommodationOption',
                    'event' => 'TravelPlanEvent',
                ],
            ),
            'trip_planning_activated' => $this->normalizeSimpleRelations(
                $type,
                $data,
                ['trip' => 'Trip'],
            ),
            'announcement' => $this->normalizeSimpleRelations(
                $type,
                $data,
                ['announcement' => 'Announcement'],
                ['created_by' => 'User'],
            ),
            'license_plate_found' => $this->normalizeSimpleRelations(
                $type,
                $data,
                [
                    'plate' => 'LicensePlate',
                    'finder' => 'User',
                    'catch' => 'LicensePlateCatch',
                ],
            ),
            'license_plate_daily_digest' => $this->normalizeSimpleRelations(
                $type,
                $data,
                [
                    'digest_date' => 'LicensePlateDigest',
                ],
            ),
            'bowling_match_added' => $this->normalizeSimpleRelations(
                $type,
                $data,
                [
                    'match' => 'BowlingMatch',
                    'added_by' => 'User',
                    'added_user' => 'User',
                ],
            ),
            'color_hunt_invite' => $this->normalizeSimpleRelations(
                $type,
                $data,
                [
                    'actor' => 'User',
                    'color_hunt_round' => 'ColorHuntRound',
                ],
            ),
            'color_hunt_ended' => $this->normalizeSimpleRelations(
                $type,
                $data,
                [
                    'color_hunt_round' => 'ColorHuntRound',
                ],
            ),
            'doomlings_invite', 'doomlings_your_turn', 'doomlings_match_ended' => $this->normalizeSimpleRelations(
                $type,
                $data,
                [
                    'doomlings_match' => 'DoomlingsMatch',
                ],
            ),
            'doomlings_tabletop_added' => $this->normalizeSimpleRelations(
                $type,
                $data,
                [
                    'doomlings_tabletop' => 'DoomlingsTabletopMatch',
                ],
            ),
            default => throw new \InvalidArgumentException('unsupported notification type'),
        };
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTravelRoleChangedData(string $type, ?array $data): array
    {
        $isEvent = str_starts_with($type, 'standalone_event_');
        $required = $isEvent
            ? ['event' => 'Event', 'changed_user' => 'User']
            : ['trip' => 'Trip', 'changed_user' => 'User'];

        return $this->normalizeSimpleRelations($type, $data, $required, ['changed_by' => 'User']);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTravelConvertedData(string $type, ?array $data, bool $toTrip): array
    {
        $required = $toTrip
            ? ['event' => 'Event', 'trip' => 'Trip']
            : ['event' => 'Event'];

        return $this->normalizeSimpleRelations($type, $data, $required, ['converted_by' => 'User']);
    }

    /**
     * @param array<string, string> $required
     * @param array<string, string> $optional
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeSimpleRelations(string $type, ?array $data, array $required, array $optional = []): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException($type . ' data is required');
        }

        $allowed = $required + $optional;
        $normalized = [];

        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException($type . ' data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException($type . ' data entries require relation, object, and identifier');
            }

            if (!isset($allowed[$relation]) || $allowed[$relation] !== $object) {
                throw new \InvalidArgumentException($type . ' data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($required as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException($type . ' data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeForumReplyData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('forum_reply data is required');
        }

        $requiredRelations = [
            'reply_author' => 'User',
            'comment_author' => 'User',
            'post_author' => 'User',
            'parent_comment' => 'ForumPostComment',
            'parent_post' => 'ForumPost',
            'parent_forum' => 'Forum',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('forum_reply data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('forum_reply data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('forum_reply data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('forum_reply data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeForumCommentData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('forum_comment data is required');
        }

        $requiredRelations = [
            'comment_author' => 'User',
            'post_author' => 'User',
            'parent_post' => 'ForumPost',
            'parent_forum' => 'Forum',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('forum_comment data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('forum_comment data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('forum_comment data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('forum_comment data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeForumPostData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('forum_post data is required');
        }

        $requiredRelations = [
            'post_author' => 'User',
            'parent_post' => 'ForumPost',
            'parent_forum' => 'Forum',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('forum_post data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('forum_post data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('forum_post data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('forum_post data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeForumUpvoteData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('forum_upvote data is required');
        }

        $requiredRelations = [
            'voter' => 'User',
            'post_author' => 'User',
            'parent_post' => 'ForumPost',
            'parent_forum' => 'Forum',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('forum_upvote data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('forum_upvote data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('forum_upvote data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('forum_upvote data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeStoryPostData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('story_post data is required');
        }

        $requiredRelations = [
            'story_author' => 'User',
            'story' => 'Story',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('story_post data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('story_post data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('story_post data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('story_post data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripUserAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_user_added data is required');
        }

        $requiredRelations = [
            'added_user' => 'User',
            'trip' => 'Trip',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_user_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_user_added data entries require relation, object, and identifier');
            }

            if ($relation === 'added_by') {
                $normalized['added_by'] = [
                    'relation' => 'added_by',
                    'object' => 'User',
                    'identifier' => $identifier,
                ];
                continue;
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_user_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_user_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeStandaloneEventUserAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('standalone_event_user_added data is required');
        }

        $requiredRelations = [
            'added_user' => 'User',
            'event' => 'Event',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('standalone_event_user_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('standalone_event_user_added data entries require relation, object, and identifier');
            }

            if ($relation === 'added_by') {
                $normalized['added_by'] = [
                    'relation' => 'added_by',
                    'object' => 'User',
                    'identifier' => $identifier,
                ];
                continue;
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('standalone_event_user_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('standalone_event_user_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripEventUserAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_event_user_added data is required');
        }

        $requiredRelations = [
            'added_user' => 'User',
            'event' => 'Event',
            'trip' => 'Trip',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_event_user_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_event_user_added data entries require relation, object, and identifier');
            }

            if ($relation === 'added_by') {
                $normalized['added_by'] = [
                    'relation' => 'added_by',
                    'object' => 'User',
                    'identifier' => $identifier,
                ];
                continue;
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_event_user_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_event_user_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripEventAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_event_added data is required');
        }

        $requiredRelations = [
            'event' => 'Event',
            'trip' => 'Trip',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_event_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_event_added data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_event_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_event_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripTicketAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_ticket_added data is required');
        }

        $requiredRelations = [
            'ticket' => 'Ticket',
            'trip' => 'Trip',
            'uploaded_by' => 'User',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_ticket_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_ticket_added data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_ticket_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_ticket_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeStandaloneEventTicketAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('standalone_event_ticket_added data is required');
        }

        $requiredRelations = [
            'ticket' => 'Ticket',
            'event' => 'Event',
            'uploaded_by' => 'User',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('standalone_event_ticket_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('standalone_event_ticket_added data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('standalone_event_ticket_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('standalone_event_ticket_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripEventTicketAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_event_ticket_added data is required');
        }

        $requiredRelations = [
            'ticket' => 'Ticket',
            'event' => 'Event',
            'uploaded_by' => 'User',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_event_ticket_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_event_ticket_added data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_event_ticket_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_event_ticket_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripAccommodationAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_accommodation_added data is required');
        }

        $requiredRelations = [
            'accommodation' => 'Accommodation',
            'trip' => 'Trip',
            'user' => 'User',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_accommodation_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_accommodation_added data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_accommodation_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_accommodation_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripInfoChangedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_info_changed data is required');
        }

        $requiredRelations = [
            'trip' => 'Trip',
            'changed_by' => 'User',
            'changed_fields' => 'FieldList',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_info_changed data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_info_changed data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_info_changed data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_info_changed data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeStandaloneEventInfoChangedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('standalone_event_info_changed data is required');
        }

        $requiredRelations = [
            'event' => 'Event',
            'changed_by' => 'User',
            'changed_fields' => 'FieldList',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('standalone_event_info_changed data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('standalone_event_info_changed data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('standalone_event_info_changed data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('standalone_event_info_changed data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripEventInfoChangedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_event_info_changed data is required');
        }

        $requiredRelations = [
            'event' => 'Event',
            'trip' => 'Trip',
            'changed_by' => 'User',
            'changed_fields' => 'FieldList',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_event_info_changed data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_event_info_changed data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_event_info_changed data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_event_info_changed data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeTripSubscriptionAddedData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('trip_subscription_added data is required');
        }

        $requiredRelations = [
            'subscription' => 'Subscription',
            'trip' => 'Trip',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('trip_subscription_added data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('trip_subscription_added data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('trip_subscription_added data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('trip_subscription_added data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizeDirectMessageData(?array $data): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException('direct_message data is required');
        }

        $requiredRelations = [
            'sender' => 'User',
            'conversation' => 'ChatConversation',
            'message' => 'DirectMessage',
        ];

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('direct_message data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException('direct_message data entries require relation, object, and identifier');
            }

            if (!isset($requiredRelations[$relation]) || $requiredRelations[$relation] !== $object) {
                throw new \InvalidArgumentException('direct_message data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($requiredRelations as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException('direct_message data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizePollInviteData(?array $data): array
    {
        return $this->normalizePollRelations($data, 'poll_invite', [
            'poll' => 'Poll',
            'inviter' => 'User',
        ], []);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizePollCounterProposalData(?array $data): array
    {
        return $this->normalizePollRelations($data, 'poll_counter_proposal', [
            'poll' => 'Poll',
            'proposer' => 'User',
            'option' => 'PollOption',
        ], []);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizePollFinalizedData(?array $data): array
    {
        return $this->normalizePollRelations($data, 'poll_finalized', [
            'poll' => 'Poll',
        ], [
            'finalized_option' => 'PollOption',
        ]);
    }

    /**
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizePollDeadlineReminderData(?array $data): array
    {
        return $this->normalizePollRelations($data, 'poll_deadline_reminder', [
            'poll' => 'Poll',
        ], []);
    }

    /**
     * Gemeinsame Validierung der Poll-Relationen.
     *
     * @param array<string, string> $required relation => object
     * @param array<string, string> $optional relation => object
     * @return array<int, array{relation: string, object: string, identifier: string}>
     */
    private function normalizePollRelations(?array $data, string $typeName, array $required, array $optional): array
    {
        if ($data === null || $data === []) {
            throw new \InvalidArgumentException($typeName . ' data is required');
        }

        $normalized = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException($typeName . ' data entries must be objects');
            }

            $relation = trim((string) ($entry['relation'] ?? ''));
            $object = trim((string) ($entry['object'] ?? ''));
            $identifier = trim((string) ($entry['identifier'] ?? ''));

            if ($relation === '' || $object === '' || $identifier === '') {
                throw new \InvalidArgumentException($typeName . ' data entries require relation, object, and identifier');
            }

            $expected = $required[$relation] ?? $optional[$relation] ?? null;
            if ($expected === null || $expected !== $object) {
                throw new \InvalidArgumentException($typeName . ' data contains an unsupported relation/object pair');
            }

            $normalized[$relation] = [
                'relation' => $relation,
                'object' => $object,
                'identifier' => $identifier,
            ];
        }

        foreach ($required as $relation => $_object) {
            if (!isset($normalized[$relation])) {
                throw new \InvalidArgumentException($typeName . ' data is missing relation: ' . $relation);
            }
        }

        return array_values($normalized);
    }

    /**
     * @return array[]
     */
    public function getUnread(string $userId, ?string $since = null): array
    {
        return $this->notificationRepo->getUnread($userId, $since);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getById(string $userId, string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        return $this->notificationRepo->findByIdForUser($userId, $id);
    }

    public function markRead(string $userId, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $cleaned = array_values(array_filter(array_map('trim', $ids), fn(string $id): bool => $id !== ''));
        if ($cleaned === []) {
            return;
        }

        $this->notificationRepo->markRead($userId, $cleaned);
    }

    private function sendWebPush(string $userId, array $notification): void
    {
        if ($this->webPush === null) {
            return;
        }

        $subscriptions = $this->pushSubRepo->findByUserId($userId, 'webpush');
        if ($subscriptions === []) {
            return;
        }

        $payload = json_encode($notification, JSON_UNESCAPED_UNICODE);

        foreach ($subscriptions as $sub) {
            try {
                $webPushSubscription = Subscription::create([
                    'endpoint' => $sub['endpoint'],
                    'keys' => [
                        'p256dh' => $sub['p256dh'],
                        'auth' => $sub['auth'],
                    ],
                ]);

                $report = $this->webPush->sendOneNotification($webPushSubscription, $payload);

                if ($report->isSubscriptionExpired()) {
                    // 404/410: endpoint no longer exists (PWA removed, browser
                    // data cleared, permission revoked). Dead on arrival.
                    $this->pushSubRepo->deleteById($sub['id']);
                    continue;
                }

                if ($report->isSuccess()) {
                    $this->pushSubRepo->markSuccess($sub['id']);
                } else {
                    $this->pushSubRepo->markFailure($sub['id'], $report->getReason());
                    $this->logger?->warning('Web Push delivery failed', [
                        'userId' => $userId,
                        'endpoint' => $sub['endpoint'],
                        'error' => $report->getReason(),
                    ]);
                }
            } catch (\Throwable $e) {
                $this->pushSubRepo->markFailure($sub['id'], $e->getMessage());
                $this->logger?->warning('Web Push delivery failed', [
                    'userId' => $userId,
                    'endpoint' => $sub['endpoint'],
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function sendUnifiedPush(string $userId, array $notification): void
    {
        if ($this->httpClient === null) {
            return;
        }

        $subscriptions = $this->pushSubRepo->findByUserId($userId, 'unifiedpush');
        if ($subscriptions === []) {
            return;
        }

        $payload = json_encode($notification, JSON_UNESCAPED_UNICODE);

        foreach ($subscriptions as $sub) {
            try {
                $this->httpClient->post($sub['endpoint'], [
                    'body' => $payload,
                    'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
                    'timeout' => 10,
                ]);
                $this->pushSubRepo->markSuccess($sub['id']);
            } catch (ResponseException $e) {
                $statusCode = $e->getResponse()->getStatusCode();

                if ($statusCode === 410 || $statusCode === 404) {
                    // RFC 8030: subscription gone (app uninstalled, distributor
                    // dropped the topic). Dead on arrival.
                    $this->pushSubRepo->deleteById($sub['id']);
                    continue;
                }

                $this->pushSubRepo->markFailure(
                    $sub['id'],
                    'HTTP ' . $statusCode . ': ' . $e->getMessage()
                );
                $this->logger?->warning('UnifiedPush delivery failed', [
                    'userId' => $userId,
                    'endpoint' => $sub['endpoint'],
                    'status' => $statusCode,
                    'error' => $e->getMessage(),
                ]);
            } catch (\Throwable $e) {
                $this->pushSubRepo->markFailure($sub['id'], $e->getMessage());
                $this->logger?->warning('UnifiedPush delivery failed', [
                    'userId' => $userId,
                    'endpoint' => $sub['endpoint'],
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
