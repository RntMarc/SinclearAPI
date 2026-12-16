<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use DateTimeImmutable;
use DateTimeZone;
use Sinclear\Api\Repository\MinecraftPlayerRepository;
use Sinclear\Api\Repository\MinecraftSessionRepository;

/**
 * Lesezugriff auf die abgeschlossenen Minecraft-Spielsessionen.
 */
final readonly class MinecraftSessionService
{
    public function __construct(
        private MinecraftSessionRepository $sessionRepo,
        private MinecraftPlayerRepository $playerRepo,
    ) {}

    /**
     * @return array{data: array<string, mixed>, meta: array{count: int}}
     */
    public function playerSessions(string $playerUuid, MinecraftSessionsQuery $query): array
    {
        $player = $this->playerRepo->findByUuid($playerUuid);
        $rows = $this->sessionRepo->findPlayerSessions($playerUuid, $query->serverId, $query->limit, $query->world);
        $stats = $this->sessionRepo->getStatsBySessionIds(array_column($rows, 'id'));

        $sessions = [];
        foreach ($rows as $row) {
            $sessions[] = [
                'id' => $row['id'],
                'serverId' => $row['serverId'],
                'world' => $row['world'],
                'startedAt' => self::isoUtc($row['startedAt']),
                'endedAt' => self::isoUtc($row['endedAt']),
                'durationTicks' => $row['durationTicks'],
                'durationSeconds' => intdiv($row['durationTicks'], 20),
                'stats' => (object) ($stats[$row['id']] ?? []),
            ];
        }

        return [
            'data' => [
                'player' => [
                    'uuid' => $playerUuid,
                    'name' => $player !== null && $player['name'] !== null ? (string) $player['name'] : null,
                ],
                'sessions' => $sessions,
            ],
            'meta' => ['count' => count($sessions)],
        ];
    }

    /**
     * @return array{data: array<string, mixed>, meta: array{count: int}}
     */
    public function recentSessions(MinecraftSessionsQuery $query): array
    {
        $rows = $this->sessionRepo->findRecentSessions($query->serverId, $query->limit, $query->world);
        $stats = $this->sessionRepo->getStatsBySessionIds(array_column($rows, 'id'));

        $sessions = [];
        foreach ($rows as $row) {
            $sessions[] = [
                'id' => $row['id'],
                'serverId' => $row['serverId'],
                'world' => $row['world'],
                'player' => [
                    'uuid' => $row['playerUuid'],
                    'name' => $row['playerName'],
                    'linkedUserId' => $row['linkedUserId'],
                    'avatarUrl' => $row['avatarUrl'],
                ],
                'startedAt' => self::isoUtc($row['startedAt']),
                'endedAt' => self::isoUtc($row['endedAt']),
                'durationTicks' => $row['durationTicks'],
                'durationSeconds' => intdiv($row['durationTicks'], 20),
                'stats' => (object) ($stats[$row['id']] ?? []),
            ];
        }

        return [
            'data' => [
                'scope' => $query->serverId !== null ? 'server' : 'global',
                'serverId' => $query->serverId,
                'world' => $query->world,
                'sessions' => $sessions,
                'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            'meta' => ['count' => count($sessions)],
        ];
    }

    private static function isoUtc(string $value): string
    {
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Exception) {
            return $value;
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
