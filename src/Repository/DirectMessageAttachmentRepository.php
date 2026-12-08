<?php

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class DirectMessageAttachmentRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * Insert all attachments for a message in one query.
     *
     * @param array<int, array{
     *     kind: string,
     *     content: string,
     *     contentHash: string,
     *     mimeType: string,
     *     width: int,
     *     height: int,
     *     sizeBytes: int,
     *     position?: int
     * }> $attachments
     */
    public function createMany(string $messageId, array $attachments): void
    {
        if ($attachments === []) {
            return;
        }

        $values = [];
        $params = [];
        foreach (array_values($attachments) as $index => $attachment) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3))';
            $params[] = Uuid::uuid7()->toString();
            $params[] = $messageId;
            $params[] = $attachment['kind'];
            $params[] = $attachment['content'];
            $params[] = $attachment['contentHash'];
            $params[] = $attachment['mimeType'];
            $params[] = $attachment['width'];
            $params[] = $attachment['height'];
            $params[] = $attachment['sizeBytes'];
            $params[] = $attachment['position'] ?? $index;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO DirectMessageAttachment
                (id, messageId, kind, content, contentHash, mimeType, width, height, sizeBytes, `position`, createdAt)
             VALUES ' . implode(', ', $values)
        );
        $stmt->execute($params);
    }

    /**
     * Load attachments for many messages at once, grouped by message ID.
     * Ordered by `position` (no N+1 in the message list).
     *
     * @param array<int, string> $messageIds
     * @return array<string, list<array>>
     */
    public function findByMessageIds(array $messageIds): array
    {
        $messageIds = array_values(array_unique(array_filter($messageIds, static fn ($id) => $id !== '')));
        if ($messageIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($messageIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM DirectMessageAttachment
             WHERE messageId IN ($placeholders)
             ORDER BY messageId, `position`"
        );
        $stmt->execute($messageIds);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['messageId']][] = $row;
        }
        return $result;
    }

    /**
     * @return list<array>
     */
    public function findByMessageId(string $messageId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM DirectMessageAttachment WHERE messageId = ? ORDER BY `position`'
        );
        $stmt->execute([$messageId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Resolve an attachment together with its message's conversation.
     *
     * @return array{id: string, messageId: string, conversationId: string, deletedAt: string|null, content: string, mimeType: string, width: int, height: int}|null
     */
    public function findByIdWithConversation(string $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id, a.messageId, a.content, a.mimeType, a.width, a.height,
                    dm.conversationId, dm.deletedAt
             FROM DirectMessageAttachment a
             INNER JOIN DirectMessage dm ON dm.id = a.messageId
             WHERE a.id = ?'
        );
        $stmt->execute([$id]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * Return the ordered attachment-hash sets of the sender's recent messages
     * in one conversation. Used for retry dedupe (same hash list = duplicate).
     *
     * @return array<string, list<string>> messageId => ordered content hashes
     */
    public function findRecentHashSets(string $conversationId, string $senderId, int $windowMinutes): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT dm.id AS messageId, a.contentHash
             FROM DirectMessage dm
             INNER JOIN DirectMessageAttachment a ON a.messageId = dm.id
             WHERE dm.conversationId = ?
               AND dm.senderId = ?
               AND dm.deletedAt IS NULL
               AND dm.createdAt >= DATE_SUB(NOW(3), INTERVAL ? MINUTE)
             ORDER BY dm.seq DESC, a.position ASC'
        );
        $stmt->execute([$conversationId, $senderId, $windowMinutes]);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['messageId']][] = $row['contentHash'];
        }
        return $result;
    }

    public function deleteByMessageId(string $messageId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM DirectMessageAttachment WHERE messageId = ?');
        $stmt->execute([$messageId]);
    }
}
