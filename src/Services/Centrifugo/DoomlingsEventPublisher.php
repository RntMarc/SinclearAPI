<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Centrifugo;

use Psr\Log\LoggerInterface;

/**
 * Publishes real-time Doomlings match updates to Centrifugo channels.
 *
 * Uses `doomlings:<matchId>` for match-level notifications (clients refresh their
 * anti-cheat projected state from the API so secret hands are NEVER broadcast over
 * shared channels) plus `user:<userId>` for lobby invitations and turn nudges.
 */
final readonly class DoomlingsEventPublisher
{
    public function __construct(
        private CentrifugoClientInterface $client,
        private LoggerInterface $logger,
    ) {}

    /** @param array<string, mixed> $meta */
    public function publishMatchUpdated(string $matchId, int $stateVersion, string $eventType, array $meta = []): void
    {
        $this->safePublish("doomlings:{$matchId}", [
            'type' => 'doomlings_match_updated',
            'matchId' => $matchId,
            'stateVersion' => $stateVersion,
            'eventType' => $eventType,
            'meta' => $meta,
        ]);
    }

    /** @param list<string> $userIds */
    public function notifyUsers(array $userIds, string $matchId, string $eventType, int $stateVersion = 1): void
    {
        foreach (array_unique($userIds) as $uid) {
            if ($uid === '') {
                continue;
            }
            $this->safePublish("user:{$uid}", [
                'type' => 'doomlings_match_updated',
                'matchId' => $matchId,
                'stateVersion' => $stateVersion,
                'eventType' => $eventType,
            ], skipHistory: true);
        }
    }

    /**
     * Returns user IDs currently subscribed to `doomlings:<matchId>`.
     *
     * Used to suppress redundant push notifications while a player is already
     * actively viewing the match screen (mirroring Chat presence behavior).
     *
     * @return list<string>
     */
    public function presentUserIds(string $matchId): array
    {
        try {
            return array_map('strval', array_keys($this->client->presence("doomlings:{$matchId}")));
        } catch (\Throwable $e) {
            $this->logger->warning('[CENTRIFUGO] presence failed for doomlings:{matchId}: {error}', [
                'matchId' => $matchId,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /** @param array<string, mixed> $data */
    private function safePublish(string $channel, array $data, bool $skipHistory = false): void
    {
        try {
            $this->client->publish($channel, $data, $skipHistory);
        } catch (\Throwable $e) {
            $this->logger->warning('[CENTRIFUGO] publish failed for {channel}: {error}', [
                'channel' => $channel,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
