<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use PDO;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Services\Cron\CronTaskInterface;

/**
 * Bereinigt abgelaufene kurz- und langlebige Auth-/API-Tokens zentral ueber
 * bin/cron.php (ersetzt die frueheren MySQL-Events fuer LaMetricToken und
 * McpApiKey und ergaenzt WebauthnChallenge sowie DavToken).
 */
final class CleanupExpiredTokensTask implements CronTaskInterface
{
    public function getName(): string
    {
        return 'cleanup_expired_tokens';
    }

    public function getDescription(): string
    {
        return 'Löscht abgelaufene OAuth-Challenges, DAV-, LaMetric- und MCP-Tokens';
    }

    public function getIntervalSeconds(): int
    {
        return 86400; // 24 Stunden
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        $pdo = $container->get(PDO::class);

        $challenges = $this->deleteExec(
            $pdo,
            'DELETE FROM WebauthnChallenge WHERE expiresAt < NOW(3)',
        );
        $davTokens = $this->deleteExec(
            $pdo,
            'DELETE FROM DavToken WHERE expiresAt < NOW()',
        );
        $laMetricTokens = $this->deleteExec(
            $pdo,
            'DELETE FROM LaMetricToken WHERE expiresAt < NOW()',
        );
        $mcpKeys = $this->deleteExec(
            $pdo,
            'DELETE FROM McpApiKey WHERE expiresAt < NOW()',
        );

        $logger->info(
            "Expired tokens cleanup: $challenges OAuth-Challenges, $davTokens DAV-Tokens, "
            . "$laMetricTokens LaMetric-Tokens, $mcpKeys MCP-Keys gelöscht"
        );
    }

    private function deleteExec(PDO $pdo, string $sql): int
    {
        $deleted = $pdo->exec($sql);

        return $deleted === false ? 0 : $deleted;
    }
}
