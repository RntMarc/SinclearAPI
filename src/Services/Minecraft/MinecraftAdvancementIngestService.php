<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\MinecraftAdvancementRepository;
use Sinclear\Api\Repository\MinecraftPlayerRepository;
use Sinclear\Api\Repository\MinecraftStatRepository;
use Sinclear\Api\Services\OnFireService;

/**
 * Speichert einen validierten Minecraft-Advancement-Sync.
 *
 * Ein mitgelieferter Katalog ersetzt den Katalog der Quelle; Spielerlisten
 * synchronisieren die erledigten Advancements inklusive Abschlusszeitpunkt.
 */
final readonly class MinecraftAdvancementIngestService
{
    public function __construct(
        private PDO $pdo,
        private MinecraftAdvancementRepository $advancementRepo,
        private MinecraftPlayerRepository $playerRepo,
        private MinecraftStatRepository $statRepo,
        private LoggerInterface $logger,
        private ?OnFireService $onFireService = null,
    ) {}

    /**
     * @param array{
     *     schemaVersion: int,
     *     serverId: string,
     *     world: string,
     *     collectedAt: string,
     *     catalogHash: string|null,
     *     catalog: list<array{
     *         key: string,
     *         parent: string|null,
     *         root: string|null,
     *         frame: string,
     *         titleKey: string|null,
     *         title: string,
     *         descriptionKey: string|null,
     *         description: string|null,
     *         icon: string|null,
     *         hidden: bool
     *     }>|null,
     *     players: list<array{
     *         uuid: string,
     *         name: string|null,
     *         dataVersion: int|null,
     *         completed: list<array{key: string, completedAt: string}>
     *     }>
     * } $payload
     *
     * @return array{
     *     accepted: int,
     *     completedAdvancements: int,
     *     catalogUpdated: bool,
     *     catalogSize: int
     * }
     */
    public function ingest(array $payload): array
    {
        $serverId = $payload['serverId'];
        $world = $payload['world'];
        $catalog = $payload['catalog'];
        $players = $payload['players'];
        $receivedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');

        $this->pdo->beginTransaction();
        try {
            $sourceId = $this->statRepo->getOrCreateSource($serverId, $world);

            if ($catalog !== null) {
                $this->advancementRepo->replaceCatalog($sourceId, $catalog, $receivedAt);
            }

            $allCompletedKeys = [];
            foreach ($players as $player) {
                foreach ($player['completed'] as $item) {
                    $allCompletedKeys[] = $item['key'];
                }
            }
            $this->advancementRepo->ensureCatalogPlaceholders($sourceId, $allCompletedKeys, $receivedAt);

            if ($players !== []) {
                $this->playerRepo->upsertMany(array_map(
                    static fn (array $player): array => [
                        'uuid' => $player['uuid'],
                        'name' => $player['name'],
                        'collectedAt' => $payload['collectedAt'],
                    ],
                    $players,
                ));
            }

            $completedCount = 0;
            $newlyCompletedByUuid = [];
            foreach ($players as $player) {
                $existingKeys = [];
                if ($this->onFireService !== null && $player['completed'] !== []) {
                    $stmt = $this->pdo->prepare(
                        'SELECT advancementKey FROM MinecraftPlayerAdvancement WHERE sourceId = ? AND playerUuid = ?'
                    );
                    $stmt->execute([$sourceId, $player['uuid']]);
                    $existingKeys = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
                }

                $this->advancementRepo->replacePlayerCompletions(
                    $sourceId,
                    $player['uuid'],
                    $player['completed'],
                    $receivedAt,
                );
                $completedCount += count($player['completed']);

                if ($this->onFireService !== null) {
                    foreach ($player['completed'] as $item) {
                        if (!isset($existingKeys[$item['key']])) {
                            $newlyCompletedByUuid[$player['uuid']][] = $item['key'];
                        }
                    }
                }
            }

            $catalogSize = $this->advancementRepo->getCatalogSizeForSource($sourceId);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->logger->info('[MinecraftIngest] advancements synced', [
            'serverId' => $serverId,
            'players' => count($players),
            'completedAdvancements' => $completedCount,
            'catalogUpdated' => $catalog !== null,
            'catalogSize' => $catalogSize,
        ]);

        foreach ($newlyCompletedByUuid as $uuid => $keys) {
            foreach ($keys as $key) {
                $this->onFireService?->recordForMinecraftUuid($uuid, 'minecraft_advancement', $key);
            }
        }

        return [
            'accepted' => count($players),
            'completedAdvancements' => $completedCount,
            'catalogUpdated' => $catalog !== null,
            'catalogSize' => $catalogSize,
        ];
    }
}
