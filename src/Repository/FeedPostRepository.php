<?php

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class FeedPostRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.*, f.name AS forumName, u.displayName AS userDisplayName, u.image AS userImage'
            . ' FROM FeedPosts p'
            . ' LEFT JOIN Forum f ON f.id = p.forumId'
            . ' LEFT JOIN User u ON u.id = p.userId'
            . ' WHERE p.id = ?'
        );
        $stmt->execute([$id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    public function listByForum(string $forumId, int $page, int $limit, ?string $userId): array
    {
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM FeedPosts WHERE forumId = ? AND isDraft = 0');
        $countStmt->execute([$forumId]);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;

        $sql = 'SELECT p.*, u.displayName AS userDisplayName, u.image AS userImage, COUNT(DISTINCT v.id) AS upvoteCount, COUNT(DISTINCT fc.id) AS commentCount';
        if ($userId !== null) {
            $sql .= ', COALESCE(MAX(CASE WHEN v.userId = ? THEN 1 END), 0) AS hasVoted';
        }
        $sql .= ' FROM FeedPosts p'
            . ' LEFT JOIN FeedPostVote v ON v.postId = p.id'
            . ' LEFT JOIN FeedPostComment fc ON fc.postId = p.id AND fc.text IS NOT NULL'
            . ' LEFT JOIN User u ON u.id = p.userId'
            . ' WHERE p.forumId = ? AND p.isDraft = 0';
        if ($userId !== null) {
            $sql .= ' GROUP BY p.id ORDER BY p.createdAt DESC LIMIT ? OFFSET ?';
            $dataStmt = $this->pdo->prepare($sql);
            $dataStmt->execute([$userId, $forumId, $limit, $offset]);
        } else {
            $sql .= ' GROUP BY p.id ORDER BY p.createdAt DESC LIMIT ? OFFSET ?';
            $dataStmt = $this->pdo->prepare($sql);
            $dataStmt->execute([$forumId, $limit, $offset]);
        }

        $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'data' => $rows,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => (int) ceil($total / $limit),
            ],
        ];
    }

    public function listDraftsByForum(string $forumId, int $page, int $limit, string $userId): array
    {
        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM FeedPosts WHERE forumId = ? AND userId = ? AND isDraft = 1'
        );
        $countStmt->execute([$forumId, $userId]);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;

        $dataStmt = $this->pdo->prepare(
            'SELECT p.*, u.displayName AS userDisplayName, u.image AS userImage'
            . ' FROM FeedPosts p'
            . ' LEFT JOIN User u ON u.id = p.userId'
            . ' WHERE p.forumId = ? AND p.userId = ? AND p.isDraft = 1'
            . ' GROUP BY p.id ORDER BY p.createdAt DESC LIMIT ? OFFSET ?'
        );
        $dataStmt->execute([$forumId, $userId, $limit, $offset]);
        $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'data' => $rows,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => (int) ceil($total / $limit),
            ],
        ];
    }

    public function listFeedPosts(
        int $page,
        int $limit,
        string $userId,
        bool $membersOnly = false,
        string $sort = 'newest',
        ?int $interactionDays = null,
        bool $onlyWithInteractions = false,
    ): array {
        $offset = ($page - 1) * $limit;

        $cutoff = $interactionDays !== null
            ? (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify(sprintf('-%d days', $interactionDays))
                ->format('Y-m-d H:i:s.v')
            : null;

        $where = ['p.isDraft = 0'];
        $filterParams = [];

        if ($membersOnly) {
            $where[] = 'EXISTS (
                SELECT 1 FROM ForumMember fm
                WHERE fm.forumId = p.forumId AND fm.userId = ?
            )';
            $filterParams[] = $userId;
        } else {
            $where[] = 'p.forumId NOT IN (
                SELECT tt.forumId FROM TravelTrip tt
                WHERE tt.forumId IS NOT NULL
                AND tt.forumId NOT IN (SELECT fm.forumId FROM ForumMember fm WHERE fm.userId = ?)
            )';
            $filterParams[] = $userId;
        }

        if ($onlyWithInteractions) {
            if ($cutoff !== null) {
                $where[] = '(EXISTS (
                    SELECT 1 FROM FeedPostVote ov
                    WHERE ov.postId = p.id AND ov.createdAt >= ?
                ) OR EXISTS (
                    SELECT 1 FROM FeedPostComment oc
                    WHERE oc.postId = p.id AND oc.text IS NOT NULL AND oc.createdAt >= ?
                ))';
                $filterParams[] = $cutoff;
                $filterParams[] = $cutoff;
            } else {
                $where[] = '(EXISTS (
                    SELECT 1 FROM FeedPostVote ov WHERE ov.postId = p.id
                ) OR EXISTS (
                    SELECT 1 FROM FeedPostComment oc
                    WHERE oc.postId = p.id AND oc.text IS NOT NULL
                ))';
            }
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM FeedPosts p'
            . ' JOIN Forum f ON f.id = p.forumId'
            . " WHERE $whereSql"
        );
        $countStmt->execute($filterParams);
        $total = (int) $countStmt->fetchColumn();

        if ($cutoff !== null) {
            $scoreExpr = '(COUNT(DISTINCT CASE WHEN v.createdAt >= ? THEN v.id END)'
                . ' + 2 * COUNT(DISTINCT CASE WHEN fc.createdAt >= ? THEN fc.id END))';
            $scoreParams = [$cutoff, $cutoff];
        } else {
            $scoreExpr = '(COUNT(DISTINCT v.id) + 2 * COUNT(DISTINCT fc.id))';
            $scoreParams = [];
        }

        $orderBy = $sort === 'interactions'
            ? 'interactionScore DESC, p.createdAt DESC'
            : 'p.createdAt DESC';

        $sql = 'SELECT p.*, f.name AS forumName, u.displayName AS userDisplayName, u.image AS userImage,'
            . ' COUNT(DISTINCT v.id) AS upvoteCount,'
            . ' COUNT(DISTINCT fc.id) AS commentCount,'
            . ' COALESCE(MAX(CASE WHEN v.userId = ? THEN 1 END), 0) AS hasVoted,'
            . " $scoreExpr AS interactionScore"
            . ' FROM FeedPosts p'
            . ' JOIN Forum f ON f.id = p.forumId'
            . ' LEFT JOIN FeedPostVote v ON v.postId = p.id'
            . ' LEFT JOIN FeedPostComment fc ON fc.postId = p.id AND fc.text IS NOT NULL'
            . ' LEFT JOIN User u ON u.id = p.userId'
            . " WHERE $whereSql"
            . ' GROUP BY p.id'
            . " ORDER BY $orderBy"
            . ' LIMIT ? OFFSET ?';

        $dataStmt = $this->pdo->prepare($sql);
        $dataStmt->execute(array_merge([$userId], $scoreParams, $filterParams, [$limit, $offset]));
        $rows = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'data' => $rows,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => (int) ceil($total / $limit),
            ],
        ];
    }

    public function create(array $data): string
    {
        $id = Uuid::uuid7()->toString();
        $stmt = $this->pdo->prepare(
            'INSERT INTO FeedPosts (id, userId, type, content, createdAt, updatedAt, forumId, isDraft)
             VALUES (?, ?, ?, ?, NOW(3), NOW(3), ?, ?)'
        );
        $stmt->execute([
            $id,
            $data['userId'],
            $data['type'],
            json_encode($data['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $data['forumId'],
            $data['isDraft'] ?? 1,
        ]);
        return $id;
    }

    public function update(string $id, array $data): void
    {
        $sets = [];
        $values = [];

        if (array_key_exists('content', $data)) {
            $sets[] = 'content = ?';
            $values[] = json_encode($data['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if (array_key_exists('type', $data)) {
            $sets[] = 'type = ?';
            $values[] = $data['type'];
        }

        if (array_key_exists('isDraft', $data)) {
            $sets[] = 'isDraft = ?';
            $values[] = $data['isDraft'] ? 1 : 0;
        }

        if (array_key_exists('keepForever', $data)) {
            $sets[] = 'keepForever = ?';
            $values[] = $data['keepForever'] ? 1 : 0;
        }

        if ($sets === []) {
            return;
        }

        $sets[] = 'updatedAt = NOW(3)';
        $values[] = $id;

        $sql = 'UPDATE FeedPosts SET ' . implode(', ', $sets) . ' WHERE id = ?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
    }

    public function publish(string $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE FeedPosts SET isDraft = 0, createdAt = NOW(3), updatedAt = NOW(3) WHERE id = ?'
        );
        $stmt->execute([$id]);
    }

    public function delete(string $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM FeedPosts WHERE id = ?');
        $stmt->execute([$id]);
    }

    public function deleteByForum(string $forumId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM FeedPosts WHERE forumId = ?');
        $stmt->execute([$forumId]);
    }

    public function getUpvoteCount(string $postId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM FeedPostVote WHERE postId = ?');
        $stmt->execute([$postId]);
        return (int) $stmt->fetchColumn();
    }
}
