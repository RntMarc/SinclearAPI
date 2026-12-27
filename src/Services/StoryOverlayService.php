<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use Sinclear\Api\Repository\DiscoverPlaceRepository;
use Sinclear\Api\Repository\FeedPostRepository;
use Sinclear\Api\Repository\ForumRepository;
use Sinclear\Api\Repository\RecipeRepository;
use Sinclear\Api\Repository\StoryOverlayRepository;
use Sinclear\Api\Repository\UserRepository;

/**
 * Validierung, Persistenz und Batch-Auflösung interaktiver Story-Overlays
 * (`@Mention` sowie App-interne Links auf öffentliche Foren-Beiträge,
 * Entdecken-Orte und veröffentlichte Rezepte).
 */
final readonly class StoryOverlayService
{
    public const int MAX_OVERLAYS = 10;

    /** @var list<string> */
    public const array ALLOWED_TYPES = [
        'mention',
        'forum_post',
        'explore_place',
        'recipe',
    ];

    private const float MIN_DIMENSION = 0.005;
    private const float MAX_ROTATION_ABS = 12.57; // ~2 * 2π Radiant Spielraum

    public function __construct(
        private StoryOverlayRepository $overlayRepo,
        private UserRepository $userRepo,
        private FeedPostRepository $postRepo,
        private ForumRepository $forumRepo,
        private DiscoverPlaceRepository $placeRepo,
        private RecipeRepository $recipeRepo,
    ) {}

    /**
     * Validiert die vom Client übergebenen Overlays und reichert sie
     * serverseitig mit `parentId` und einem sicheren Snapshot-`label` an.
     *
     * @return list<array{
     *     type: string,
     *     targetId: string,
     *     parentId: ?string,
     *     label: string,
     *     x: float,
     *     y: float,
     *     width: float,
     *     height: float,
     *     rotation: float
     * }>
     */
    public function validateAndPrepare(mixed $rawOverlays): array
    {
        if ($rawOverlays === null || $rawOverlays === []) {
            return [];
        }

        if (!is_array($rawOverlays) || !array_is_list($rawOverlays)) {
            throw new \RuntimeException('invalid_overlays');
        }

        if (count($rawOverlays) > self::MAX_OVERLAYS) {
            throw new \RuntimeException('invalid_overlays');
        }

        $prepared = [];
        foreach ($rawOverlays as $item) {
            if (!is_array($item)) {
                throw new \RuntimeException('invalid_overlays');
            }

            $type = isset($item['type']) && is_string($item['type'])
                ? trim($item['type'])
                : '';
            if (!in_array($type, self::ALLOWED_TYPES, true)) {
                throw new \RuntimeException('invalid_overlays');
            }

            $targetId = isset($item['targetId']) && is_string($item['targetId'])
                ? trim($item['targetId'])
                : '';
            if ($targetId === '' || strlen($targetId) > 191) {
                throw new \RuntimeException('invalid_overlays');
            }

            $x = self::parseFiniteFloat($item['x'] ?? null);
            $y = self::parseFiniteFloat($item['y'] ?? null);
            $width = self::parseFiniteFloat($item['width'] ?? null);
            $height = self::parseFiniteFloat($item['height'] ?? null);
            $rotation = array_key_exists('rotation', $item) && $item['rotation'] !== null
                ? self::parseFiniteFloat($item['rotation'])
                : 0.0;

            if (
                $x === null || $x < 0.0 || $x > 1.0
                || $y === null || $y < 0.0 || $y > 1.0
                || $width === null || $width < self::MIN_DIMENSION || $width > 1.0
                || $height === null || $height < self::MIN_DIMENSION || $height > 1.0
                || $rotation === null || abs($rotation) > self::MAX_ROTATION_ABS
            ) {
                throw new \RuntimeException('invalid_overlays');
            }

            $resolved = $this->resolveTarget($type, $targetId);

            $prepared[] = [
                'type' => $type,
                'targetId' => $targetId,
                'parentId' => $resolved['parentId'],
                'label' => $resolved['label'],
                'x' => round($x, 6),
                'y' => round($y, 6),
                'width' => round($width, 6),
                'height' => round($height, 6),
                'rotation' => round($rotation, 6),
            ];
        }

        return $prepared;
    }

    /**
     * Liefert die eindeutigen erwähnten Nutzer-IDs (ohne den Story-Autor).
     *
     * @param list<array{type: string, targetId: string}> $preparedOverlays
     * @return list<string>
     */
    public static function extractMentionedUserIds(array $preparedOverlays, string $excludeAuthorId): array
    {
        $ids = [];
        foreach ($preparedOverlays as $overlay) {
            if ($overlay['type'] !== 'mention') {
                continue;
            }
            $uid = $overlay['targetId'];
            if ($uid !== '' && $uid !== $excludeAuthorId) {
                $ids[$uid] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Lädt und formatiert alle Overlays zu den übergebenen Story-IDs inklusive
     * Batch-Verfügbarkeitsprüfung (`available`) ohne N+1-Queries.
     *
     * @param list<string> $storyIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function forStories(array $storyIds): array
    {
        $grouped = $this->overlayRepo->findByStoryIds($storyIds);
        if ($grouped === []) {
            return [];
        }

        $idsByType = [
            'mention' => [],
            'forum_post' => [],
            'explore_place' => [],
            'recipe' => [],
        ];

        foreach ($grouped as $rows) {
            foreach ($rows as $row) {
                $type = (string) ($row['type'] ?? '');
                $targetId = (string) ($row['targetId'] ?? '');
                if (isset($idsByType[$type]) && $targetId !== '') {
                    $idsByType[$type][] = $targetId;
                }
            }
        }

        $availableSets = [
            'mention' => array_fill_keys(
                $this->overlayRepo->findExistingUserIds($idsByType['mention']),
                true,
            ),
            'forum_post' => array_fill_keys(
                $this->overlayRepo->findPublicForumPostIds($idsByType['forum_post']),
                true,
            ),
            'explore_place' => array_fill_keys(
                $this->overlayRepo->findExistingPlaceIds($idsByType['explore_place']),
                true,
            ),
            'recipe' => array_fill_keys(
                $this->overlayRepo->findPublishedRecipeIds($idsByType['recipe']),
                true,
            ),
        ];

        $formatted = [];
        foreach ($grouped as $storyId => $rows) {
            $list = [];
            foreach ($rows as $row) {
                $type = (string) $row['type'];
                $targetId = (string) $row['targetId'];
                $parentId = isset($row['parentId']) && is_string($row['parentId']) && $row['parentId'] !== ''
                    ? $row['parentId']
                    : null;

                $list[] = [
                    'id' => (string) $row['id'],
                    'type' => $type,
                    'targetId' => $targetId,
                    'parentId' => $parentId,
                    'label' => (string) $row['label'],
                    'x' => (float) $row['x'],
                    'y' => (float) $row['y'],
                    'width' => (float) $row['width'],
                    'height' => (float) $row['height'],
                    'rotation' => (float) $row['rotation'],
                    'available' => isset($availableSets[$type][$targetId]),
                ];
            }
            $formatted[$storyId] = $list;
        }

        return $formatted;
    }

    /**
     * @param array<string, mixed> $post
     */
    public static function extractForumPostLabel(array $post): string
    {
        $rawContent = $post['content'] ?? null;
        $content = is_string($rawContent)
            ? json_decode($rawContent, true)
            : (is_array($rawContent) ? $rawContent : null);

        $type = (string) ($post['type'] ?? 'text');
        $candidate = '';
        if (is_array($content)) {
            if (isset($content['title']) && is_string($content['title']) && trim($content['title']) !== '') {
                $candidate = trim($content['title']);
            } elseif (isset($content['text']) && is_string($content['text']) && trim($content['text']) !== '') {
                $candidate = trim($content['text']);
            } elseif (
                isset($content['urls']) && is_array($content['urls'])
                && isset($content['urls'][0]) && is_string($content['urls'][0])
            ) {
                $candidate = trim($content['urls'][0]);
            }
        }

        if ($candidate === '') {
            $candidate = match ($type) {
                'music' => 'Musik-Beitrag',
                'video' => 'Video-Beitrag',
                'web' => 'Web-Beitrag',
                default => 'Foren-Beitrag',
            };
        }

        return self::normalizeLabel($candidate, 'Foren-Beitrag');
    }

    public static function normalizeLabel(string $raw, string $fallback): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($raw));
        $clean = is_string($collapsed) && $collapsed !== '' ? $collapsed : $fallback;
        return mb_strimwidth($clean, 0, 120, '…');
    }

    /**
     * @return array{parentId: ?string, label: string}
     */
    private function resolveTarget(string $type, string $targetId): array
    {
        return match ($type) {
            'mention' => $this->resolveMention($targetId),
            'forum_post' => $this->resolveForumPost($targetId),
            'explore_place' => $this->resolveExplorePlace($targetId),
            'recipe' => $this->resolveRecipe($targetId),
            default => throw new \RuntimeException('invalid_overlays'),
        };
    }

    /**
     * @return array{parentId: ?string, label: string}
     */
    private function resolveMention(string $userId): array
    {
        $user = $this->userRepo->findById($userId);
        if ($user === null) {
            throw new \RuntimeException('overlay_target_not_found');
        }

        $name = isset($user['displayName']) ? (string) $user['displayName'] : '';
        return [
            'parentId' => null,
            'label' => self::normalizeLabel($name, 'Nutzer'),
        ];
    }

    /**
     * @return array{parentId: ?string, label: string}
     */
    private function resolveForumPost(string $postId): array
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null) {
            throw new \RuntimeException('overlay_target_not_found');
        }

        $forumId = isset($post['forumId']) ? trim((string) $post['forumId']) : '';
        $isDraft = (int) ($post['isDraft'] ?? 1) !== 0;
        if ($forumId === '' || $isDraft || $this->forumRepo->isTripLinked($forumId)) {
            throw new \RuntimeException('overlay_target_not_public');
        }

        return [
            'parentId' => $forumId,
            'label' => self::extractForumPostLabel($post),
        ];
    }

    /**
     * @return array{parentId: ?string, label: string}
     */
    private function resolveExplorePlace(string $placeId): array
    {
        $place = $this->placeRepo->findById($placeId);
        if ($place === null) {
            throw new \RuntimeException('overlay_target_not_found');
        }

        $name = isset($place['name']) ? (string) $place['name'] : '';
        return [
            'parentId' => null,
            'label' => self::normalizeLabel($name, 'Ort'),
        ];
    }

    /**
     * @return array{parentId: ?string, label: string}
     */
    private function resolveRecipe(string $recipeId): array
    {
        $recipe = $this->recipeRepo->findById($recipeId);
        if ($recipe === null) {
            throw new \RuntimeException('overlay_target_not_found');
        }

        if ((int) ($recipe['isDraft'] ?? 1) !== 0) {
            throw new \RuntimeException('overlay_target_not_public');
        }

        $title = isset($recipe['title']) ? (string) $recipe['title'] : '';
        return [
            'parentId' => null,
            'label' => self::normalizeLabel($title, 'Rezept'),
        ];
    }

    private static function parseFiniteFloat(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $float = (float) $value;
        return is_finite($float) ? $float : null;
    }
}
