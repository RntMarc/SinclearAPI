<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Services\Cron\CronTaskInterface;

/**
 * Entfernt abgelaufene Stories nach Ablauf einer 30-taegigen Kulanzfrist
 * (gebatcht, da Story.image Base64-Bilddaten als longtext enthaelt).
 *
 * Reise-Erinnerungen (Story.tripId IS NOT NULL) bleiben dauerhaft erhalten;
 * ihre StoryView- und StoryReaction-Eintraege werden nach der Kulanzfrist
 * dennoch bereinigt.
 */
final class CleanupExpiredStoriesTask implements CronTaskInterface
{
    private const int GRACE_DAYS = 30;
    private const int BATCH_SIZE = 200;

    public function getName(): string
    {
        return 'cleanup_expired_stories';
    }

    public function getDescription(): string
    {
        return 'Löscht abgelaufene Stories (ohne Reise-Erinnerung) nach 30 Tagen Kulanzfrist und bereinigt Views/Reaktionen aller abgelaufenen Stories (gebatcht)';
    }

    public function getIntervalSeconds(): int
    {
        return 86400; // 24 Stunden
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        $pdo = $container->get(PDO::class);

        $totalStories = 0;
        $totalViews = 0;
        $totalReactions = 0;

        // 1. Reguläre abgelaufene Stories (tripId IS NULL) komplett entfernen.
        do {
            $pdo->beginTransaction();

            try {
                $stmt = $pdo->prepare(
                    'SELECT id FROM Story
                     WHERE tripId IS NULL
                       AND expiresAt < DATE_SUB(NOW(3), INTERVAL ? DAY)
                     ORDER BY expiresAt
                     LIMIT ?
                     FOR UPDATE'
                );
                $stmt->execute([self::GRACE_DAYS, self::BATCH_SIZE]);
                $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

                if ($ids === []) {
                    $pdo->commit();
                    break;
                }

                $placeholders = implode(',', array_fill(0, count($ids), '?'));

                $stmt = $pdo->prepare(
                    "DELETE FROM StoryView WHERE storyId IN ($placeholders)"
                );
                $stmt->execute($ids);
                $totalViews += $stmt->rowCount();

                $stmt = $pdo->prepare(
                    "DELETE FROM StoryReaction WHERE storyId IN ($placeholders)"
                );
                $stmt->execute($ids);
                $totalReactions += $stmt->rowCount();

                $stmt = $pdo->prepare(
                    "DELETE FROM StoryOverlay WHERE storyId IN ($placeholders)"
                );
                $stmt->execute($ids);

                $stmt = $pdo->prepare(
                    "UPDATE DirectMessage SET replyToStoryId = NULL WHERE replyToStoryId IN ($placeholders)"
                );
                $stmt->execute($ids);

                $stmt = $pdo->prepare(
                    "DELETE FROM Story WHERE id IN ($placeholders)"
                );
                $stmt->execute($ids);
                $totalStories += $stmt->rowCount();

                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        } while (count($ids) === self::BATCH_SIZE);

        // 2. Views/Reaktionen abgelaufener Reise-Erinnerungen bereinigen
        //    (die Story-Zeile selbst bleibt dauerhaft gespeichert).
        //    MySQL erlaubt bei Multi-Table-DELETE kein LIMIT, daher erst IDs
        //    je Batch selektieren und dann gezielt löschen.
        do {
            $stmt = $pdo->prepare(
                'SELECT sv.id FROM StoryView sv
                 JOIN Story s ON s.id = sv.storyId
                 WHERE s.tripId IS NOT NULL
                   AND s.expiresAt < DATE_SUB(NOW(3), INTERVAL ? DAY)
                 LIMIT ?'
            );
            $stmt->execute([self::GRACE_DAYS, self::BATCH_SIZE]);
            $viewIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if ($viewIds === []) {
                break;
            }

            $placeholders = implode(',', array_fill(0, count($viewIds), '?'));
            $del = $pdo->prepare("DELETE FROM StoryView WHERE id IN ($placeholders)");
            $del->execute($viewIds);
            $totalViews += $del->rowCount();
        } while (count($viewIds) === self::BATCH_SIZE);

        do {
            $stmt = $pdo->prepare(
                'SELECT sr.id FROM StoryReaction sr
                 JOIN Story s ON s.id = sr.storyId
                 WHERE s.tripId IS NOT NULL
                   AND s.expiresAt < DATE_SUB(NOW(3), INTERVAL ? DAY)
                 LIMIT ?'
            );
            $stmt->execute([self::GRACE_DAYS, self::BATCH_SIZE]);
            $reactionIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if ($reactionIds === []) {
                break;
            }

            $placeholders = implode(',', array_fill(0, count($reactionIds), '?'));
            $del = $pdo->prepare("DELETE FROM StoryReaction WHERE id IN ($placeholders)");
            $del->execute($reactionIds);
            $totalReactions += $del->rowCount();
        } while (count($reactionIds) === self::BATCH_SIZE);

        $logger->info(
            "Story retention cleanup: $totalStories Stories, $totalViews Views, "
            . "$totalReactions Reaktionen gelöscht"
        );
    }
}
