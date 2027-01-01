<?php

namespace Sinclear\Api\Services\Cron\Tasks;

use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Services\Cron\CronTaskInterface;

final class CleanupForumPostsTask implements CronTaskInterface
{
    private const int RETENTION_YEARS = 3;
    private const int BATCH_SIZE = 500;

    public function getName(): string
    {
        return 'cleanup_forum_posts';
    }

    public function getDescription(): string
    {
        return 'Löscht Forum-Posts älter als 3 Jahre (außer keepForever) inkl. Kommentaren und Votes (gebatcht)';
    }

    public function getIntervalSeconds(): int
    {
        return 86400; // 24 Stunden
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        $pdo = $container->get(PDO::class);

        $totalPosts = 0;
        $totalComments = 0;
        $totalVotes = 0;

        do {
            $pdo->beginTransaction();

            try {
                $stmt = $pdo->prepare(
                    'SELECT id FROM FeedPosts
                     WHERE keepForever = 0
                       AND createdAt < DATE_SUB(NOW(3), INTERVAL ? YEAR)
                     ORDER BY createdAt
                     LIMIT ?
                     FOR UPDATE'
                );
                $stmt->execute([self::RETENTION_YEARS, self::BATCH_SIZE]);
                $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

                if ($ids === []) {
                    $pdo->commit();
                    break;
                }

                $placeholders = implode(',', array_fill(0, count($ids), '?'));

                $stmt = $pdo->prepare(
                    "DELETE FROM FeedPostComment WHERE postId IN ($placeholders)"
                );
                $stmt->execute($ids);
                $totalComments += $stmt->rowCount();

                $stmt = $pdo->prepare(
                    "DELETE FROM FeedPostVote WHERE postId IN ($placeholders)"
                );
                $stmt->execute($ids);
                $totalVotes += $stmt->rowCount();

                $stmt = $pdo->prepare(
                    "DELETE FROM FeedPosts WHERE id IN ($placeholders)"
                );
                $stmt->execute($ids);
                $totalPosts += $stmt->rowCount();

                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        } while (count($ids) === self::BATCH_SIZE);

        // Sicherheitsnetz: Kommentare/Votes, deren Post nicht mehr existiert.
        $stmt = $pdo->prepare(
            'DELETE c FROM FeedPostComment c
             LEFT JOIN FeedPosts p ON p.id = c.postId
             WHERE p.id IS NULL'
        );
        $stmt->execute();
        $orphanComments = $stmt->rowCount();

        $stmt = $pdo->prepare(
            'DELETE v FROM FeedPostVote v
             LEFT JOIN FeedPosts p ON p.id = v.postId
             WHERE p.id IS NULL'
        );
        $stmt->execute();
        $orphanVotes = $stmt->rowCount();

        $logger->info(
            "Forum retention cleanup: $totalPosts Posts, $totalComments Kommentare, "
            . "$totalVotes Votes gelöscht; $orphanComments verwaiste Kommentare, "
            . "$orphanVotes verwaiste Votes entfernt"
        );
    }
}
