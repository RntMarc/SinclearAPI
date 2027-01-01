<?php

namespace Sinclear\Api\Services;

use Sinclear\Api\Repository\FeedPostCommentRepository;
use Sinclear\Api\Repository\FeedPostRepository;
use Sinclear\Api\Repository\FeedPostVoteRepository;
use Sinclear\Api\Repository\ForumMemberRepository;
use Sinclear\Api\Repository\ForumRepository;
use Sinclear\Api\Repository\TravelRelationRepository;
use Sinclear\Api\Repository\UserRepository;

final readonly class ForumService
{
    private const VALID_TYPES = ['text', 'music', 'video', 'web'];

    private const VALID_MUSIC_PLATFORMS = ['spotify', 'apple_music', 'youtube_music', 'youtube', 'other'];
    private const VALID_VIDEO_PLATFORMS = ['youtube', 'peertube', 'odysee', 'tv_mediathek', 'other'];

    public function __construct(
        private ForumRepository $forumRepo,
        private ForumMemberRepository $memberRepo,
        private FeedPostRepository $postRepo,
        private FeedPostVoteRepository $voteRepo,
        private FeedPostCommentRepository $commentRepo,
        private ImageService $imageService,
        private TravelRelationRepository $travelRelationRepo,
        private NotificationService $notificationService,
        private UserRepository $userRepo,
        private ?OnFireService $onFireService = null,
    ) {}

    // ── Forum ──────────────────────────────────────────────

    public function createForum(string $name, ?string $description, ?string $image): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new \RuntimeException('name_required');
        }

        $validatedImage = null;
        if ($image !== null && $image !== '') {
            $validatedImage = $this->imageService->validate($image);
        }

        $normalizedDescription = $description !== null ? trim($description) : null;
        if ($normalizedDescription === '') {
            $normalizedDescription = null;
        }

        $id = $this->forumRepo->create([
            'name' => $name,
            'description' => $normalizedDescription,
            'image' => $validatedImage,
        ]);

        return $this->forumRepo->findById($id);
    }

    public function updateForum(string $id, array $data): array
    {
        $forum = $this->forumRepo->findById($id);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        if (array_key_exists('name', $data)) {
            $name = trim((string) ($data['name'] ?? ''));
            if ($name === '') {
                throw new \RuntimeException('name_required');
            }
            $data['name'] = $name;
        }

        if (array_key_exists('description', $data)) {
            $trimmed = is_string($data['description']) ? trim($data['description']) : null;
            $data['description'] = ($trimmed !== null && $trimmed !== '') ? $trimmed : null;
        }

        if (array_key_exists('image', $data)) {
            $image = $data['image'];
            $data['image'] = (is_string($image) && $image !== '')
                ? $this->imageService->validate($image)
                : null;
        }

        $this->forumRepo->update($id, $data);
        return $this->forumRepo->findById($id);
    }

    public function deleteForum(string $id): void
    {
        $forum = $this->forumRepo->findById($id);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        $this->voteRepo->deleteByForum($id);
        $this->commentRepo->deleteByForum($id);
        $this->postRepo->deleteByForum($id);
        $this->memberRepo->deleteByForum($id);
        $this->forumRepo->delete($id);
    }

    public function listForums(int $page, int $limit, ?string $userId = null): array
    {
        $result = $this->forumRepo->list($page, $limit, $userId);
        $forumIds = array_column($result['data'], 'id');
        $memberCounts = $this->memberRepo->countByForums($forumIds);
        $tripLinked = $this->forumRepo->findTripLinkedForumIds($forumIds);

        $memberships = $userId !== null
            ? $this->memberRepo->findMembershipsByUserAndForumIds($userId, $forumIds)
            : [];

        $result['data'] = array_map(
            fn(array $f) => [
                'id' => $f['id'],
                'name' => $f['name'],
                'description' => $f['description'],
                'image' => $f['image'],
                'memberCount' => $memberCounts[$f['id']] ?? 0,
                'isMember' => $userId !== null ? ($memberships[$f['id']] ?? false) : false,
                'isTripLinked' => $tripLinked[$f['id']] ?? false,
                'createdAt' => $f['createdAt'],
                'updatedAt' => $f['updatedAt'],
            ],
            $result['data']
        );

        return $result;
    }

    public function getForum(string $id, ?string $userId): array
    {
        $forum = $this->forumRepo->findById($id);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        $result = [
            'id' => $forum['id'],
            'name' => $forum['name'],
            'description' => $forum['description'],
            'image' => $forum['image'],
            'memberCount' => $this->memberRepo->countByForum($id),
            'isTripLinked' => $this->forumRepo->isTripLinked($id),
            'createdAt' => $forum['createdAt'],
            'updatedAt' => $forum['updatedAt'],
        ];

        if ($userId !== null) {
            $membership = $this->memberRepo->findByForumAndUser($id, $userId);
            $result['isMember'] = $membership !== null;
            if ($membership !== null) {
                $result['notificationsEnabled'] = (bool) $membership['notificationsEnabled'];
            }
        }

        return $result;
    }

    /**
     * Liefert die vollständige Admin-Detailansicht eines Forums inklusive
     * verknüpfter Reise (falls vorhanden) und aller Mitglieder (inkl. E-Mail).
     *
     * @return array<string, mixed>
     */
    public function getForumAdminDetail(string $id): array
    {
        $forum = $this->forumRepo->findById($id);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        $rawMembers = $this->memberRepo->listByForumForAdmin($id);
        $members = array_map(
            static fn(array $m): array => [
                'id' => $m['id'],
                'userId' => $m['userId'],
                'displayName' => $m['displayName'] ?? null,
                'email' => $m['email'] ?? null,
                'image' => $m['image'] ?? null,
                'createdAt' => $m['createdAt'],
            ],
            $rawMembers,
        );

        $trip = $this->forumRepo->findTripByForumId($id);

        return [
            'id' => $forum['id'],
            'name' => $forum['name'],
            'description' => $forum['description'] ?? null,
            'image' => $forum['image'] ?? null,
            'memberCount' => count($members),
            'isTripLinked' => $trip !== null,
            'linkedTrip' => $trip !== null ? [
                'id' => $trip['id'],
                'name' => $trip['name'],
            ] : null,
            'createdAt' => $forum['createdAt'],
            'updatedAt' => $forum['updatedAt'] ?? null,
            'members' => $members,
        ];
    }

    // ── Members ────────────────────────────────────────────

    public function joinForum(string $forumId, string $userId): void
    {
        $forum = $this->forumRepo->findById($forumId);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        $existing = $this->memberRepo->findByForumAndUser($forumId, $userId);
        if ($existing !== null) {
            throw new \RuntimeException('already_member');
        }

        $this->memberRepo->join($forumId, $userId);
    }

    public function leaveForum(string $forumId, string $userId): void
    {
        $forum = $this->forumRepo->findById($forumId);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        if ($this->forumRepo->isTripLinked($forumId)) {
            throw new \RuntimeException('cannot_leave_trip_forum');
        }

        $existing = $this->memberRepo->findByForumAndUser($forumId, $userId);
        if ($existing === null) {
            throw new \RuntimeException('not_member');
        }

        $this->memberRepo->leave($forumId, $userId);
    }

    /**
     * Fügt einen beliebigen registrierten Nutzer als Admin zu einem Forum hinzu.
     *
     * @return array<string, mixed>
     */
    public function addMemberByAdmin(string $forumId, string $userId): array
    {
        $forum = $this->forumRepo->findById($forumId);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        $user = $this->userRepo->findById($userId);
        if ($user === null) {
            throw new \RuntimeException('user_not_found');
        }

        $existing = $this->memberRepo->findByForumAndUser($forumId, $userId);
        if ($existing !== null) {
            throw new \RuntimeException('already_member');
        }

        $memberId = $this->memberRepo->join($forumId, $userId);
        $membership = $this->memberRepo->findByForumAndUser($forumId, $userId);

        return [
            'id' => $membership['id'] ?? $memberId,
            'userId' => $user['id'],
            'displayName' => $user['displayName'] ?? null,
            'email' => $user['email'] ?? null,
            'image' => $user['image'] ?? null,
            'createdAt' => $membership['createdAt'] ?? gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * Entfernt einen Nutzer als Admin aus einem Forum (auch bei Reise-Foren erlaubt).
     */
    public function removeMemberByAdmin(string $forumId, string $userId): void
    {
        $forum = $this->forumRepo->findById($forumId);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        $existing = $this->memberRepo->findByForumAndUser($forumId, $userId);
        if ($existing === null) {
            throw new \RuntimeException('not_member');
        }

        $this->memberRepo->leave($forumId, $userId);
    }

    public function listMembers(string $forumId): array
    {
        $forum = $this->forumRepo->findById($forumId);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        return $this->memberRepo->listByForum($forumId);
    }

    /**
     * @deprecated Seit Einführung der Notification-Präferenzen (State `custom`
     *             mit `forumIds`). Der per-Forum-Toggle in `ForumMember` wird
     *             durch die zentrale Präferenz-Verwaltung ersetzt.
     */
    public function updateNotifications(string $forumId, string $userId, bool $enabled): void
    {
        $existing = $this->memberRepo->findByForumAndUser($forumId, $userId);
        if ($existing === null) {
            throw new \RuntimeException('not_member');
        }

        $this->memberRepo->updateNotifications($forumId, $userId, $enabled);
    }

    // ── Posts ──────────────────────────────────────────────

    public function createPost(string $forumId, string $userId, string $type, mixed $content, bool $isDraft = true): array
    {
        $type = strtolower(trim($type));
        if (!in_array($type, self::VALID_TYPES, true)) {
            throw new \RuntimeException('invalid_type');
        }

        $member = $this->memberRepo->findByForumAndUser($forumId, $userId);
        if ($member === null) {
            throw new \RuntimeException('not_member');
        }

        $content = $this->validateContent($type, $content);

        $id = $this->postRepo->create([
            'forumId' => $forumId,
            'userId' => $userId,
            'type' => $type,
            'content' => $content,
            'isDraft' => $isDraft ? 1 : 0,
        ]);

        $post = $this->postRepo->findById($id);

        if (!$isDraft) {
            $this->notifyOnPostCreated($post, $forumId, $userId);
            $this->onFireService?->record($userId, 'forum_post');
        }

        return $this->formatPost($post, $userId);
    }

    public function updatePost(string $forumId, string $postId, string $userId, mixed $content): array
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null || $post['forumId'] !== $forumId) {
            throw new \RuntimeException('post_not_found');
        }

        if ($post['userId'] !== $userId) {
            throw new \RuntimeException('forbidden');
        }

        $content = $this->validateContent($post['type'], $content);

        $this->postRepo->update($postId, ['content' => $content]);
        return $this->formatPost($this->postRepo->findById($postId), $userId);
    }

    public function deletePost(string $forumId, string $postId): void
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null || $post['forumId'] !== $forumId) {
            throw new \RuntimeException('post_not_found');
        }

        $this->voteRepo->deleteByPost($postId);
        $this->commentRepo->deleteByPost($postId);
        $this->postRepo->delete($postId);
    }

    public function setPostKeepForever(
        string $forumId,
        string $postId,
        bool $keepForever,
        ?string $userId,
    ): array {
        $post = $this->postRepo->findById($postId);
        if ($post === null || $post['forumId'] !== $forumId) {
            throw new \RuntimeException('post_not_found');
        }

        $this->postRepo->update($postId, ['keepForever' => $keepForever]);
        return $this->formatPost($this->postRepo->findById($postId), $userId);
    }

    public function listFeed(
        string $userId,
        int $page,
        int $limit,
        bool $membersOnly = false,
        string $sort = 'newest',
        ?int $interactionDays = null,
        bool $onlyWithInteractions = false,
    ): array {
        $result = $this->postRepo->listFeedPosts(
            $page,
            $limit,
            $userId,
            $membersOnly,
            $sort,
            $interactionDays,
            $onlyWithInteractions,
        );
        $result['data'] = array_map(
            fn(array $p) => $this->formatPost($p, $userId),
            $result['data']
        );

        return $result;
    }

    public function listPosts(string $forumId, int $page, int $limit, ?string $userId): array
    {
        $forum = $this->forumRepo->findById($forumId);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        $result = $this->postRepo->listByForum($forumId, $page, $limit, $userId);
        $result['data'] = array_map(
            fn(array $p) => $this->formatPost($p, $userId),
            $result['data']
        );

        return $result;
    }

    public function listDrafts(string $forumId, string $userId, int $page, int $limit): array
    {
        $forum = $this->forumRepo->findById($forumId);
        if ($forum === null) {
            throw new \RuntimeException('forum_not_found');
        }

        $result = $this->postRepo->listDraftsByForum($forumId, $page, $limit, $userId);
        $result['data'] = array_map(
            fn(array $p) => $this->formatPost($p, $userId),
            $result['data']
        );

        return $result;
    }

    public function getPost(string $forumId, string $postId, ?string $userId): array
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null || $post['forumId'] !== $forumId) {
            throw new \RuntimeException('post_not_found');
        }

        if ((int) $post['isDraft'] === 1 && $post['userId'] !== $userId) {
            throw new \RuntimeException('post_not_found');
        }

        $formatted = $this->formatPost($post, $userId);
        $formatted['upvoteCount'] = $this->postRepo->getUpvoteCount($postId);
        $formatted['commentCount'] = $this->commentRepo->countByPost($postId);

        return $formatted;
    }

    public function publishPost(string $postId, string $userId): array
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null) {
            throw new \RuntimeException('post_not_found');
        }

        if ((int) $post['isDraft'] !== 1) {
            throw new \RuntimeException('already_published');
        }

        $this->postRepo->publish($postId);

        $post = $this->postRepo->findById($postId);

        $this->notifyOnPostCreated($post, $post['forumId'], $post['userId']);
        $this->onFireService?->record((string) $post['userId'], 'forum_post');

        return $this->formatPost($post, $userId);
    }

    // ── Votes ──────────────────────────────────────────────

    public function vote(string $postId, string $userId): void
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null) {
            throw new \RuntimeException('post_not_found');
        }

        $existing = $this->voteRepo->findByPostAndUser($postId, $userId);
        if ($existing !== null) {
            throw new \RuntimeException('already_voted');
        }

        $this->voteRepo->create($postId, $userId);

        $this->notifyOnVoteCreated($post, $userId);
        $this->onFireService?->record($userId, 'forum_vote', $postId);
    }

    public function removeVote(string $postId, string $userId): void
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null) {
            throw new \RuntimeException('post_not_found');
        }

        $this->voteRepo->delete($postId, $userId);
    }

    // ── Comments ───────────────────────────────────────────

    public function listComments(string $forumId, string $postId): array
    {
        $post = $this->postRepo->findById($postId);
        if ($post === null || $post['forumId'] !== $forumId) {
            throw new \RuntimeException('post_not_found');
        }

        $comments = $this->commentRepo->listByPost($postId);
        $total = count(array_filter($comments, fn(array $c) => $c['text'] !== null));
        $tree = $this->buildCommentTree($comments);

        return [
            'data' => $tree,
            'meta' => ['total' => $total],
        ];
    }

    public function getComment(string $postId, string $commentId): ?array
    {
        $comment = $this->commentRepo->findById($commentId);
        if ($comment === null || $comment['postId'] !== $postId) {
            return null;
        }
        return $comment;
    }

    public function createComment(string $postId, string $userId, string $text, ?string $parentId): array
    {
        $text = trim($text);
        if ($text === '') {
            throw new \RuntimeException('text_required');
        }

        $post = $this->postRepo->findById($postId);
        if ($post === null) {
            throw new \RuntimeException('post_not_found');
        }

        $parent = null;
        if ($parentId !== null) {
            $parent = $this->commentRepo->findById($parentId);
            if ($parent === null || $parent['postId'] !== $postId) {
                throw new \RuntimeException('comment_not_found');
            }
        }

        $id = $this->commentRepo->create([
            'postId' => $postId,
            'userId' => $userId,
            'parentId' => $parentId,
            'text' => $text,
        ]);

        $comment = $this->commentRepo->findById($id);

        $this->notifyOnCommentCreated($post, $userId, $parent);
        $this->onFireService?->record($userId, 'forum_comment', $postId);

        return $this->formatComment($comment);
    }

    private function notifyOnCommentCreated(array $post, string $commentAuthorId, ?array $parent): void
    {
        $baseRelations = [
            ['relation' => 'comment_author', 'object' => 'User', 'identifier' => $commentAuthorId],
            ['relation' => 'post_author', 'object' => 'User', 'identifier' => $post['userId']],
            ['relation' => 'parent_post', 'object' => 'ForumPost', 'identifier' => $post['id']],
            ['relation' => 'parent_forum', 'object' => 'Forum', 'identifier' => $post['forumId']],
        ];

        $author = $this->userRepo->findById($commentAuthorId);
        $authorName = isset($author['displayName']) ? trim((string) $author['displayName']) : '';
        $postContent = isset($post['content']) && is_string($post['content'])
            ? json_decode($post['content'], true)
            : null;
        $postPreview = $this->extractPostPreview(is_array($postContent) ? $postContent : null);

        if ($parent === null) {
            if ($post['userId'] !== $commentAuthorId) {
                $body = $authorName !== ''
                    ? $authorName . ' hat deinen Beitrag kommentiert.'
                    : '';
                $this->notificationService->create(
                    userId: $post['userId'],
                    type: 'forum_comment',
                    title: '',
                    body: $body,
                    data: $baseRelations,
                );
            }
            return;
        }

        if ($parent['userId'] === $commentAuthorId) {
            return;
        }

        $replyBody = '';
        if ($authorName !== '' || $postPreview !== '') {
            $who = $authorName !== '' ? $authorName : 'Jemand';
            $postPart = $postPreview !== '' ? ' unter dem Post „' . $postPreview . '“' : '';
            $replyBody = $who . ' hat auf deinen Kommentar' . $postPart . ' geantwortet.';
        }

        $this->notificationService->create(
            userId: $parent['userId'],
            type: 'forum_reply',
            title: '',
            body: $replyBody,
            data: [
                ['relation' => 'reply_author', 'object' => 'User', 'identifier' => $commentAuthorId],
                ['relation' => 'comment_author', 'object' => 'User', 'identifier' => $parent['userId']],
                ['relation' => 'post_author', 'object' => 'User', 'identifier' => $post['userId']],
                ['relation' => 'parent_comment', 'object' => 'ForumPostComment', 'identifier' => $parent['id']],
                ['relation' => 'parent_post', 'object' => 'ForumPost', 'identifier' => $post['id']],
                ['relation' => 'parent_forum', 'object' => 'Forum', 'identifier' => $post['forumId']],
            ],
        );
    }

    private function notifyOnPostCreated(array $post, string $forumId, string $authorId): void
    {
        $members = $this->memberRepo->listByForum($forumId);
        $relations = [
            ['relation' => 'post_author', 'object' => 'User', 'identifier' => $authorId],
            ['relation' => 'parent_post', 'object' => 'ForumPost', 'identifier' => $post['id']],
            ['relation' => 'parent_forum', 'object' => 'Forum', 'identifier' => $forumId],
        ];

        $author = $this->userRepo->findById($authorId);
        $authorName = isset($author['displayName']) ? trim((string) $author['displayName']) : '';
        $body = $authorName !== ''
            ? $authorName . ' hat einen neuen Beitrag im Forum veröffentlicht.'
            : '';

        foreach ($members as $member) {
            if ($member['userId'] === $authorId) {
                continue;
            }

            $this->notificationService->create(
                userId: $member['userId'],
                type: 'forum_post',
                title: '',
                body: $body,
                data: $relations,
                dedupeKey: 'post:' . $post['id'] . ':user:' . $member['userId'],
            );
        }
    }

    private function notifyOnVoteCreated(array $post, string $voterId): void
    {
        if ($post['userId'] === $voterId) {
            return;
        }

        $voter = $this->userRepo->findById($voterId);
        $voterName = $voter !== null ? $voter['displayName'] : null;

        $postContent = json_decode($post['content'], true);
        $postPreview = $this->extractPostPreview($postContent);

        $body = ($voterName !== null && $postPreview !== '')
            ? $voterName . ' hat deinen Beitrag „' . $postPreview . '“ positiv bewertet.'
            : '';

        $this->notificationService->create(
            userId: $post['userId'],
            type: 'forum_upvote',
            title: '',
            body: $body,
            data: [
                ['relation' => 'voter', 'object' => 'User', 'identifier' => $voterId],
                ['relation' => 'post_author', 'object' => 'User', 'identifier' => $post['userId']],
                ['relation' => 'parent_post', 'object' => 'ForumPost', 'identifier' => $post['id']],
                ['relation' => 'parent_forum', 'object' => 'Forum', 'identifier' => $post['forumId']],
            ],
        );
    }

    private function extractPostPreview(?array $content): string
    {
        if ($content === null) {
            return '';
        }

        $text = $content['text'] ?? null;
        if (is_string($text) && trim($text) !== '') {
            $trimmed = trim($text);
            return mb_strlen($trimmed) > 80 ? mb_substr($trimmed, 0, 80) . '…' : $trimmed;
        }

        $type = $content['type'] ?? null;
        if ($type === 'music' || $type === 'video') {
            $urls = $content['urls'] ?? [];
            if (is_array($urls) && count($urls) > 0) {
                return $urls[0]['platform'] ?? 'Link';
            }
        }

        return '';
    }

    public function updateComment(string $postId, string $commentId, string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            throw new \RuntimeException('text_required');
        }

        $comment = $this->commentRepo->findById($commentId);
        if ($comment === null || $comment['postId'] !== $postId) {
            throw new \RuntimeException('comment_not_found');
        }

        $this->commentRepo->update($commentId, $text);
        $comment = $this->commentRepo->findById($commentId);
        return $this->formatComment($comment);
    }

    public function deleteComment(string $postId, string $commentId): void
    {
        $comment = $this->commentRepo->findById($commentId);
        if ($comment === null || $comment['postId'] !== $postId) {
            throw new \RuntimeException('comment_not_found');
        }

        $hasReplies = $this->commentRepo->hasReplies($commentId);

        if ($hasReplies) {
            $this->commentRepo->softDelete($commentId);
        } else {
            $this->commentRepo->hardDelete($commentId);

            $parentId = $comment['parentId'];
            while ($parentId !== null) {
                $parent = $this->commentRepo->findById($parentId);
                if ($parent === null || $parent['text'] !== null) {
                    break;
                }
                if ($this->commentRepo->hasReplies($parentId)) {
                    break;
                }
                $grandparentId = $parent['parentId'];
                $this->commentRepo->hardDelete($parentId);
                $parentId = $grandparentId;
            }
        }
    }

    // ── Helpers ────────────────────────────────────────────

    private function validateContent(string $type, mixed $content): array
    {
        if (!is_array($content)) {
            throw new \RuntimeException('invalid_content');
        }

        match ($type) {
            'text' => $this->validateTextContent($content),
            'music' => $this->validateMusicContent($content),
            'video' => $this->validateVideoContent($content),
            'web' => $this->validateWebContent($content),
        };

        return $content;
    }

    private function validateTextContent(array $content): void
    {
        if (!isset($content['text']) || !is_string($content['text']) || trim($content['text']) === '') {
            throw new \RuntimeException('content_text_required');
        }
        $content['text'] = trim($content['text']);
    }

    private function validateMusicContent(array $content): void
    {
        if (isset($content['text']) && is_string($content['text'])) {
            $content['text'] = trim($content['text']);
        }

        if (!isset($content['urls']) || !is_array($content['urls'])) {
            $content['urls'] = [];
            return;
        }

        foreach ($content['urls'] as $url) {
            if (!is_array($url) || !isset($url['url']) || !is_string($url['url']) || trim($url['url']) === '') {
                throw new \RuntimeException('invalid_url');
            }
            $url['url'] = trim($url['url']);
            if (!isset($url['platform']) || !in_array($url['platform'], self::VALID_MUSIC_PLATFORMS, true)) {
                $url['platform'] = 'other';
            }
        }
    }

    private function validateVideoContent(array $content): void
    {
        if (isset($content['text']) && is_string($content['text'])) {
            $content['text'] = trim($content['text']);
        }

        if (!isset($content['urls']) || !is_array($content['urls'])) {
            $content['urls'] = [];
            return;
        }

        foreach ($content['urls'] as $url) {
            if (!is_array($url) || !isset($url['url']) || !is_string($url['url']) || trim($url['url']) === '') {
                throw new \RuntimeException('invalid_url');
            }
            $url['url'] = trim($url['url']);
            if (!isset($url['platform']) || !in_array($url['platform'], self::VALID_VIDEO_PLATFORMS, true)) {
                $url['platform'] = 'other';
            }
        }
    }

    private function validateWebContent(array $content): void
    {
        if (isset($content['text']) && is_string($content['text'])) {
            $content['text'] = trim($content['text']);
        }

        if (!isset($content['urls']) || !is_array($content['urls'])) {
            $content['urls'] = [];
            return;
        }

        foreach ($content['urls'] as $i => $url) {
            if (!is_string($url) || trim($url) === '') {
                throw new \RuntimeException('invalid_url');
            }
            $content['urls'][$i] = trim($url);
        }
    }

    private function buildCommentTree(array $comments, ?string $parentId = null): array
    {
        $tree = [];
        foreach ($comments as $comment) {
            if ($comment['parentId'] === $parentId) {
                $node = $this->formatComment($comment);
                $node['children'] = $this->buildCommentTree($comments, $comment['id']);
                $tree[] = $node;
            }
        }
        return $tree;
    }

    private function formatPost(array $p, ?string $userId): array
    {
        $content = json_decode($p['content'], true);

        $result = [
            'id' => $p['id'],
            'forumId' => $p['forumId'],
            'userId' => $p['userId'],
            'userDisplayName' => $p['userDisplayName'] ?? null,
            'userImage' => $p['userImage'] ?? null,
            'type' => $p['type'],
            'content' => $content,
            'isDraft' => (bool) $p['isDraft'],
            'keepForever' => (bool) ($p['keepForever'] ?? false),
            'createdAt' => $p['createdAt'],
            'updatedAt' => $p['updatedAt'],
        ];

        if (isset($p['hasVoted'])) {
            $result['hasVoted'] = (bool) $p['hasVoted'];
        } elseif ($userId !== null) {
            $vote = $this->voteRepo->findByPostAndUser($p['id'], $userId);
            $result['hasVoted'] = $vote !== null;
        }

        if (isset($p['upvoteCount'])) {
            $result['upvoteCount'] = (int) $p['upvoteCount'];
        }
        if (isset($p['commentCount'])) {
            $result['commentCount'] = (int) $p['commentCount'];
        }
        if (isset($p['interactionScore'])) {
            $result['interactionScore'] = (int) $p['interactionScore'];
        }

        if (isset($p['forumName'])) {
            $result['forumName'] = $p['forumName'];
        }

        return $result;
    }

    private function formatComment(array $c): array
    {
        return [
            'id' => $c['id'],
            'postId' => $c['postId'],
            'userId' => $c['userId'],
            'userDisplayName' => $c['userDisplayName'] ?? null,
            'userImage' => $c['userImage'] ?? null,
            'parentId' => $c['parentId'],
            'text' => $c['text'],
            'createdAt' => $c['createdAt'],
            'updatedAt' => $c['updatedAt'],
        ];
    }
}
