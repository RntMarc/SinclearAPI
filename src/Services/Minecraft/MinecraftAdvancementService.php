<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use DateTimeImmutable;
use DateTimeZone;
use Sinclear\Api\Repository\MinecraftAdvancementRepository;
use Sinclear\Api\Repository\MinecraftPlayerRepository;

/**
 * Lesezugriff auf Minecraft-Advancements (Spieler-Detail und Rangliste).
 */
final readonly class MinecraftAdvancementService
{
    public function __construct(
        private MinecraftAdvancementRepository $advancementRepo,
        private MinecraftPlayerRepository $playerRepo,
    ) {}

    /**
     * @return array{data: array<string, mixed>, meta: array{count: int}}
     */
    public function playerAdvancements(string $playerUuid, MinecraftAdvancementQuery $query): array
    {
        $player = $this->playerRepo->findByUuid($playerUuid);
        $catalog = $this->advancementRepo->getCatalogForScope($query->serverId, $query->world);
        $completed = $this->advancementRepo->getCompletedForPlayer($playerUuid, $query->serverId, $query->world);

        $advancements = [];
        $completedTotal = 0;
        $byRoot = [];
        foreach ($catalog as $key => $entry) {
            $done = isset($completed[$key]);
            $root = $entry['root'] ?? 'other';
            if (!isset($byRoot[$root])) {
                $byRoot[$root] = ['completed' => 0, 'total' => 0];
            }
            $byRoot[$root]['total']++;
            if ($done) {
                $completedTotal++;
                $byRoot[$root]['completed']++;
            }

            $advancements[] = [
                'key' => $entry['key'],
                'parent' => $entry['parent'],
                'root' => $entry['root'],
                'frame' => $entry['frame'],
                'titleKey' => $entry['titleKey'],
                'title' => $entry['title'],
                'descriptionKey' => $entry['descriptionKey'],
                'description' => $entry['description'],
                'icon' => $entry['icon'],
                'hidden' => $entry['hidden'],
                'done' => $done,
                'completedAt' => $done ? self::isoUtc($completed[$key]) : null,
            ];
        }

        ksort($byRoot);

        return [
            'data' => [
                'player' => [
                    'uuid' => $playerUuid,
                    'name' => $player !== null && $player['name'] !== null ? (string) $player['name'] : null,
                ],
                'advancements' => $advancements,
                'summary' => [
                    'completed' => $completedTotal,
                    'total' => count($catalog),
                    'byRoot' => (object) $byRoot,
                ],
            ],
            'meta' => ['count' => count($advancements)],
        ];
    }

    /**
     * @return array{data: array<string, mixed>, meta: array{count: int}}
     */
    public function ranking(MinecraftAdvancementQuery $query): array
    {
        $catalogSize = $this->advancementRepo->getCatalogSize($query->serverId, $query->world);
        $rows = $this->advancementRepo->getRanking($query->serverId, $query->limit, $query->world);

        $ranking = [];
        $rank = 0;
        foreach ($rows as $row) {
            $rank++;
            $ranking[] = [
                'rank' => $rank,
                'uuid' => $row['playerUuid'],
                'name' => $row['name'],
                'linkedUserId' => $row['linkedUserId'],
                'avatarUrl' => $row['avatarUrl'],
                'completedCount' => $row['completedCount'],
                'total' => $catalogSize,
                'lastOnlineAt' => $row['lastOnlineAt'] !== null
                    ? self::isoUtc((string) $row['lastOnlineAt'])
                    : null,
            ];
        }

        return [
            'data' => [
                'scope' => $query->serverId !== null ? 'server' : 'global',
                'serverId' => $query->serverId,
                'world' => $query->world,
                'catalogSize' => $catalogSize,
                'ranking' => $ranking,
                'generatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            'meta' => ['count' => count($ranking)],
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
