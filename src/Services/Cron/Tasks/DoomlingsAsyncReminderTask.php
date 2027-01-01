<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Cron\Tasks;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\DoomlingsMatchRepository;
use Sinclear\Api\Services\Cron\CronTaskInterface;
use Sinclear\Api\Services\NotificationService;

/**
 * Sends a gentle reminder for async Doomlings matches where a player has been
 * waiting to move for > 24 hours, and cleans up abandoned lobbies older than 7 days.
 */
final readonly class DoomlingsAsyncReminderTask implements CronTaskInterface
{
    public function getName(): string
    {
        return 'doomlings_async_reminder';
    }

    public function getDescription(): string
    {
        return 'Erinnert Spieler in asynchronen Doomlings-Partien nach 24h Wartezeit und entfernt alte Lobbys.';
    }

    public function getIntervalSeconds(): int
    {
        return 3600; // Hourly
    }

    public function execute(ContainerInterface $container, LoggerInterface $logger): void
    {
        $repo = $container->get(DoomlingsMatchRepository::class);
        $notifications = $container->get(NotificationService::class);

        $matches = $repo->findAsyncMatchesNeedingReminder(24);
        foreach ($matches as $m) {
            $matchId = (string) $m['id'];
            $title = (string) $m['title'];
            $state = json_decode((string) ($m['stateJson'] ?? ''), true);
            if (!is_array($state)) {
                continue;
            }

            $waitingSeat = null;
            if (($state['phase'] ?? '') === 'prompt' && is_array($state['pendingPrompt'] ?? null)) {
                $waitingSeat = (int) $state['pendingPrompt']['seatIndex'];
            } elseif (($state['phase'] ?? '') === 'play_when' && is_array($state['playWhenWindow'] ?? null)) {
                $w = $state['playWhenWindow'];
                $entry = $w['queue'][(int) $w['currentIdx']] ?? null;
                if (is_array($entry)) {
                    $waitingSeat = (int) $entry['seat'];
                }
            } else {
                $waitingSeat = (int) ($state['activePlayerSeat'] ?? 0);
            }

            $uid = (string) ($state['players'][$waitingSeat]['userId'] ?? '');
            if ($uid !== '') {
                $notifications->create(
                    $uid,
                    'doomlings_your_turn',
                    'Erinnerung: Du bist dran in Doomlings!',
                    "{$title}: Deine Mitspieler warten auf deinen Zug.",
                    ['doomlings_match' => $matchId],
                    true,
                    "doomlings_reminder:{$matchId}:" . gmdate('Y-m-d') . ":{$uid}",
                );
            }
            $repo->markTurnReminderSent($matchId);
        }

        $repo->deleteStaleLobbies(7);
    }
}
