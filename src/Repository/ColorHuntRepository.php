<?php

declare(strict_types=1);

namespace Sinclear\Api\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final readonly class ColorHuntRepository
{
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * Legt eine neue Color-Hunt-Runde inkl. Ersteller-Teilnehmer und optionalen Einladungen an.
     *
     * @param array{
     *     title: string,
     *     creatorId: string,
     *     mode: string,
     *     colorMode: string,
     *     sharedColorKey: string|null,
     *     gridSize: int,
     *     startsAt: string,
     *     endsAt: string|null,
     *     timezone: string,
     *     creatorColorKey: string,
     *     invitedUsers: list<array{userId: string, colorKey: string}>
     * } $data
     */
    public function createRound(array $data): string
    {
        $roundId = Uuid::uuid7()->toString();
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO ColorHuntRound
                    (id, title, creatorId, mode, colorMode, sharedColorKey, gridSize, status, startsAt, endsAt, timezone, createdAt, updatedAt)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'active\', ?, ?, ?, NOW(3), NOW(3))'
            );
            $stmt->execute([
                $roundId,
                $data['title'],
                $data['creatorId'],
                $data['mode'],
                $data['colorMode'],
                $data['sharedColorKey'],
                $data['gridSize'],
                $data['startsAt'],
                $data['endsAt'],
                $data['timezone'],
            ]);

