<?php

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class StoryRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.*, u.displayName AS userDisplayName, u.image AS userImage
             FROM Story s
             LEFT JOIN User u ON u.id = s.userId
             WHERE s.id = ?'
        );
        $stmt->execute([$id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    public function create(array $data): string
    {
        $id = Uuid::uuid7()->toString();
        $stmt = $this->pdo->prepare(
            'INSERT INTO Story (id, userId, image, caption, createdAt, expiresAt)
             VALUES (?, ?, ?, ?, NOW(3), DATE_ADD(NOW(3), INTERVAL 7 DAY))'
        );
        $stmt->execute([
            $id,
            $data['userId'],
            $data['image'],
            $data['caption'] ?? null,
        ]);
        return $id;
    }

    /**
     * Creates a story unless the user's latest story has the same image hash.
     *
     * The check and the insert run in one transaction; the user row is locked
     * with `FOR UPDATE` so parallel retries of the same upload cannot both
     * insert. A duplicate returns the existing story id with `created = false`
     * (retry after a timeout, where the first insert already succeeded).
     *
     * @return array{id: string, created: bool}
     */
    public function createUnlessDuplicate(string $userId, string $image, ?string $caption, string $imageHash): array
    {
        $this->pdo->beginTransaction();
        try {
            // Serializes story creation per user. The User row always exists,
            // so this cannot gap-lock (unlike a lock on an empty Story range).
            $this->pdo->prepare('SELECT id FROM User WHERE id = ? FOR UPDATE')
                ->execute([$userId]);

            $stmt = $this->pdo->prepare(
                'SELECT id, image FROM Story
                 WHERE userId = ?
                 ORDER BY createdAt DESC, id DESC
                 LIMIT 1'
            );
            $stmt->execute([$userId]);
            $latest = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($latest !== null) {
                $storedImage = base64_decode((string) $latest['image'], true);
                if (
                    $storedImage !== false
                    && hash_equals(hash('sha256', $storedImage), $imageHash)
                ) {
                    $this->pdo->commit();
                    return ['id' => $latest['id'], 'created' => false];
                }
            }

            $id = $this->create([
                'userId' => $userId,
                'image' => $image,
                'caption' => $caption,
            ]);

            $this->pdo->commit();
            return ['id' => $id, 'created' => true];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Load multiple stories by ID (with author details), keyed by story ID.
     *
     * Used to resolve embedded story reply quotes in one query (no N+1).
     *
     * @param array<int, string> $ids
     * @return array<string, array>
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($id) => $id !== '')));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT s.*, u.displayName AS userDisplayName, u.image AS userImage
             FROM Story s
             LEFT JOIN User u ON u.id = s.userId
             WHERE s.id IN ($placeholders)"
        );
        $stmt->execute($ids);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['id']] = $row;
        }
        return $result;
    }

    public function delete(string $id): void
    {
        $this->pdo->beginTransaction();
        try {
            // Explicit cleanup before delete; fk_dm_reply_to_story ON DELETE SET NULL is the safety net.
            $this->pdo->prepare('UPDATE DirectMessage SET replyToStoryId = NULL WHERE replyToStoryId = ?')
                ->execute([$id]);
            $this->pdo->prepare('DELETE FROM Story WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Returns all active stories (expiresAt in the future) enriched with the
     * author's display name and avatar.
     *
     * Groups are ordered by the author's most recent story (most recently
     * active author first); within a group the stories are newest first.
     */
    public function findActive(): array
    {
        $stmt = $this->pdo->query(
            'SELECT s.id, s.userId, s.image, s.caption, s.createdAt, s.expiresAt,
                    u.displayName, u.image AS userImage
             FROM Story s
             LEFT JOIN User u ON u.id = s.userId
             JOIN (
                 SELECT userId, MAX(createdAt) AS lastStoryAt
                 FROM Story
                 WHERE expiresAt > NOW(3)
                 GROUP BY userId
             ) newest ON newest.userId = s.userId
             WHERE s.expiresAt > NOW(3)
             ORDER BY newest.lastStoryAt DESC, s.createdAt DESC, s.userId'
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markViewed(string $storyId, string $userId): void
    {
        $id = Uuid::uuid7()->toString();
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO StoryView (id, storyId, userId, viewedAt)
             VALUES (?, ?, ?, NOW(3))'
        );
        $stmt->execute([$id, $storyId, $userId]);
    }

    /**
     * Returns the IDs of the given stories that the user has already viewed.
     *
     * @param string[] $storyIds
     * @return string[]
     */
    public function findViewedStoryIds(string $userId, array $storyIds): array
    {
        if ($storyIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($storyIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT storyId FROM StoryView WHERE userId = ? AND storyId IN ($placeholders)"
        );
        $stmt->execute([$userId, ...$storyIds]);
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'storyId');
    }

    public function countViews(string $storyId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM StoryView WHERE storyId = ?');
        $stmt->execute([$storyId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Returns all viewers of a story with user details and viewedAt timestamp,
     * excluding the story author. Sorted by newest viewers first.
     *
     * @return list<array{userId: string, viewedAt: string, displayName: string|null, image: string|null}>
     */
    public function findViewers(string $storyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT sv.userId, sv.viewedAt, u.displayName, u.image
             FROM StoryView sv
             JOIN User u ON u.id = sv.userId
             WHERE sv.storyId = ? AND sv.userId != (SELECT userId FROM Story WHERE id = ?)
             ORDER BY sv.viewedAt DESC'
        );
        $stmt->execute([$storyId, $storyId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
