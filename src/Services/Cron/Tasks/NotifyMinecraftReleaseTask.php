<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Services\Cron\CronTaskInterface;
use Sinclear\Api\Services\Minecraft\MinecraftReleaseWatcher;

/**
 * Prueft regelmaessig das offizielle Mojang-Java-Manifest auf ein neues
 * Release und informiert den Admin per E-Mail (ohne automatischen Download).
 */
final class NotifyMinecraftReleaseTask implements CronTaskInterface
{
    public function getName(): string
    {
        return 'notify_minecraft_release';
    }

    public function getDescription(): string
    {
        return 'Prüft auf neue Minecraft-Java-Versionen und mailt den Admin';
    }

    public function getIntervalSeconds(): int
    {
        return 21600; // alle 6 Stunden
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        /** @var MinecraftReleaseWatcher $watcher */
        $watcher = $container->get(MinecraftReleaseWatcher::class);
        $result = $watcher->checkAndNotify();

        $logger->info('Minecraft release watcher completed', $result);
    }
}