            $creatorPartId = Uuid::uuid7()->toString();
            $partStmt = $this->pdo->prepare(
                'INSERT INTO ColorHuntParticipant
                    (id, roundId, userId, status, colorKey, rerollUsed, totalPoints, filledCount, joinedAt, createdAt, updatedAt)
                 VALUES (?, ?, ?, \'joined\', ?, 0, 0, 0, NOW(3), NOW(3), NOW(3))'
            );
            $partStmt->execute([
                $creatorPartId,
                $roundId,
                $data['creatorId'],
                $data['creatorColorKey'],
            ]);

            if ($data['invitedUsers'] !== []) {
                $invStmt = $this->pdo->prepare(
                    'INSERT IGNORE INTO ColorHuntParticipant
                        (id, roundId, userId, status, colorKey, rerollUsed, totalPoints, filledCount, createdAt, updatedAt)
                     VALUES (?, ?, ?, \'invited\', ?, 0, 0, 0, NOW(3), NOW(3))'
                );
                foreach ($data['invitedUsers'] as $inv) {
                    $invStmt->execute([
                        Uuid::uuid7()->toString(),
                        $roundId,
                        $inv['userId'],
                        $inv['colorKey'],
                    ]);
                }
            }

            if ($startedTx) {
                $this->pdo->commit();
            }

            return $roundId;
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    public function findRoundById(string $roundId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.*, u.displayName AS creatorDisplayName, u.avatarUrl AS creatorAvatar
             FROM ColorHuntRound r
             LEFT JOIN User u ON u.id = r.creatorId
             WHERE r.id = ?
             LIMIT 1'
        );
        $stmt->execute([$roundId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Listet Runden nach Filter (`mine` | `open` | `ended`) paginiert auf.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listRounds(string $userId, string $filter, int $page, int $limit): array
    {
        $offset = ($page - 1) * $limit;

        if ($filter === 'open') {
            $where = "r.mode = 'open' AND r.status = 'active' AND (r.endsAt IS NULL OR r.endsAt > NOW(3))";
            $params = [];
            $order = 'r.createdAt DESC';
        } elseif ($filter === 'ended') {
            $where = "EXISTS (
                SELECT 1 FROM ColorHuntParticipant p
                WHERE p.roundId = r.id AND p.userId = ? AND p.status = 'joined'
            ) AND (r.status = 'ended' OR (r.endsAt IS NOT NULL AND r.endsAt <= NOW(3)))";
            $params = [$userId];
            $order = 'COALESCE(r.endedAt, r.endsAt, r.updatedAt) DESC';
        } else {
            // mine: aktive Runden, bei denen der Nutzer eingeladen oder beigetreten ist
            $where = "EXISTS (
                SELECT 1 FROM ColorHuntParticipant p
                WHERE p.roundId = r.id AND p.userId = ? AND p.status IN ('joined', 'invited')
            ) AND r.status = 'active' AND (r.endsAt IS NULL OR r.endsAt > NOW(3))";
            $params = [$userId];
            $order = 'r.updatedAt DESC';
        }

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM ColorHuntRound r WHERE {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT r.*, u.displayName AS creatorDisplayName, u.avatarUrl AS creatorAvatar
                FROM ColorHuntRound r
                LEFT JOIN User u ON u.id = r.creatorId
                WHERE {$where}
                ORDER BY {$order}
                LIMIT ? OFFSET ?";
        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return ['items' => $rows, 'total' => $total];
    }

    /**
     * Lädt alle Teilnehmer für eine Liste von Runden-IDs (ohne N+1).
     *
     * @param list<string> $roundIds
     * @return array<string, list<array<string, mixed>>> Map `roundId => participants`
     */
    public function findParticipantsForRounds(array $roundIds): array
    {
        if ($roundIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($roundIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT p.*, u.displayName, u.avatarUrl AS avatar
             FROM ColorHuntParticipant p
             INNER JOIN User u ON u.id = p.userId
             WHERE p.roundId IN ({$placeholders})
             ORDER BY p.totalPoints DESC, p.filledCount DESC, p.joinedAt ASC"
        );
        $stmt->execute($roundIds);

        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(string) $row['roundId']][] = $row;
        }

        return $grouped;
    }

    /**
     * Lädt die belegten Slot-Indizes je Teilnehmer für eine Liste von Runden-IDs
     * (für farbige Mini-Grids im Hub & Leaderboard ohne Foto-BLOBs).
     *
     * @param list<string> $roundIds
     * @return array<string, list<int>> Map `participantId => [slotIndex, ...]`
     */
    public function findFilledSlotsForRounds(array $roundIds): array
    {
        if ($roundIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($roundIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT participantId, slotIndex
             FROM ColorHuntEntry
             WHERE roundId IN ({$placeholders})
             ORDER BY slotIndex ASC"
        );
        $stmt->execute($roundIds);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(string) $row['participantId']][] = (int) $row['slotIndex'];
        }

        return $map;
    }

    /** @return array<string, mixed>|null */
    public function findParticipant(string $roundId, string $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.*, u.displayName, u.avatarUrl AS avatar
             FROM ColorHuntParticipant p
             INNER JOIN User u ON u.id = p.userId
             WHERE p.roundId = ? AND p.userId = ?
             LIMIT 1'
        );
        $stmt->execute([$roundId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<string> */
    public function findUsedColorKeys(string $roundId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT colorKey FROM ColorHuntParticipant
             WHERE roundId = ? AND status IN ('joined', 'invited')"
        );
        $stmt->execute([$roundId]);

        /** @var list<string> $keys */
        $keys = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return $keys;
    }

    public function upsertParticipantJoined(string $roundId, string $userId, string $colorKey): string
    {
        $existing = $this->findParticipant($roundId, $userId);
        if ($existing !== null) {
            $stmt = $this->pdo->prepare(
                "UPDATE ColorHuntParticipant
                 SET status = 'joined', joinedAt = COALESCE(joinedAt, NOW(3)), updatedAt = NOW(3)
                 WHERE id = ?"
            );
            $stmt->execute([(string) $existing['id']]);

            return (string) $existing['id'];
        }

        $id = Uuid::uuid7()->toString();
        $stmt = $this->pdo->prepare(
            "INSERT INTO ColorHuntParticipant
                (id, roundId, userId, status, colorKey, rerollUsed, totalPoints, filledCount, joinedAt, createdAt, updatedAt)
             VALUES (?, ?, ?, 'joined', ?, 0, 0, 0, NOW(3), NOW(3), NOW(3))"
        );
        $stmt->execute([$id, $roundId, $userId, $colorKey]);

        return $id;
    }

    public function inviteParticipant(string $roundId, string $userId, string $colorKey): bool
    {
        $existing = $this->findParticipant($roundId, $userId);
        if ($existing !== null) {
            if ((string) $existing['status'] === 'declined') {
                $stmt = $this->pdo->prepare(
                    "UPDATE ColorHuntParticipant
                     SET status = 'invited', colorKey = ?, updatedAt = NOW(3)
                     WHERE id = ?"
                );
                $stmt->execute([$colorKey, (string) $existing['id']]);

                return true;
            }

            return false;
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO ColorHuntParticipant
                (id, roundId, userId, status, colorKey, rerollUsed, totalPoints, filledCount, createdAt, updatedAt)
             VALUES (?, ?, ?, 'invited', ?, 0, 0, 0, NOW(3), NOW(3))"
        );
        $stmt->execute([Uuid::uuid7()->toString(), $roundId, $userId, $colorKey]);

        return true;
    }

    public function declineInvite(string $roundId, string $userId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE ColorHuntParticipant
             SET status = 'declined', updatedAt = NOW(3)
             WHERE roundId = ? AND userId = ? AND status = 'invited'"
        );
        $stmt->execute([$roundId, $userId]);

        return $stmt->rowCount() > 0;
    }

    public function rerollParticipantColor(string $participantId, string $newColorKey): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE ColorHuntParticipant
             SET colorKey = ?, rerollUsed = 1, updatedAt = NOW(3)
             WHERE id = ?'
        );
        $stmt->execute([$newColorKey, $participantId]);
    }

    /**
     * Lädt alle Entries eines Teilnehmers (Metadaten ohne BLOBs).
     *
     * @return list<array<string, mixed>>
     */
    public function findEntriesByParticipant(string $participantId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT e.id, e.roundId, e.participantId, e.userId, e.slotIndex,
                    e.colorMatchPercent, e.points, e.capturedAt, e.timezone,
                    e.createdAt, e.updatedAt,
                    (p.entryId IS NOT NULL) AS hasPhoto
             FROM ColorHuntEntry e
             LEFT JOIN ColorHuntEntryPhoto p ON p.entryId = e.id
             WHERE e.participantId = ?
             ORDER BY e.slotIndex ASC'
        );
        $stmt->execute([$participantId]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findEntryById(string $entryId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT e.*, r.status AS roundStatus, r.endsAt AS roundEndsAt, r.mode AS roundMode,
                    r.creatorId AS roundCreatorId, r.photosPurgedAt, r.gridSize,
                    p.colorKey, u.displayName AS ownerDisplayName
             FROM ColorHuntEntry e
             INNER JOIN ColorHuntRound r ON r.id = e.roundId
             INNER JOIN ColorHuntParticipant p ON p.id = e.participantId
             LEFT JOIN User u ON u.id = e.userId
             WHERE e.id = ?
             LIMIT 1'
        );
        $stmt->execute([$entryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Legt ein Slot-Foto an oder ersetzt es atomar inkl. BLOB + Thumbnail.
     *
     * @param array{
     *     roundId: string,
     *     participantId: string,
     *     userId: string,
     *     slotIndex: int,
     *     colorMatchPercent: int,
     *     points: int,
     *     capturedAt: string,
     *     timezone: string,
     *     mimeType: string,
     *     width: int,
     *     height: int,
     *     sizeBytes: int,
     *     photoData: string,
     *     thumbData: string,
     *     thumbMime: string
     * } $data
     */
    public function upsertSlotEntryWithPhoto(array $data): string
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $existingStmt = $this->pdo->prepare(
                'SELECT id FROM ColorHuntEntry WHERE participantId = ? AND slotIndex = ? LIMIT 1'
            );
            $existingStmt->execute([$data['participantId'], $data['slotIndex']]);
            $existingId = $existingStmt->fetchColumn();

            if (is_string($existingId) && $existingId !== '') {
                $entryId = $existingId;
                $upd = $this->pdo->prepare(
                    'UPDATE ColorHuntEntry
                     SET colorMatchPercent = ?, points = ?, capturedAt = ?, timezone = ?, updatedAt = NOW(3)
                     WHERE id = ?'
                );
                $upd->execute([
                    $data['colorMatchPercent'],
                    $data['points'],
                    $data['capturedAt'],
                    $data['timezone'],
                    $entryId,
                ]);

                $photoStmt = $this->pdo->prepare(
                    'INSERT INTO ColorHuntEntryPhoto
                        (entryId, mimeType, thumbMime, width, height, sizeBytes, photoData, thumbData, createdAt)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3))
                     ON DUPLICATE KEY UPDATE
                        mimeType = VALUES(mimeType),
                        thumbMime = VALUES(thumbMime),
                        width = VALUES(width),
                        height = VALUES(height),
                        sizeBytes = VALUES(sizeBytes),
                        photoData = VALUES(photoData),
                        thumbData = VALUES(thumbData),
                        createdAt = NOW(3)'
                );
                $photoStmt->bindValue(1, $entryId);
                $photoStmt->bindValue(2, $data['mimeType']);
                $photoStmt->bindValue(3, $data['thumbMime']);
                $photoStmt->bindValue(4, $data['width'], PDO::PARAM_INT);
                $photoStmt->bindValue(5, $data['height'], PDO::PARAM_INT);
                $photoStmt->bindValue(6, $data['sizeBytes'], PDO::PARAM_INT);
                $photoStmt->bindValue(7, $data['photoData'], PDO::PARAM_LOB);
                $photoStmt->bindValue(8, $data['thumbData'], PDO::PARAM_LOB);
                $photoStmt->execute();
            } else {
                $entryId = Uuid::uuid7()->toString();
                $ins = $this->pdo->prepare(
                    'INSERT INTO ColorHuntEntry
                        (id, roundId, participantId, userId, slotIndex, colorMatchPercent, points, capturedAt, timezone, createdAt, updatedAt)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))'
                );
                $ins->execute([
                    $entryId,
                    $data['roundId'],
                    $data['participantId'],
                    $data['userId'],
                    $data['slotIndex'],
                    $data['colorMatchPercent'],
                    $data['points'],
                    $data['capturedAt'],
                    $data['timezone'],
                ]);

                $photoStmt = $this->pdo->prepare(
                    'INSERT INTO ColorHuntEntryPhoto
                        (entryId, mimeType, thumbMime, width, height, sizeBytes, photoData, thumbData, createdAt)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3))'
                );
                $photoStmt->bindValue(1, $entryId);
                $photoStmt->bindValue(2, $data['mimeType']);
                $photoStmt->bindValue(3, $data['thumbMime']);
                $photoStmt->bindValue(4, $data['width'], PDO::PARAM_INT);
                $photoStmt->bindValue(5, $data['height'], PDO::PARAM_INT);
                $photoStmt->bindValue(6, $data['sizeBytes'], PDO::PARAM_INT);
                $photoStmt->bindValue(7, $data['photoData'], PDO::PARAM_LOB);
                $photoStmt->bindValue(8, $data['thumbData'], PDO::PARAM_LOB);
                $photoStmt->execute();
            }

            if ($startedTx) {
                $this->pdo->commit();
            }

            return $entryId;
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function deleteSlotEntry(string $participantId, int $slotIndex): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM ColorHuntEntry WHERE participantId = ? AND slotIndex = ? LIMIT 1'
        );
        $stmt->execute([$participantId, $slotIndex]);
        $entryId = $stmt->fetchColumn();
        if (!is_string($entryId) || $entryId === '') {
            return null;
        }

        $this->deleteEntryById($entryId);

        return $entryId;
    }

    public function deleteEntryById(string $entryId): bool
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare('DELETE FROM ColorHuntEntryPhoto WHERE entryId = ?')->execute([$entryId]);
            $del = $this->pdo->prepare('DELETE FROM ColorHuntEntry WHERE id = ?');
            $del->execute([$entryId]);
            $deleted = $del->rowCount() > 0;
            if ($startedTx) {
                $this->pdo->commit();
            }

            return $deleted;
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lädt entweder das Vollbild (`full`) oder das Thumbnail (`thumb`) eines Entries.
     *
     * @return array{data: string, mimeType: string}|null
     */
    public function findEntryPhoto(string $entryId, string $variant = 'full'): ?array
    {
        $col = $variant === 'thumb' ? 'thumbData' : 'photoData';
        $mimeCol = $variant === 'thumb' ? 'thumbMime' : 'mimeType';

        $stmt = $this->pdo->prepare(
            "SELECT {$col} AS data, {$mimeCol} AS mimeType FROM ColorHuntEntryPhoto WHERE entryId = ? LIMIT 1"
        );
        $stmt->execute([$entryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_string($row['data'])) {
            return null;
        }

        return [
            'data' => $row['data'],
            'mimeType' => (string) $row['mimeType'],
        ];
    }

    /**
     * Aktualisiert die gecachten Punkte & Anzahl Felder eines Teilnehmers.
     */
    public function updateParticipantScore(
        string $participantId,
        int $totalPoints,
        int $filledCount,
        bool $isComplete,
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE ColorHuntParticipant
             SET totalPoints = ?,
                 filledCount = ?,
                 completedAt = CASE
                     WHEN ? = 1 THEN COALESCE(completedAt, NOW(3))
                     ELSE NULL
                 END,
                 updatedAt = NOW(3)
             WHERE id = ?'
        );
        $stmt->execute([$totalPoints, $filledCount, $isComplete ? 1 : 0, $participantId]);
    }

    public function markRoundEnded(string $roundId): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE ColorHuntRound
             SET status = 'ended', endedAt = COALESCE(endedAt, NOW(3)), updatedAt = NOW(3)
             WHERE id = ? AND status = 'active'"
        );
        $stmt->execute([$roundId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Löscht eine Runde inkl. aller abhängigen Zeilen (explizit + FK Cascade).
     *
     * @return list<string> Gelöschte Entry-IDs (für polymorphes Moderation-Cleanup)
     */
    public function deleteRound(string $roundId): array
    {
        $stmt = $this->pdo->prepare('SELECT id FROM ColorHuntEntry WHERE roundId = ?');
        $stmt->execute([$roundId]);
        /** @var list<string> $entryIds */
        $entryIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare(
                'DELETE p FROM ColorHuntEntryPhoto p
                 INNER JOIN ColorHuntEntry e ON e.id = p.entryId
                 WHERE e.roundId = ?'
            )->execute([$roundId]);
            $this->pdo->prepare('DELETE FROM ColorHuntEntry WHERE roundId = ?')->execute([$roundId]);
            $this->pdo->prepare('DELETE FROM ColorHuntParticipant WHERE roundId = ?')->execute([$roundId]);
            $this->pdo->prepare('DELETE FROM ColorHuntRound WHERE id = ?')->execute([$roundId]);

            if ($startedTx) {
                $this->pdo->commit();
            }

            return $entryIds;
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Findet alle aktiven Runden, deren Zeitlimit abgelaufen ist.
     *
     * @return list<array<string, mixed>>
     */
    public function findExpiredActiveRounds(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM ColorHuntRound
             WHERE status = 'active' AND endsAt IS NOT NULL AND endsAt <= NOW(3)
             ORDER BY endsAt ASC
             LIMIT ?"
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * Bereinigt Fotos von Runden, die seit mindestens `$retentionDays` Tagen beendet sind.
     * Runden, Teilnehmer, Scores und Slot-Belegung (Mini-Grids) bleiben erhalten.
     *
     * @return array{roundsPurged: int, photosDeleted: int}
     */
    public function purgeExpiredRoundPhotos(int $retentionDays = 60): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM ColorHuntRound
             WHERE status = 'ended'
               AND photosPurgedAt IS NULL
               AND COALESCE(endedAt, endsAt) < DATE_SUB(NOW(3), INTERVAL ? DAY)
             LIMIT 100"
        );
        $stmt->bindValue(1, $retentionDays, PDO::PARAM_INT);
        $stmt->execute();
        /** @var list<string> $roundIds */
        $roundIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if ($roundIds === []) {
            return ['roundsPurged' => 0, 'photosDeleted' => 0];
        }

        $placeholders = implode(',', array_fill(0, count($roundIds), '?'));
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $delStmt = $this->pdo->prepare(
                "DELETE p FROM ColorHuntEntryPhoto p
                 INNER JOIN ColorHuntEntry e ON e.id = p.entryId
                 WHERE e.roundId IN ({$placeholders})"
            );
            $delStmt->execute($roundIds);
            $photosDeleted = $delStmt->rowCount();

            $updStmt = $this->pdo->prepare(
                "UPDATE ColorHuntRound
                 SET photosPurgedAt = NOW(3), updatedAt = NOW(3)
                 WHERE id IN ({$placeholders})"
            );
            $updStmt->execute($roundIds);

            if ($startedTx) {
                $this->pdo->commit();
            }

            return [
                'roundsPurged' => count($roundIds),
                'photosDeleted' => $photosDeleted,
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Summe aller Punkte eines Nutzers über alle abgeschlossenen Runden
     * (für das globale Arcade-Leaderboard).
     */
    public function sumCompletedPointsForUser(string $userId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(p.totalPoints), 0)
             FROM ColorHuntParticipant p
             INNER JOIN ColorHuntRound r ON r.id = p.roundId
             WHERE p.userId = ? AND p.status = 'joined' AND r.status = 'ended'"
        );
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    public function deleteModerationRequestsForEntries(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($entryIds), '?'));
        $stmt = $this->pdo->prepare(
            "DELETE FROM ModerationRequest
             WHERE objectType = 'color_hunt_entry' AND objectId IN ({$placeholders})"
        );
        $stmt->execute($entryIds);
    }
}
