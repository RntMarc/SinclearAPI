<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Doomlings;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\ArcadeGameRepository;
use Sinclear\Api\Repository\ArcadeScoreRepository;
use Sinclear\Api\Repository\DoomlingsCardRepository;
use Sinclear\Api\Repository\DoomlingsTabletopRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\DoomlingsPolicy;
use Sinclear\Api\Services\Doomlings\Engine\DoomlingsScoreCalculator;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Services\OnFireService;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Handles the Tabletop Score Calculator, saved tabletop matches, and unified Career stats
 * (combining Online + Tabletop Doomlings matches, modeled after BowlingService).
 */
final readonly class DoomlingsTabletopService
{
    public function __construct(
        private DoomlingsTabletopRepository $repo,
        private DoomlingsCardRepository $cardRepo,
        private DoomlingsScoreCalculator $scorer,
        private DoomlingsPolicy $policy,
        private ArcadeGameRepository $arcadeGames,
        private ArcadeScoreRepository $arcadeScores,
        private NotificationService $notifications,
        private LoggerInterface $logger,
        private ?OnFireService $onFireService = null,
    ) {}

    /**
     * Stateless live score preview for the Tabletop Score Calculator UI.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function previewScores(array $body): array
    {
        $catalog = $this->cardRepo->mapByKey();
        $finalCat = is_string($body['finalCatastropheKey'] ?? null) && $body['finalCatastropheKey'] !== ''
            ? $body['finalCatastropheKey']
            : null;
        $rawPlayers = is_array($body['players'] ?? null) ? $body['players'] : [];
        if ($rawPlayers === []) {
            throw new InvalidArgumentException('players_required');
        }

        $evaluated = $this->evaluatePlayers($rawPlayers, $catalog, $finalCat);

        return [
            'finalCatastropheKey' => $finalCat,
            'players' => $evaluated,
        ];
    }

    /** @return array<string, mixed> */
    public function listMatches(array $query): array
    {
        $limit = min(50, max(1, (int) ($query['limit'] ?? 20)));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $userId = is_string($query['userId'] ?? null) && $query['userId'] !== '' ? $query['userId'] : null;

        $res = $this->repo->listMatches($limit, $offset, $userId);

        return [
            'data' => $res['items'],
            'meta' => [
                'limit' => $limit,
                'offset' => $offset,
                'total' => $res['total'],
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public function getMatch(string $matchId): ?array
    {
        return $this->repo->findById($matchId);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function createMatch(AuthenticatedUser $user, array $body): array
    {
        [$matchData, $players] = $this->validateAndPrepare($user, $body);
        $matchId = $this->repo->createMatch($matchData, $players);

        $this->afterTabletopSaved($user, $matchId, $matchData['title'], $players, []);

        return $this->repo->findById($matchId) ?? [];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function updateMatch(AuthenticatedUser $user, string $matchId, array $body): array
    {
        $existing = $this->repo->findById($matchId);
        if ($existing === null) {
            throw new InvalidArgumentException('match_not_found');
        }
        $existingUserIds = array_values(array_filter(array_map(
            static fn(array $p): string => (string) ($p['userId'] ?? ''),
            (array) ($existing['players'] ?? []),
        )));
        if (!$this->policy->canEditTabletopMatch($user, $existing['createdByUserId'] ?? null, $existingUserIds)) {
            throw new InvalidArgumentException('forbidden');
        }

        [$matchData, $players] = $this->validateAndPrepare($user, $body);
        $this->repo->updateMatch($matchId, $matchData, $players);

        $this->afterTabletopSaved($user, $matchId, $matchData['title'], $players, $existingUserIds);

        return $this->repo->findById($matchId) ?? [];
    }

    public function deleteMatch(AuthenticatedUser $user, string $matchId): void
    {
        $existing = $this->repo->findById($matchId);
        if ($existing === null) {
            throw new InvalidArgumentException('match_not_found');
        }
        if (!$this->policy->canDeleteTabletopMatch($user, $existing['createdByUserId'] ?? null)) {
            throw new InvalidArgumentException('forbidden');
        }
        $this->repo->deleteMatch($matchId);
    }

    /** @return list<array<string, mixed>> */
    public function leaderboard(array $query): array
    {
        $source = is_string($query['source'] ?? null) ? $query['source'] : 'all';
        $sort = is_string($query['sort'] ?? null) ? $query['sort'] : 'wins';
        return $this->repo->leaderboard($source, $sort);
    }

    /** @return array<string, mixed> */
    public function userStats(string $userId, array $query): array
    {
        $source = is_string($query['source'] ?? null) ? $query['source'] : 'all';
        return $this->repo->userStats($userId, $source);
    }

    /** @return array<string, mixed> */
    public function compare(string $userA, string $userB, array $query): array
    {
        if ($userA === '' || $userB === '' || $userA === $userB) {
            throw new InvalidArgumentException('invalid_compare_users');
        }
        $source = is_string($query['source'] ?? null) ? $query['source'] : 'all';
        return $this->repo->compare($userA, $userB, $source);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function validateAndPrepare(AuthenticatedUser $user, array $body): array
    {
        $title = trim((string) ($body['title'] ?? ''));
        if ($title === '') {
            $title = 'Doomlings-Tischrunde';
        }
        if (mb_strlen($title) > 120) {
            throw new InvalidArgumentException('title_too_long');
        }

        $playedDate = trim((string) ($body['playedDate'] ?? gmdate('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $playedDate)) {
            throw new InvalidArgumentException('invalid_played_date');
        }

        $tz = DateTimeValue::normalizeTimeZone(is_string($body['timezone'] ?? null) ? $body['timezone'] : null);
        $placeId = is_string($body['placeId'] ?? null) && trim($body['placeId']) !== '' ? trim($body['placeId']) : null;
        $locationName = is_string($body['locationName'] ?? null) && trim($body['locationName']) !== ''
            ? mb_substr(trim($body['locationName']), 0, 160)
            : null;
        $finalCat = is_string($body['finalCatastropheKey'] ?? null) && trim($body['finalCatastropheKey']) !== ''
            ? trim($body['finalCatastropheKey'])
            : null;
        $notes = is_string($body['notes'] ?? null) && trim($body['notes']) !== '' ? trim($body['notes']) : null;

        $rawPlayers = is_array($body['players'] ?? null) ? $body['players'] : [];
        if (count($rawPlayers) < 1 || count($rawPlayers) > 12) {
            throw new InvalidArgumentException('invalid_player_count');
        }

        $catalog = $this->cardRepo->mapByKey();
        $evaluated = $this->evaluatePlayers($rawPlayers, $catalog, $finalCat);

        return [[
            'createdByUserId' => $user->id,
            'title' => $title,
            'playedDate' => $playedDate,
            'timezone' => $tz,
            'placeId' => $placeId,
            'locationName' => $locationName,
            'finalCatastropheKey' => $finalCat,
            'notes' => $notes,
        ], $evaluated];
    }

    /**
     * Evaluates both `cards`-mode players (using official DoomlingsScoreCalculator)
     * and `quick`-mode players (direct score entry).
     *
     * @param list<mixed> $rawPlayers
     * @param array<string, array<string, mixed>> $catalog
     * @return list<array<string, mixed>>
     */
    private function evaluatePlayers(array $rawPlayers, array $catalog, ?string $finalCat): array
    {
        $cardModeInputs = [];
        $metaByIdx = [];

        foreach (array_values($rawPlayers) as $idx => $p) {
            if (!is_array($p)) {
                throw new InvalidArgumentException('invalid_player_entry');
            }
            $userId = is_string($p['userId'] ?? null) && trim($p['userId']) !== '' ? trim($p['userId']) : null;
            $guestName = is_string($p['guestName'] ?? null) && trim($p['guestName']) !== ''
                ? mb_substr(trim($p['guestName']), 0, 100)
                : null;
            if ($userId === null && $guestName === null) {
                throw new InvalidArgumentException('player_identity_required');
            }

            $entryMode = (string) ($p['entryMode'] ?? 'cards');
            if (!in_array($entryMode, ['cards', 'quick'], true)) {
                $entryMode = 'cards';
            }

            $cards = array_values(array_map('strval', (array) ($p['cards'] ?? [])));
            $genePool = max(1, min(8, (int) ($p['genePool'] ?? 5)));
            $handCount = max(0, (int) ($p['handCount'] ?? 0));

            $metaByIdx[$idx] = [
                'userId' => $userId,
                'guestName' => $userId === null ? $guestName : null,
                'entryMode' => $entryMode,
                'genePool' => $genePool,
                'handCount' => $handCount,
                'cards' => $cards,
                'quickFace' => (int) ($p['faceValueScore'] ?? 0),
                'quickBonus' => (int) ($p['bonusScore'] ?? 0),
                'quickCat' => (int) ($p['catastropheScore'] ?? 0),
                'quickTotal' => isset($p['totalScore']) ? (int) $p['totalScore'] : null,
            ];

            $cardModeInputs[] = [
                'seatIndex' => $idx,
                'traitKeys' => $cards,
                'genePool' => $genePool,
                'handCount' => $handCount,
                'faithColorMap' => is_array($p['faithColorMap'] ?? null) ? $p['faithColorMap'] : null,
                'sentienceColor' => is_string($p['sentienceColor'] ?? null) ? $p['sentienceColor'] : null,
                'viralColor' => is_string($p['viralColor'] ?? null) ? $p['viralColor'] : null,
                'deusExBonus' => (int) ($p['deusExBonus'] ?? 0),
            ];
        }

        $calculated = $this->scorer->scoreAll($cardModeInputs, $catalog, $finalCat);
        $out = [];
        foreach ($metaByIdx as $idx => $meta) {
            $calc = $calculated[$idx];
            if ($meta['entryMode'] === 'quick') {
                $face = $meta['quickFace'];
                $bonus = $meta['quickBonus'];
                $cat = $meta['quickCat'];
                $total = $meta['quickTotal'] ?? ($face + $bonus + $cat);
                $domColor = null;
                $breakdown = [];
            } else {
                $face = (int) $calc['faceValueScore'];
                $bonus = (int) $calc['bonusScore'];
                $cat = (int) $calc['catastropheScore'];
                $total = (int) $calc['totalScore'];
                $domColor = $calc['dominantColor'];
                $breakdown = $calc['breakdown'];
            }

            $out[] = [
                'seatIndex' => $idx,
                'userId' => $meta['userId'],
                'guestName' => $meta['guestName'],
                'entryMode' => $meta['entryMode'],
                'genePool' => $meta['genePool'],
                'handCount' => $meta['handCount'],
                'cards' => $meta['cards'],
                'faceValueScore' => $face,
                'bonusScore' => $bonus,
                'catastropheScore' => $cat,
                'totalScore' => $total,
                'dominantColor' => $domColor,
                'breakdown' => $breakdown,
                'placement' => 1,
                'isWinner' => false,
            ];
        }

        // Recompute placements across mixed cards/quick entries
        $scores = array_map(static fn(array $r): int => $r['totalScore'], $out);
        rsort($scores);
        $top = $scores[0] ?? 0;
        foreach ($out as &$r) {
            $rank = 1;
            foreach ($scores as $s) {
                if ($s > $r['totalScore']) {
                    $rank++;
                }
            }
            $r['placement'] = $rank;
            $r['isWinner'] = $out !== [] && $r['totalScore'] === $top;
        }
        unset($r);

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $players
     * @param list<string> $previouslyNotifiedUserIds
     */
    private function afterTabletopSaved(
        AuthenticatedUser $actor,
        string $matchId,
        string $title,
        array $players,
        array $previouslyNotifiedUserIds,
    ): void {
        $game = $this->arcadeGames->findBySlug(DoomlingsMatchService::GAME_SLUG);
        foreach ($players as $p) {
            $uid = (string) ($p['userId'] ?? '');
            if ($uid === '') {
                continue;
            }
            $this->onFireService?->record($uid, 'doomlings_match_completed', 'tabletop:' . $matchId);

            if ($game !== null) {
                try {
                    $stats = $this->repo->userStats($uid, 'all');
                    $this->arcadeScores->replaceUserGameScore($uid, (string) $game['id'], (int) ($stats['summary']['bestScore'] ?? 0));
                } catch (\Throwable $e) {
                    $this->logger->warning('[DOOMLINGS] Tabletop ArcadeScore sync failed: {err}', ['err' => $e->getMessage()]);
                }
            }

            if ($uid !== $actor->id && !in_array($uid, $previouslyNotifiedUserIds, true)) {
                try {
                    $this->notifications->create(
                        $uid,
                        'doomlings_tabletop_added',
                        'Neue Doomlings-Tischrunde eingetragen',
                        "{$title}: Du wurdest mit {$p['totalScore']} Punkten eingetragen.",
                        ['doomlings_tabletop' => $matchId],
                        true,
                        "doomlings_tabletop:{$matchId}:{$uid}",
                    );
                } catch (\Throwable $e) {
                    $this->logger->warning('[DOOMLINGS] Tabletop notification failed: {err}', ['err' => $e->getMessage()]);
                }
            }
        }
    }
}
