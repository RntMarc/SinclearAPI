<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\MinecraftPlayerRepository;
use Sinclear\Api\Repository\MinecraftSessionRepository;
use Sinclear\Api\Repository\MinecraftStatRepository;
use Sinclear\Api\Services\OnFireService;

/**
 * Speichert validierte, abgeschlossene Minecraft-Spielsessionen.
 *
 * Die `sessionId` ist der Idempotenz-Schluessel je Session; bereits bekannte
 * Sessions werden uebersprungen. Der Batch wird ganz oder gar nicht
 * gespeichert (eine Transaktion).
 */
final readonly class MinecraftSessionIngestService
{
    public function __construct(
        private PDO $pdo,
        private MinecraftSessionRepository $sessionRepo,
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
     *     sessions: list<array{
     *         sessionId: string,
     *         playerUuid: string,
     *         playerName: string|null,
     *         startedAt: string,
     *         endedAt: string,
     *         durationTicks: int,
     *         stats: list<array{category: string, stat: string, value: int}>
     *     }>
     * } $payload
     *
     * @return array{accepted: int, duplicates: int, storedStats: int}
     */
    public function ingest(array $payload): array
    {
        $serverId = $payload['serverId'];
        $world = $payload['world'];
        $sessions = $payload['sessions'];
        $receivedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');

        $keys = [];
        foreach ($sessions as $session) {
            foreach ($session['stats'] as $stat) {
                $keys[] = ['category' => $stat['category'], 'stat' => $stat['stat']];
            }
        }

        $this->pdo->beginTransaction();
        try {
            $sourceId = $this->statRepo->getOrCreateSource($serverId, $world);
            $keyIdMap = $this->statRepo->getOrCreateStatKeys($keys);

            $players = [];
            foreach ($sessions as $session) {
                $players[] = [
                    'uuid' => $session['playerUuid'],
                    'name' => $session['playerName'],
                    'collectedAt' => $session['endedAt'],
                ];
            }
            $this->playerRepo->upsertMany($players);

            $accepted = 0;
            $duplicates = 0;
            $storedStats = 0;
            $acceptedUuids = [];
            foreach ($sessions as $session) {
                $inserted = $this->sessionRepo->insertIfNew(
                    id: $session['sessionId'],
                    sourceId: $sourceId,
                    playerUuid: $session['playerUuid'],
                    startedAt: $session['startedAt'],
                    endedAt: $session['endedAt'],
                    durationTicks: $session['durationTicks'],
                    receivedAt: $receivedAt,
                );
                if (!$inserted) {
                    $duplicates++;
                    continue;
                }

                $accepted++;
                $acceptedUuids[] = $session['playerUuid'];
                $rows = [];
                foreach ($session['stats'] as $stat) {
                    $keyId = $keyIdMap[$stat['category'] . "\0" . $stat['stat']] ?? null;
                    if ($keyId === null) {
                        continue;
                    }
                    $rows[] = ['statKeyId' => $keyId, 'value' => $stat['value']];
                }
                $this->sessionRepo->insertStats($session['sessionId'], $rows);
                $storedStats += count($rows);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->logger->info('[MinecraftIngest] sessions stored', [
            'serverId' => $serverId,
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'storedStats' => $storedStats,
        ]);

        foreach ($acceptedUuids as $uuid) {
            $this->onFireService?->recordForMinecraftUuid($uuid, 'minecraft_session');
        }

        return [
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'storedStats' => $storedStats,
        ];
    }
}
