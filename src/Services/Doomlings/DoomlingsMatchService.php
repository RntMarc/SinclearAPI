<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Doomlings;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\ArcadeGameRepository;
use Sinclear\Api\Repository\ArcadeScoreRepository;
use Sinclear\Api\Repository\DoomlingsCardRepository;
use Sinclear\Api\Repository\DoomlingsMatchRepository;
use Sinclear\Api\Repository\DoomlingsTabletopRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Services\Centrifugo\DoomlingsEventPublisher;
use Sinclear\Api\Services\Doomlings\Engine\DoomlingsEngine;
use Sinclear\Api\Services\Doomlings\Engine\DoomlingsStateProjector;
use Sinclear\Api\Services\NotificationService;
use Sinclear\Api\Services\OnFireService;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Orchestrates online Doomlings matches (live via Centrifugo and async via Push notifications).
 */
final readonly class DoomlingsMatchService
{
    public const string GAME_SLUG = 'doomlings';

    public function __construct(
        private DoomlingsMatchRepository $matchRepo,
        private DoomlingsCardRepository $cardRepo,
        private DoomlingsTabletopRepository $tabletopRepo,
        private DoomlingsEngine $engine,
        private DoomlingsStateProjector $projector,
        private DoomlingsEventPublisher $publisher,
        private ArcadeGameRepository $arcadeGames,
        private ArcadeScoreRepository $arcadeScores,
        private NotificationService $notifications,
        private LoggerInterface $logger,
        private ?OnFireService $onFireService = null,
    ) {}

    /** @return array<string, mixed> */
    public function listMatches(AuthenticatedUser $user, string $filter, int $page, int $limit): array
    {
        if (!in_array($filter, ['mine', 'open', 'finished'], true)) {
            $filter = 'mine';
        }
        $res = $this->matchRepo->listMatchesForUser($user->id, $filter, $page, $limit);
        $total = $res['total'];

        return [
            'data' => array_values(array_map(
                fn(array $row): array => $this->formatMatchSummary($row, $user->id),
                $res['items'],
            )),
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => max(1, (int) ceil($total / max(1, $limit))),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function createLobby(AuthenticatedUser $user, array $body): array
    {
        $title = trim((string) ($body['title'] ?? ''));
        if ($title === '') {
            $title = 'Doomlings-Partie';
        }
        if (mb_strlen($title) > 120) {
            throw new InvalidArgumentException('title_too_long');
        }

        $mode = (string) ($body['mode'] ?? 'live');
        if (!in_array($mode, ['live', 'async'], true)) {
            throw new InvalidArgumentException('invalid_mode');
        }

        $tz = DateTimeValue::normalizeTimeZone(is_string($body['timezone'] ?? null) ? $body['timezone'] : null);
        $inviteIds = [];
        if (isset($body['inviteUserIds']) && is_array($body['inviteUserIds'])) {
            foreach ($body['inviteUserIds'] as $id) {
                if (is_string($id) && $id !== '' && $id !== $user->id) {
                    $inviteIds[] = $id;
                }
            }
        }
        $inviteIds = array_values(array_unique($inviteIds));
        if (count($inviteIds) > DoomlingsEngine::MAX_PLAYERS - 1) {
            throw new InvalidArgumentException('too_many_players');
        }

        $matchId = $this->matchRepo->createLobby($user->id, $title, $mode, $tz, $inviteIds);

        foreach ($inviteIds as $targetUid) {
            $this->sendNotification(
                $targetUid,
                'doomlings_invite',
                'Einladung zu Doomlings',
                "{$title}: Du wurdest zu einer Doomlings-Partie eingeladen.",
                ['doomlings_match' => $matchId],
                "doomlings_invite:{$matchId}:{$targetUid}",
            );
        }
        $this->publisher->notifyUsers($inviteIds, $matchId, 'lobby_invite', 1);

        return $this->getMatchDetail($user, $matchId);
    }

    /** @return array<string, mixed> */
    public function getMatchDetail(AuthenticatedUser $user, string $matchId): array
    {
        $row = $this->matchRepo->findById($matchId);
        if ($row === null) {
            throw new InvalidArgumentException('match_not_found');
        }

        $players = $this->matchRepo->listPlayers($matchId);
        $viewerSeat = null;
        $isParticipant = false;
        $usersById = [];
        foreach ($players as $p) {
            $uid = (string) ($p['userId'] ?? '');
            if ($uid !== '') {
                $usersById[$uid] = [
                    'username' => $p['username'] ?? $uid,
                    'displayName' => $p['displayName'] ?? $p['username'] ?? $uid,
                    'avatarUrl' => $p['avatarUrl'] ?? null,
                ];
            }
            if ($uid === $user->id && in_array((string) $p['status'], ['invited', 'joined'], true)) {
                $isParticipant = true;
                if ((string) $p['status'] === 'joined') {
                    $viewerSeat = (int) $p['seatIndex'];
                }
            }
        }

        if (!$isParticipant && !in_array((string) $row['status'], ['lobby', 'finished'], true) && !$user->isAdmin) {
            throw new InvalidArgumentException('forbidden');
        }

        $projectedState = null;
        if (is_string($row['stateJson'] ?? null) && $row['stateJson'] !== '') {
            $rawState = json_decode($row['stateJson'], true);
            if (is_array($rawState)) {
                $catalog = $this->cardRepo->mapByKey();
                $projectedState = $this->projector->projectForSeat($rawState, $viewerSeat, $catalog, $usersById);
            }
        }

        return [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'mode' => (string) $row['mode'],
            'status' => (string) $row['status'],
            'createdByUserId' => $row['createdByUserId'],
            'stateVersion' => (int) $row['stateVersion'],
            'currentEra' => (int) $row['currentEra'],
            'catastropheCount' => (int) $row['catastropheCount'],
            'phase' => (string) $row['phase'],
            'winnerUserId' => $row['winnerUserId'],
            'timezone' => (string) $row['timezone'],
            'startedAt' => $this->toIso($row['startedAt'] ?? null),
            'finishedAt' => $this->toIso($row['finishedAt'] ?? null),
            'createdAt' => $this->toIso($row['createdAt'] ?? null),
            'updatedAt' => $this->toIso($row['updatedAt'] ?? null),
            'players' => array_values(array_map($this->formatPlayerRow(...), $players)),
            'state' => $projectedState,
            'events' => $this->matchRepo->listRecentEvents($matchId, 1000),
        ];
    }

    /** @return array<string, mixed> */
    public function joinLobby(AuthenticatedUser $user, string $matchId): array
    {
        $row = $this->requireLobby($matchId);
        $players = $this->matchRepo->listPlayers($matchId);
        $joinedCount = count(array_filter($players, static fn(array $p): bool => (string) $p['status'] === 'joined'));
        $alreadyJoined = false;
        foreach ($players as $p) {
            if ((string) ($p['userId'] ?? '') === $user->id && (string) $p['status'] === 'joined') {
                $alreadyJoined = true;
            }
        }
        if (!$alreadyJoined && $joinedCount >= DoomlingsEngine::MAX_PLAYERS) {
            throw new InvalidArgumentException('lobby_full');
        }

        $this->matchRepo->upsertParticipantStatus($matchId, $user->id, 'joined');
        $this->publisher->publishMatchUpdated($matchId, (int) $row['stateVersion'], 'player_joined');

        return $this->getMatchDetail($user, $matchId);
    }

    public function declineLobby(AuthenticatedUser $user, string $matchId): void
    {
        $row = $this->requireLobby($matchId);
        $this->matchRepo->upsertParticipantStatus($matchId, $user->id, 'declined');
        $this->publisher->publishMatchUpdated($matchId, (int) $row['stateVersion'], 'player_declined');
    }

    public function leaveLobby(AuthenticatedUser $user, string $matchId): void
    {
        $row = $this->requireLobby($matchId);
        $this->matchRepo->upsertParticipantStatus($matchId, $user->id, 'left');
        $this->publisher->publishMatchUpdated($matchId, (int) $row['stateVersion'], 'player_left');
    }

    /**
     * @param list<string> $userIds
     * @return array<string, mixed>
     */
    public function inviteUsers(AuthenticatedUser $user, string $matchId, array $userIds): array
    {
        $row = $this->requireLobby($matchId);
        if ((string) ($row['createdByUserId'] ?? '') !== $user->id && !$user->isAdmin) {
            throw new InvalidArgumentException('forbidden');
        }

        $invited = [];
        foreach (array_unique($userIds) as $uid) {
            if ($uid === '' || $uid === $user->id) {
                continue;
            }
            $this->matchRepo->upsertParticipantStatus($matchId, $uid, 'invited');
            $invited[] = $uid;
            $this->sendNotification(
                $uid,
                'doomlings_invite',
                'Einladung zu Doomlings',
                "{$row['title']}: Du wurdest zu einer Doomlings-Partie eingeladen.",
                ['doomlings_match' => $matchId],
                "doomlings_invite:{$matchId}:{$uid}",
            );
        }
        $this->publisher->publishMatchUpdated($matchId, (int) $row['stateVersion'], 'players_invited');
        $this->publisher->notifyUsers($invited, $matchId, 'lobby_invite', (int) $row['stateVersion']);

        return $this->getMatchDetail($user, $matchId);
    }

    /** @return array<string, mixed> */
    public function startMatch(AuthenticatedUser $user, string $matchId): array
    {
        $row = $this->requireLobby($matchId);
        if ((string) ($row['createdByUserId'] ?? '') !== $user->id && !$user->isAdmin) {
            throw new InvalidArgumentException('forbidden');
        }

        $players = $this->matchRepo->listPlayers($matchId);
        $joinedUserIds = [];
        foreach ($players as $p) {
            if ((string) $p['status'] === 'joined' && is_string($p['userId']) && $p['userId'] !== '') {
                $joinedUserIds[] = $p['userId'];
            }
        }
        if (count($joinedUserIds) < DoomlingsEngine::MIN_PLAYERS) {
            throw new InvalidArgumentException('not_enough_players');
        }

        $catalog = $this->cardRepo->mapByKey();
        if ($catalog === []) {
            throw new InvalidArgumentException('card_pack_not_installed');
        }

        $init = $this->engine->createInitialState($joinedUserIds, $catalog);
        $this->matchRepo->startMatch($matchId, $joinedUserIds, $init['state'], $init['events']);

        $newVersion = (int) $row['stateVersion'] + 1;
        $this->publisher->publishMatchUpdated($matchId, $newVersion, 'match_started');
        $this->publisher->notifyUsers($joinedUserIds, $matchId, 'match_started', $newVersion);

        // Notify starting player if it's someone else (suppress push if already present in match)
        $firstUid = $joinedUserIds[0] ?? '';
        if ($firstUid !== '' && $firstUid !== $user->id) {
            $presentUserIds = $this->publisher->presentUserIds($matchId);
            $this->sendNotification(
                $firstUid,
                'doomlings_your_turn',
                'Du bist dran in Doomlings!',
                "{$row['title']} wurde gestartet – du beginnst.",
                ['doomlings_match' => $matchId],
                "doomlings_turn:{$matchId}:{$newVersion}:{$firstUid}",
                in_array($firstUid, $presentUserIds, true),
            );
        }

        return $this->getMatchDetail($user, $matchId);
    }

    /**
     * Applies a game action using Optimistic Locking, broadcasts via Centrifugo,
     * and dispatches async notifications / career scores when needed.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function applyAction(AuthenticatedUser $user, string $matchId, array $body): array
    {
        $row = $this->matchRepo->findById($matchId);
        if ($row === null) {
            throw new InvalidArgumentException('match_not_found');
        }
        if ((string) $row['status'] !== 'active') {
            throw new InvalidArgumentException('match_not_active');
        }

        $expectedVersion = isset($body['expectedVersion']) && is_numeric($body['expectedVersion'])
            ? (int) $body['expectedVersion']
            : (int) $row['stateVersion'];
        if ($expectedVersion !== (int) $row['stateVersion']) {
            throw new InvalidArgumentException('version_conflict');
        }

        $state = json_decode((string) ($row['stateJson'] ?? ''), true);
        if (!is_array($state)) {
            throw new InvalidArgumentException('corrupted_match_state');
        }

        $seatToUser = [];
        $actorSeat = null;
        foreach ($state['players'] as $p) {
            $s = (int) $p['seatIndex'];
            $uid = (string) ($p['userId'] ?? '');
            $seatToUser[$s] = $uid;
            if ($uid === $user->id) {
                $actorSeat = $s;
            }
        }
        if ($actorSeat === null) {
            throw new InvalidArgumentException('not_a_participant');
        }

        $prevWaitingSeat = $this->determineWaitingSeat($state);
        $catalog = $this->cardRepo->mapByKey();
        $result = $this->engine->applyAction($state, $actorSeat, $body, $catalog);
        $newState = $result['state'];
        $events = $result['events'];

        $nextWaitingSeat = $this->determineWaitingSeat($newState);
        $turnChanged = $nextWaitingSeat !== null && $nextWaitingSeat !== $prevWaitingSeat;

        $saved = $this->matchRepo->saveState(
            $matchId,
            $expectedVersion,
            $newState,
            $events,
            $seatToUser,
            $turnChanged,
        );
        if (!$saved) {
            throw new InvalidArgumentException('version_conflict');
        }

        $newVersion = $expectedVersion + 1;
        $isFinished = ($newState['phase'] ?? '') === 'finished';

        $this->publisher->publishMatchUpdated($matchId, $newVersion, $isFinished ? 'match_finished' : 'action_applied');
        $this->publisher->notifyUsers(array_values($seatToUser), $matchId, $isFinished ? 'match_finished' : 'action_applied', $newVersion);

        if ($isFinished) {
            $this->onMatchFinished($matchId, (string) $row['title'], $seatToUser, $newState);
        } elseif ($turnChanged && $nextWaitingSeat !== null) {
            $nextUid = $seatToUser[$nextWaitingSeat] ?? '';
            if ($nextUid !== '' && $nextUid !== $user->id) {
                $prompt = ($newState['phase'] ?? '') === 'play_when'
                    ? 'Du kannst jetzt eine Reaktion (Play When) spielen oder passen.'
                    : 'Du bist am Zug!';
                $presentUserIds = $this->publisher->presentUserIds($matchId);
                $this->sendNotification(
                    $nextUid,
                    'doomlings_your_turn',
                    'Du bist dran in Doomlings!',
                    "{$row['title']}: {$prompt}",
                    ['doomlings_match' => $matchId],
                    "doomlings_turn:{$matchId}:{$newVersion}:{$nextUid}",
                    in_array($nextUid, $presentUserIds, true),
                );
            }
        }

        return $this->getMatchDetail($user, $matchId);
    }

    public function deleteMatch(AuthenticatedUser $user, string $matchId): void
    {
        $row = $this->matchRepo->findById($matchId);
        if ($row === null) {
            throw new InvalidArgumentException('match_not_found');
        }
        if ((string) ($row['createdByUserId'] ?? '') !== $user->id && !$user->isAdmin) {
            throw new InvalidArgumentException('forbidden');
        }
        $this->matchRepo->deleteMatch($matchId);
        $this->publisher->publishMatchUpdated($matchId, (int) $row['stateVersion'] + 1, 'match_deleted');
    }

    /**
     * @param list<string> $seatToUser
     * @param array<string, mixed> $state
     */
    private function onMatchFinished(string $matchId, string $title, array $seatToUser, array $state): void
    {
        $game = $this->arcadeGames->findBySlug(self::GAME_SLUG);
        $scoresBySeat = [];
        foreach ((array) ($state['scores'] ?? []) as $sc) {
            $scoresBySeat[(int) $sc['seatIndex']] = $sc;
        }

        foreach ($seatToUser as $seat => $uid) {
            if ($uid === '') {
                continue;
            }
            $this->onFireService?->record($uid, 'doomlings_match_completed', $matchId);

            if ($game !== null) {
                try {
                    $stats = $this->tabletopRepo->userStats($uid, 'all');
                    $best = (int) ($stats['summary']['bestScore'] ?? ($scoresBySeat[$seat]['totalScore'] ?? 0));
                    $this->arcadeScores->replaceUserGameScore($uid, (string) $game['id'], $best);
                } catch (\Throwable $e) {
                    $this->logger->warning('[DOOMLINGS] ArcadeScore sync failed: {err}', ['err' => $e->getMessage()]);
                }
            }

            $pts = (int) ($scoresBySeat[$seat]['totalScore'] ?? 0);
            $won = !empty($scoresBySeat[$seat]['isWinner']);
            $body = $won
                ? "{$title}: Die Welt ist untergegangen – du hast mit {$pts} Punkten gewonnen!"
                : "{$title}: Die Welt ist untergegangen – du hast {$pts} Punkte erzielt.";

            $this->sendNotification(
                $uid,
                'doomlings_match_ended',
                'Doomlings-Partie beendet',
                $body,
                ['doomlings_match' => $matchId],
                "doomlings_ended:{$matchId}:{$uid}",
            );
        }
    }

    /** @return array<string, mixed> */
    private function requireLobby(string $matchId): array
    {
        $row = $this->matchRepo->findById($matchId);
        if ($row === null) {
            throw new InvalidArgumentException('match_not_found');
        }
        if ((string) $row['status'] !== 'lobby') {
            throw new InvalidArgumentException('match_already_started');
        }
        return $row;
    }

    /** @param array<string, mixed> $state */
    private function determineWaitingSeat(array $state): ?int
    {
        if (($state['phase'] ?? '') === 'finished') {
            return null;
        }
        if (($state['phase'] ?? '') === 'prompt' && is_array($state['pendingPrompt'] ?? null)) {
            return (int) $state['pendingPrompt']['seatIndex'];
        }
        if (($state['phase'] ?? '') === 'play_when' && is_array($state['playWhenWindow'] ?? null)) {
            $w = $state['playWhenWindow'];
            $entry = $w['queue'][(int) $w['currentIdx']] ?? null;
            return is_array($entry) ? (int) $entry['seat'] : null;
        }
        return (int) ($state['activePlayerSeat'] ?? 0);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatMatchSummary(array $row, string $viewerUserId): array
    {
        $players = array_values(array_map($this->formatPlayerRow(...), (array) ($row['players'] ?? [])));
        $myStatus = null;
        $mySeat = null;
        foreach ($players as $p) {
            if ($p['userId'] === $viewerUserId) {
                $myStatus = $p['status'];
                $mySeat = $p['seatIndex'];
            }
        }
        $isMyTurn = (string) $row['status'] === 'active'
            && $mySeat !== null
            && $row['activePlayerSeat'] !== null
            && (int) $row['activePlayerSeat'] === $mySeat;

        return [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'mode' => (string) $row['mode'],
            'status' => (string) $row['status'],
            'createdByUserId' => $row['createdByUserId'],
            'stateVersion' => (int) $row['stateVersion'],
            'currentEra' => (int) $row['currentEra'],
            'catastropheCount' => (int) $row['catastropheCount'],
            'phase' => (string) $row['phase'],
            'activePlayerSeat' => $row['activePlayerSeat'] !== null ? (int) $row['activePlayerSeat'] : null,
            'winnerUserId' => $row['winnerUserId'],
            'myStatus' => $myStatus,
            'isMyTurn' => $isMyTurn,
            'players' => $players,
            'startedAt' => $this->toIso($row['startedAt'] ?? null),
            'finishedAt' => $this->toIso($row['finishedAt'] ?? null),
            'createdAt' => $this->toIso($row['createdAt'] ?? null),
            'updatedAt' => $this->toIso($row['updatedAt'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private function formatPlayerRow(array $p): array
    {
        return [
            'seatIndex' => (int) $p['seatIndex'],
            'userId' => $p['userId'],
            'username' => (string) ($p['username'] ?? ''),
            'displayName' => (string) ($p['displayName'] ?? $p['username'] ?? ''),
            'avatarUrl' => $p['avatarUrl'] ?? null,
            'status' => (string) $p['status'],
            'genePool' => (int) ($p['genePool'] ?? 5),
            'finalScore' => (int) ($p['finalScore'] ?? 0),
            'placement' => $p['placement'] !== null ? (int) $p['placement'] : null,
            'isWinner' => (int) ($p['isWinner'] ?? 0) === 1,
            'traitCount' => (int) ($p['traitCount'] ?? 0),
        ];
    }

    /** @param array<string, string> $data */
    private function sendNotification(
        string $userId,
        string $type,
        string $title,
        string $body,
        array $data,
        string $dedupeKey,
        bool $suppressPush = false,
    ): void {
        try {
            $this->notifications->create($userId, $type, $title, $body, $data, true, $dedupeKey, $suppressPush);
        } catch (\Throwable $e) {
            $this->logger->warning('[DOOMLINGS] Notification {type} failed: {err}', [
                'type' => $type,
                'err' => $e->getMessage(),
            ]);
        }
    }

    private function toIso(mixed $dt): ?string
    {
        if (!is_string($dt) || $dt === '') {
            return null;
        }
        $ts = strtotime($dt . ' UTC');
        return $ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $ts) : $dt;
    }
}
