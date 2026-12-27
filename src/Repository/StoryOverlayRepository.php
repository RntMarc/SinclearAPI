<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class StoryOverlayRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * Inserts validated overlays for a newly created story in display order.
     *
     * @param list<array{
     *     type: string,
     *     targetId: string,
     *     parentId: ?string,
     *     label: string,
     *     x: float,
     *     y: float,
     *     width: float,
     *     height: float,
     *     rotation: float
     * }> $overlays
     */
    public function insertMany(string $storyId, array $overlays): void
    {
        if ($overlays === []) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO StoryOverlay
                (id, storyId, type, targetId, parentId, label, x, y, width, height, rotation, position, createdAt)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3))'
        );

        foreach (array_values($overlays) as $position => $overlay) {
            $stmt->execute([
                Uuid::uuid7()->toString(),
                $storyId,
                $overlay['type'],
                $overlay['targetId'],
                $overlay['parentId'],
                $overlay['label'],
                $overlay['x'],
                $overlay['y'],
                $overlay['width'],
                $overlay['height'],
                $overlay['rotation'],
                $position,
            ]);
        }
    }

    /**
     * Loads all overlays for the given story IDs, grouped by `storyId` and
     * ordered by `position ASC, id ASC`.
     *
     * @param list<string> $storyIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function findByStoryIds(array $storyIds): array
    {
        $ids = self::uniqueNonEmpty($storyIds);
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id, storyId, type, targetId, parentId, label, x, y, width, height, rotation, position
             FROM StoryOverlay
             WHERE storyId IN ($placeholders)
             ORDER BY position ASC, id ASC"
        );
        $stmt->execute($ids);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(string) $row['storyId']][] = $row;
        }

        return $grouped;
    }

    public function deleteByStoryId(string $storyId): void
    {
        $this->pdo->prepare('DELETE FROM StoryOverlay WHERE storyId = ?')
            ->execute([$storyId]);
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function findExistingUserIds(array $ids): array
    {
        $ids = self::uniqueNonEmpty($ids);
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id FROM User WHERE id IN ($placeholders)"
        );
        $stmt->execute($ids);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Returns IDs of forum posts that exist, are published (`isDraft = 0`),
     * and belong to a public (non-trip-linked) forum.
     *
     * @param list<string> $ids
     * @return list<string>
     */
    public function findPublicForumPostIds(array $ids): array
    {
        $ids = self::uniqueNonEmpty($ids);
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT p.id
             FROM FeedPosts p
             WHERE p.id IN ($placeholders)
               AND p.isDraft = 0
               AND NOT EXISTS (
                   SELECT 1 FROM TravelTrip tt WHERE tt.forumId = p.forumId
               )"
        );
        $stmt->execute($ids);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function findExistingPlaceIds(array $ids): array
    {
        $ids = self::uniqueNonEmpty($ids);
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id FROM DiscoverPlace WHERE id IN ($placeholders)"
        );
        $stmt->execute($ids);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function findPublishedRecipeIds(array $ids): array
    {
        $ids = self::uniqueNonEmpty($ids);
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id FROM Recipe WHERE id IN ($placeholders) AND isDraft = 0"
        );
        $stmt->execute($ids);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private static function uniqueNonEmpty(array $ids): array
    {
        return array_values(array_unique(array_filter(
            $ids,
            static fn ($id): bool => is_string($id) && trim($id) !== '',
        )));
    }
}
