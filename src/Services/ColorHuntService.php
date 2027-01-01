<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\ArcadeGameRepository;
use Sinclear\Api\Repository\ArcadeScoreRepository;
use Sinclear\Api\Repository\ColorHuntRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\ColorHuntPolicy;

final readonly class ColorHuntService
{
    public const string GAME_SLUG = 'color-hunt';
    public const int PHOTO_RETENTION_DAYS = 60;
    public const int MIN_ENTRIES_FOR_ON_FIRE = 3;

    private const array VALID_MODES = ['solo', 'private', 'open'];
    private const array VALID_COLOR_MODES = ['individual', 'shared'];
    private const array VALID_GRID_SIZES = [3, 4, 5];

    public function __construct(
        private ColorHuntRepository $repo,
        private ColorHuntColorAnalyzer $analyzer,
        private ColorHuntPolicy $policy,
        private ImageService $imageService,
        private UserRepository $users,
        private ArcadeGameRepository $arcadeGames,
        private ArcadeScoreRepository $arcadeScores,
        private NotificationService $notifications,
        private LoggerInterface $logger,
        private ?OnFireService $onFireService = null,
    ) {}

    /**
     * @return list<array{key: string, name: string, hex: string}>
     */
    public function getPalette(): array
    {
        return $this->analyzer->paletteForApi();
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{page: int, limit: int, total: int, totalPages: int}}
     */
    public function listRounds(AuthenticatedUser $user, string $filter, int $page, int $limit): array
    {
        if (!in_array($filter, ['mine', 'open', 'ended'], true)) {
            throw new InvalidArgumentException('invalid_filter');
        }

        $result = $this->repo->listRounds($user->id, $filter, $page, $limit);
        $rounds = $result['items'];
        $roundIds = array_map(static fn(array $r): string => (string) $r['id'], $rounds);
        $participantsMap = $this->repo->findParticipantsForRounds($roundIds);
        $slotsMap = $this->repo->findFilledSlotsForRounds($roundIds);

        $formatted = [];
        foreach ($rounds as $round) {
            $rid = (string) $round['id'];
            $formatted[] = $this->formatRoundSummary(
                $round,
                $participantsMap[$rid] ?? [],
                $slotsMap,
                $user->id,
            );
        }

        $total = $result['total'];

        return [
            'data' => $formatted,
            'meta' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => $limit > 0 ? (int) ceil($total / $limit) : 1,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createRound(AuthenticatedUser $user, array $input): array
    {
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        if ($title === '' || mb_strlen($title) > 100) {
            throw new InvalidArgumentException('invalid_title');
        }

        $mode = is_string($input['mode'] ?? null) ? $input['mode'] : 'private';
        if (!in_array($mode, self::VALID_MODES, true)) {
            throw new InvalidArgumentException('invalid_mode');
        }

        $colorMode = is_string($input['colorMode'] ?? null) ? $input['colorMode'] : 'individual';
        if ($mode === 'solo') {
            $colorMode = 'shared';
        }
        if (!in_array($colorMode, self::VALID_COLOR_MODES, true)) {
            throw new InvalidArgumentException('invalid_color_mode');
        }

        $gridSize = isset($input['gridSize']) && is_numeric($input['gridSize']) ? (int) $input['gridSize'] : 4;
        if (!in_array($gridSize, self::VALID_GRID_SIZES, true)) {
            throw new InvalidArgumentException('invalid_grid_size');
        }

        $timezone = $this->validateTimezone($input['timezone'] ?? 'UTC');

        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $endsAtUtc = null;
        $durationHours = $input['durationHours'] ?? null;
        if ($durationHours !== null) {
            if (!is_numeric($durationHours)) {
                throw new InvalidArgumentException('invalid_duration');
            }
            $hours = (int) $durationHours;
            if ($hours < 1 || $hours > 336) {
                throw new InvalidArgumentException('invalid_duration');
            }
            $endsAtUtc = $nowUtc->modify("+{$hours} hours");
        } elseif ($mode !== 'solo') {
            // Gruppen-Runden brauchen immer ein Zeitlimit (Default 24h)
            $endsAtUtc = $nowUtc->modify('+24 hours');
        }

        $sharedColorKey = null;
        if ($colorMode === 'shared') {
            $requested = is_string($input['sharedColorKey'] ?? null) ? trim($input['sharedColorKey']) : '';
            if ($requested !== '') {
                if (!$this->analyzer->isValidColorKey($requested)) {
                    throw new InvalidArgumentException('invalid_color_key');
                }
                $sharedColorKey = $requested;
            } else {
                $sharedColorKey = $this->analyzer->pickRandomColorKey();
            }
            $creatorColorKey = $sharedColorKey;
        } else {
            $creatorColorKey = $this->analyzer->pickRandomColorKey();
        }

        $usedColors = [$creatorColorKey];
        $invitedUsers = [];
        if ($mode !== 'solo' && isset($input['inviteUserIds']) && is_array($input['inviteUserIds'])) {
            $uniqueIds = [];
            foreach ($input['inviteUserIds'] as $rawId) {
                if (!is_string($rawId)) {
                    continue;
                }
                $uid = trim($rawId);
                if ($uid === '' || $uid === $user->id || isset($uniqueIds[$uid])) {
                    continue;
                }
                if ($this->users->findById($uid) === null) {
                    continue;
                }
                $uniqueIds[$uid] = true;
                $invColor = $colorMode === 'shared'
                    ? (string) $sharedColorKey
                    : $this->analyzer->pickRandomColorKey($usedColors);
                $usedColors[] = $invColor;
                $invitedUsers[] = ['userId' => $uid, 'colorKey' => $invColor];
            }
        }

        $roundId = $this->repo->createRound([
            'title' => $title,
            'creatorId' => $user->id,
            'mode' => $mode,
            'colorMode' => $colorMode,
            'sharedColorKey' => $sharedColorKey,
            'gridSize' => $gridSize,
            'startsAt' => $nowUtc->format('Y-m-d H:i:s.v'),
            'endsAt' => $endsAtUtc?->format('Y-m-d H:i:s.v'),
            'timezone' => $timezone,
            'creatorColorKey' => $creatorColorKey,
            'invitedUsers' => $invitedUsers,
        ]);

        foreach ($invitedUsers as $inv) {
            $this->sendInviteNotification($inv['userId'], $user, $roundId, $title);
        }

        return $this->getRoundDetail($user, $roundId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getRoundDetail(AuthenticatedUser $user, string $roundId): array
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }

        // Falls Zeitlimit abgelaufen ist, direkt sauber finalisieren
        if ($this->isRoundEffectivelyEnded($round) && (string) $round['status'] === 'active') {
            $this->finalizeRound($roundId);
            $round = $this->repo->findRoundById($roundId) ?? $round;
        }

        $participants = $this->repo->findParticipantsForRounds([$roundId])[$roundId] ?? [];
        $slotsMap = $this->repo->findFilledSlotsForRounds([$roundId]);

        $myParticipant = null;
        foreach ($participants as $p) {
            if ((string) $p['userId'] === $user->id) {
                $myParticipant = $p;
                break;
            }
        }

        $isParticipantOrInvited = $myParticipant !== null && in_array((string) $myParticipant['status'], ['joined', 'invited'], true);
        if (!$this->policy->canViewRound($user, (string) $round['mode'], (string) $round['creatorId'], $isParticipantOrInvited)) {
            throw new InvalidArgumentException('forbidden');
        }

        $myEntries = [];
        if ($myParticipant !== null && (string) $myParticipant['status'] === 'joined') {
            $myEntries = array_map(
                fn(array $e): array => $this->formatEntry($e),
                $this->repo->findEntriesByParticipant((string) $myParticipant['id']),
            );
        }

        $summary = $this->formatRoundSummary($round, $participants, $slotsMap, $user->id);
        $summary['myEntries'] = $myEntries;
        $summary['leaderboard'] = $this->formatLeaderboard($participants, $slotsMap, $user->id);

        return $summary;
    }

    /**
     * @return array<string, mixed>
     */
    public function joinRound(AuthenticatedUser $user, string $roundId): array
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if ($this->isRoundEffectivelyEnded($round)) {
            throw new InvalidArgumentException('round_ended');
        }

        $existing = $this->repo->findParticipant($roundId, $user->id);
        $mode = (string) $round['mode'];
        if ($mode === 'solo' && (string) $round['creatorId'] !== $user->id) {
            throw new InvalidArgumentException('forbidden');
        }
        if ($mode === 'private' && $existing === null && (string) $round['creatorId'] !== $user->id) {
            throw new InvalidArgumentException('not_invited');
        }

        $colorKey = $existing !== null
            ? (string) $existing['colorKey']
            : ((string) $round['colorMode'] === 'shared'
                ? (string) $round['sharedColorKey']
                : $this->analyzer->pickRandomColorKey($this->repo->findUsedColorKeys($roundId)));

        $this->repo->upsertParticipantJoined($roundId, $user->id, $colorKey);

        return $this->getRoundDetail($user, $roundId);
    }

    public function declineRound(AuthenticatedUser $user, string $roundId): void
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if (!$this->repo->declineInvite($roundId, $user->id)) {
            throw new InvalidArgumentException('not_invited');
        }
    }

    /**
     * @param list<string> $userIds
     * @return array<string, mixed>
     */
    public function inviteUsers(AuthenticatedUser $user, string $roundId, array $userIds): array
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if (!$this->policy->canManageRound($user, (string) $round['creatorId'])) {
            throw new InvalidArgumentException('forbidden');
        }
        if ((string) $round['mode'] === 'solo') {
            throw new InvalidArgumentException('solo_round_cannot_invite');
        }
        if ($this->isRoundEffectivelyEnded($round)) {
            throw new InvalidArgumentException('round_ended');
        }

        $usedColors = $this->repo->findUsedColorKeys($roundId);
        foreach ($userIds as $rawId) {
            $uid = trim($rawId);
            if ($uid === '' || $uid === $user->id || $this->users->findById($uid) === null) {
                continue;
            }
            $colorKey = (string) $round['colorMode'] === 'shared'
                ? (string) $round['sharedColorKey']
                : $this->analyzer->pickRandomColorKey($usedColors);
            if ($this->repo->inviteParticipant($roundId, $uid, $colorKey)) {
                $usedColors[] = $colorKey;
                $this->sendInviteNotification($uid, $user, $roundId, (string) $round['title']);
            }
        }

        return $this->getRoundDetail($user, $roundId);
    }

    /**
     * Erlaubt einem Teilnehmer 1× das Neu-Würfeln seiner Zielfarbe vor dem ersten Foto.
     *
     * @return array<string, mixed>
     */
    public function rerollColor(AuthenticatedUser $user, string $roundId): array
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if ($this->isRoundEffectivelyEnded($round)) {
            throw new InvalidArgumentException('round_ended');
        }
        if ((string) $round['colorMode'] !== 'individual') {
            throw new InvalidArgumentException('reroll_not_allowed');
        }

        $participant = $this->repo->findParticipant($roundId, $user->id);
        if ($participant === null || (string) $participant['status'] !== 'joined') {
            throw new InvalidArgumentException('not_a_participant');
        }
        if ((int) $participant['rerollUsed'] === 1) {
            throw new InvalidArgumentException('reroll_already_used');
        }
        if ((int) $participant['filledCount'] > 0) {
            throw new InvalidArgumentException('reroll_after_first_photo_forbidden');
        }

        $usedColors = $this->repo->findUsedColorKeys($roundId);
        $currentColor = (string) $participant['colorKey'];
        $excluded = array_values(array_unique([...$usedColors, $currentColor]));
        $newColor = $this->analyzer->pickRandomColorKey($excluded);
        if ($newColor === $currentColor) {
            $newColor = $this->analyzer->pickRandomColorKey([$currentColor]);
        }

        $this->repo->rerollParticipantColor((string) $participant['id'], $newColor);

        return $this->getRoundDetail($user, $roundId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function uploadSlotPhoto(
        AuthenticatedUser $user,
        string $roundId,
        int $slotIndex,
        array $input,
    ): array {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if ($this->isRoundEffectivelyEnded($round)) {
            throw new InvalidArgumentException('round_ended');
        }

        $gridSize = (int) $round['gridSize'];
        $maxSlots = $gridSize * $gridSize;
        if ($slotIndex < 0 || $slotIndex >= $maxSlots) {
            throw new InvalidArgumentException('invalid_slot_index');
        }

        $participant = $this->repo->findParticipant($roundId, $user->id);
        if ($participant === null || (string) $participant['status'] !== 'joined') {
            throw new InvalidArgumentException('not_a_participant');
        }

        $imageBase64 = is_string($input['image'] ?? null) ? $input['image'] : '';
        $meta = $this->imageService->validateWithMetadata(
            $imageBase64,
            ColorHuntColorAnalyzer::FULL_MAX_BYTES,
            ColorHuntColorAnalyzer::FULL_MAX_DIM,
            null,
            false,
        );

        $rawBytes = base64_decode($meta['image'], true);
        if ($rawBytes === false) {
            throw new InvalidArgumentException('invalid_image_encoding');
        }

        $timezone = $this->validateTimezone($input['timezone'] ?? (string) $round['timezone']);
        $capturedAtUtc = $this->parseInstant($input['capturedAt'] ?? null);

        $analysis = $this->analyzer->analyzeAndCreateThumbnail($rawBytes, (string) $participant['colorKey']);

        $entryId = $this->repo->upsertSlotEntryWithPhoto([
            'roundId' => $roundId,
            'participantId' => (string) $participant['id'],
            'userId' => $user->id,
            'slotIndex' => $slotIndex,
            'colorMatchPercent' => $analysis['colorMatchPercent'],
            'points' => $analysis['points'],
            'capturedAt' => $capturedAtUtc->format('Y-m-d H:i:s.v'),
            'timezone' => $timezone,
            'mimeType' => $meta['mimeType'],
            'width' => $meta['width'],
            'height' => $meta['height'],
            'sizeBytes' => $meta['sizeBytes'],
            'photoData' => $rawBytes,
            'thumbData' => $analysis['thumbBytes'],
            'thumbMime' => $analysis['thumbMime'],
        ]);

        $scoreBreakdown = $this->recalculateParticipantScore((string) $participant['id'], $gridSize);

        return [
            'entryId' => $entryId,
            'slotIndex' => $slotIndex,
            'colorMatchPercent' => $analysis['colorMatchPercent'],
            'points' => $analysis['points'],
            'lowMatchWarning' => $analysis['colorMatchPercent'] < ColorHuntColorAnalyzer::LOW_MATCH_THRESHOLD,
            'boardScore' => $scoreBreakdown,
        ];
    }

    /**
     * @return array{deleted: bool, boardScore: array<string, int>}
     */
    public function deleteSlotPhoto(AuthenticatedUser $user, string $roundId, int $slotIndex): array
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if ($this->isRoundEffectivelyEnded($round)) {
            throw new InvalidArgumentException('round_ended');
        }

        $participant = $this->repo->findParticipant($roundId, $user->id);
        if ($participant === null || (string) $participant['status'] !== 'joined') {
            throw new InvalidArgumentException('not_a_participant');
        }

        $deletedEntryId = $this->repo->deleteSlotEntry((string) $participant['id'], $slotIndex);
        if ($deletedEntryId === null) {
            throw new InvalidArgumentException('entry_not_found');
        }

        $this->repo->deleteModerationRequestsForEntries([$deletedEntryId]);
        $score = $this->recalculateParticipantScore((string) $participant['id'], (int) $round['gridSize']);

        return ['deleted' => true, 'boardScore' => $score];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPlayerBoard(AuthenticatedUser $user, string $roundId, string $targetUserId): array
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if ($this->isRoundEffectivelyEnded($round) && (string) $round['status'] === 'active') {
            $this->finalizeRound($roundId);
            $round = $this->repo->findRoundById($roundId) ?? $round;
        }

        $ended = $this->isRoundEffectivelyEnded($round);
        $myPart = $this->repo->findParticipant($roundId, $user->id);
        $isParticipant = $myPart !== null && in_array((string) $myPart['status'], ['joined', 'invited'], true);

        if (!$this->policy->canViewRound($user, (string) $round['mode'], (string) $round['creatorId'], $isParticipant)) {
            throw new InvalidArgumentException('forbidden');
        }
        if (!$user->isAdmin && $user->id !== $targetUserId && !$ended) {
            throw new InvalidArgumentException('round_still_active');
        }

        $targetPart = $this->repo->findParticipant($roundId, $targetUserId);
        if ($targetPart === null || (string) $targetPart['status'] !== 'joined') {
            throw new InvalidArgumentException('participant_not_found');
        }

        $entries = array_map(
            fn(array $e): array => $this->formatEntry($e),
            $this->repo->findEntriesByParticipant((string) $targetPart['id']),
        );

        return [
            'roundId' => $roundId,
            'gridSize' => (int) $round['gridSize'],
            'status' => (string) $round['status'],
            'photosPurgedAt' => $this->formatUtcNullable($round['photosPurgedAt'] ?? null),
            'player' => [
                'userId' => (string) $targetPart['userId'],
                'displayName' => (string) $targetPart['displayName'],
                'avatar' => $targetPart['avatar'] ?? null,
                'color' => $this->analyzer->getColorMeta((string) $targetPart['colorKey']),
                'totalPoints' => (int) $targetPart['totalPoints'],
                'filledCount' => (int) $targetPart['filledCount'],
            ],
            'entries' => $entries,
        ];
    }

    /**
     * Liefert das Foto (`full` oder `thumb`) eines Entries als Base64-Payload (analog Kennzeichensammler).
     *
     * @return array{entryId: string, mimeType: string, variant: string, image: string}
     */
    public function getEntryPhoto(AuthenticatedUser $user, string $entryId, string $variant = 'full'): array
    {
        $entry = $this->repo->findEntryById($entryId);
        if ($entry === null) {
            throw new InvalidArgumentException('entry_not_found');
        }

        $roundId = (string) $entry['roundId'];
        $roundEnded = (string) $entry['roundStatus'] === 'ended'
            || (isset($entry['roundEndsAt']) && is_string($entry['roundEndsAt']) && strtotime($entry['roundEndsAt'] . ' UTC') <= time());

        $myPart = $this->repo->findParticipant($roundId, $user->id);
        $isParticipant = $myPart !== null && in_array((string) $myPart['status'], ['joined', 'invited'], true);
        $canViewRound = $this->policy->canViewRound(
            $user,
            (string) $entry['roundMode'],
            (string) $entry['roundCreatorId'],
            $isParticipant,
        );

        if (!$this->policy->canViewEntryPhoto($user, (string) $entry['userId'], $roundEnded, $canViewRound)) {
            if ($canViewRound && !$roundEnded) {
                throw new InvalidArgumentException('round_still_active');
            }
            throw new InvalidArgumentException('forbidden');
        }

        if (($entry['photosPurgedAt'] ?? null) !== null) {
            throw new InvalidArgumentException('photos_purged');
        }

        $normalizedVariant = $variant === 'thumb' ? 'thumb' : 'full';
        $photo = $this->repo->findEntryPhoto($entryId, $normalizedVariant);
        if ($photo === null) {
            throw new InvalidArgumentException('photos_purged');
        }

        return [
            'entryId' => $entryId,
            'mimeType' => $photo['mimeType'],
            'variant' => $normalizedVariant,
            'image' => base64_encode($photo['data']),
        ];
    }

    /**
     * Beendet eine Runde manuell (Solo oder durch Ersteller/Admin).
     *
     * @return array<string, mixed>
     */
    public function finishRound(AuthenticatedUser $user, string $roundId): array
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if (!$this->policy->canManageRound($user, (string) $round['creatorId'])) {
            throw new InvalidArgumentException('forbidden');
        }

        $this->finalizeRound($roundId);

        return $this->getRoundDetail($user, $roundId);
    }

    public function deleteRound(AuthenticatedUser $user, string $roundId): void
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            throw new InvalidArgumentException('round_not_found');
        }
        if (!$this->policy->canManageRound($user, (string) $round['creatorId'])) {
            throw new InvalidArgumentException('forbidden');
        }

        $participants = $this->repo->findParticipantsForRounds([$roundId])[$roundId] ?? [];
        $deletedEntryIds = $this->repo->deleteRound($roundId);
        $this->repo->deleteModerationRequestsForEntries($deletedEntryIds);

        foreach ($participants as $p) {
            if ((string) $p['status'] === 'joined') {
                $this->syncArcadeScore((string) $p['userId']);
            }
        }
    }

    /**
     * Admin-Löschung eines einzelnen gemeldeten Fotos (für ModerationDeletionService).
     */
    public function deleteEntryAsAdmin(string $entryId): bool
    {
        $entry = $this->repo->findEntryById($entryId);
        if ($entry === null) {
            return false;
        }

        $deleted = $this->repo->deleteEntryById($entryId);
        if ($deleted) {
            $this->repo->deleteModerationRequestsForEntries([$entryId]);
            $this->recalculateParticipantScore((string) $entry['participantId'], (int) $entry['gridSize']);
            $this->syncArcadeScore((string) $entry['userId']);
        }

        return $deleted;
    }

    /**
     * Finalisiert eine Runde (Status -> ended, ArcadeScore-Sync, On-Fire, Push-Notifications).
     */
    public function finalizeRound(string $roundId): bool
    {
        $round = $this->repo->findRoundById($roundId);
        if ($round === null) {
            return false;
        }

        if (!$this->repo->markRoundEnded($roundId)) {
            return false;
        }

        $participants = $this->repo->findParticipantsForRounds([$roundId])[$roundId] ?? [];
        $joined = array_values(array_filter(
            $participants,
            static fn(array $p): bool => (string) $p['status'] === 'joined',
        ));

        foreach ($joined as $p) {
            $uid = (string) $p['userId'];
            $this->syncArcadeScore($uid);

            if ((int) $p['filledCount'] >= self::MIN_ENTRIES_FOR_ON_FIRE) {
                $this->onFireService?->record($uid, 'color_hunt_round_completed', $roundId);
            }

            if ((string) $round['mode'] !== 'solo') {
                $this->sendEndedNotification($uid, $roundId, (string) $round['title']);
            }
        }

        return true;
    }

    /**
     * Cron-Helfer: Finalisiert alle abgelaufenen aktiven Runden.
     */
    public function finalizeExpiredRounds(): int
    {
        $expired = $this->repo->findExpiredActiveRounds();
        $count = 0;
        foreach ($expired as $round) {
            if ($this->finalizeRound((string) $round['id'])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Cron-Helfer: Löscht Fotos von Runden, die länger als 60 Tage beendet sind.
     *
     * @return array{roundsPurged: int, photosDeleted: int}
     */
    public function purgeExpiredPhotos(): array
    {
        return $this->repo->purgeExpiredRoundPhotos(self::PHOTO_RETENTION_DAYS);
    }

    public function syncArcadeScore(string $userId): void
    {
        $game = $this->arcadeGames->findBySlug(self::GAME_SLUG);
        if ($game === null) {
            return;
        }
        $total = $this->repo->sumCompletedPointsForUser($userId);
        $this->arcadeScores->replaceUserGameScore($userId, (string) $game['id'], $total);
    }

    /**
     * @return array{slotSum: int, completedLines: int, lineBonus: int, fullBoardBonus: int, totalPoints: int}
     */
    private function recalculateParticipantScore(string $participantId, int $gridSize): array
    {
        $entries = $this->repo->findEntriesByParticipant($participantId);
        $slotMap = [];
        foreach ($entries as $e) {
            $slotMap[(int) $e['slotIndex']] = (int) $e['points'];
        }
        $score = ColorHuntColorAnalyzer::calculateBoardScore($gridSize, $slotMap);
        $filledCount = count($slotMap);
        $isComplete = $filledCount === ($gridSize * $gridSize);
        $this->repo->updateParticipantScore($participantId, $score['totalPoints'], $filledCount, $isComplete);

        return $score;
    }

    /**
     * @param array<string, mixed> $round
     * @param list<array<string, mixed>> $participants
     * @param array<string, list<int>> $slotsMap
     * @return array<string, mixed>
     */
    private function formatRoundSummary(
        array $round,
        array $participants,
        array $slotsMap,
        string $currentUserId,
    ): array {
        $tz = (string) $round['timezone'];
        $ended = $this->isRoundEffectivelyEnded($round);
        $myParticipant = null;
        $joinedCount = 0;

        foreach ($participants as $p) {
            if ((string) $p['status'] === 'joined') {
                $joinedCount++;
            }
            if ((string) $p['userId'] === $currentUserId) {
                $myParticipant = $p;
            }
        }

        $previewPlayers = [];
        foreach ($participants as $p) {
            if ((string) $p['status'] !== 'joined') {
                continue;
            }
            $pid = (string) $p['id'];
            $previewPlayers[] = [
                'userId' => (string) $p['userId'],
                'displayName' => (string) $p['displayName'],
                'avatar' => $p['avatar'] ?? null,
                'color' => $this->analyzer->getColorMeta((string) $p['colorKey']),
                'totalPoints' => (int) $p['totalPoints'],
                'filledCount' => (int) $p['filledCount'],
                'filledSlots' => $slotsMap[$pid] ?? [],
            ];
        }

        $photosDeleteAt = null;
        if ($ended && ($round['photosPurgedAt'] ?? null) === null) {
            $baseEnd = $round['endedAt'] ?? $round['endsAt'] ?? null;
            if (is_string($baseEnd) && $baseEnd !== '') {
                $dt = new DateTimeImmutable($baseEnd, new DateTimeZone('UTC'));
                $photosDeleteAt = $dt->modify('+' . self::PHOTO_RETENTION_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
            }
        }

        return [
            'id' => (string) $round['id'],
            'title' => (string) $round['title'],
            'creatorId' => (string) $round['creatorId'],
            'creatorDisplayName' => (string) ($round['creatorDisplayName'] ?? ''),
            'mode' => (string) $round['mode'],
            'colorMode' => (string) $round['colorMode'],
            'sharedColor' => is_string($round['sharedColorKey'] ?? null) && $round['sharedColorKey'] !== ''
                ? $this->analyzer->getColorMeta((string) $round['sharedColorKey'])
                : null,
            'gridSize' => (int) $round['gridSize'],
            'status' => $ended ? 'ended' : (string) $round['status'],
            'startsAt' => $this->formatInstantInZone((string) $round['startsAt'], $tz),
            'endsAt' => is_string($round['endsAt'] ?? null) && $round['endsAt'] !== ''
                ? $this->formatInstantInZone((string) $round['endsAt'], $tz)
                : null,
            'endedAt' => $this->formatUtcNullable($round['endedAt'] ?? null),
            'timezone' => $tz,
            'photosPurgedAt' => $this->formatUtcNullable($round['photosPurgedAt'] ?? null),
            'photosDeleteAt' => $photosDeleteAt,
            'joinedCount' => $joinedCount,
            'myStatus' => $myParticipant !== null ? (string) $myParticipant['status'] : null,
            'myColor' => $myParticipant !== null
                ? $this->analyzer->getColorMeta((string) $myParticipant['colorKey'])
                : null,
            'myRerollUsed' => $myParticipant !== null && (int) $myParticipant['rerollUsed'] === 1,
            'myPoints' => $myParticipant !== null ? (int) $myParticipant['totalPoints'] : 0,
            'myFilledCount' => $myParticipant !== null ? (int) $myParticipant['filledCount'] : 0,
            'myFilledSlots' => $myParticipant !== null ? ($slotsMap[(string) $myParticipant['id']] ?? []) : [],
            'playersPreview' => array_slice($previewPlayers, 0, 5),
            'createdAt' => $this->formatUtcNullable($round['createdAt'] ?? null),
        ];
    }

    /**
     * @param list<array<string, mixed>> $participants
     * @param array<string, list<int>> $slotsMap
     * @return list<array<string, mixed>>
     */
    private function formatLeaderboard(array $participants, array $slotsMap, string $currentUserId): array
    {
        $board = [];
        $rank = 0;
        foreach ($participants as $p) {
            if ((string) $p['status'] !== 'joined') {
                continue;
            }
            $rank++;
            $pid = (string) $p['id'];
            $board[] = [
                'rank' => $rank,
                'userId' => (string) $p['userId'],
                'displayName' => (string) $p['displayName'],
                'avatar' => $p['avatar'] ?? null,
                'isMe' => (string) $p['userId'] === $currentUserId,
                'color' => $this->analyzer->getColorMeta((string) $p['colorKey']),
                'totalPoints' => (int) $p['totalPoints'],
                'filledCount' => (int) $p['filledCount'],
                'filledSlots' => $slotsMap[$pid] ?? [],
            ];
        }

        return $board;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function formatEntry(array $entry): array
    {
        $tz = (string) $entry['timezone'];

        return [
            'id' => (string) $entry['id'],
            'slotIndex' => (int) $entry['slotIndex'],
            'colorMatchPercent' => (int) $entry['colorMatchPercent'],
            'points' => (int) $entry['points'],
            'capturedAt' => $this->formatInstantInZone((string) $entry['capturedAt'], $tz),
            'timezone' => $tz,
            'hasPhoto' => (bool) ($entry['hasPhoto'] ?? true),
        ];
    }

    /** @param array<string, mixed> $round */
    private function isRoundEffectivelyEnded(array $round): bool
    {
        if ((string) $round['status'] === 'ended') {
            return true;
        }
        $endsAt = $round['endsAt'] ?? null;
        if (!is_string($endsAt) || $endsAt === '') {
            return false;
        }
        $endDt = new DateTimeImmutable($endsAt, new DateTimeZone('UTC'));

        return $endDt <= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function validateTimezone(mixed $raw): string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return 'UTC';
        }
        $tz = trim($raw);
        try {
            new DateTimeZone($tz);
        } catch (\Throwable) {
            throw new InvalidArgumentException('invalid_timezone');
        }

        return $tz;
    }

    private function parseInstant(mixed $raw): DateTimeImmutable
    {
        if (!is_string($raw) || trim($raw) === '') {
            return new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
        try {
            $dt = new DateTimeImmutable($raw);

            return $dt->setTimezone(new DateTimeZone('UTC'));
        } catch (\Throwable) {
            throw new InvalidArgumentException('invalid_timestamp');
        }
    }

    private function formatInstantInZone(string $utcMysql, string $timezone): string
    {
        try {
            $dt = new DateTimeImmutable($utcMysql, new DateTimeZone('UTC'));
            $tz = new DateTimeZone($timezone);

            return $dt->setTimezone($tz)->format('Y-m-d\TH:i:sP');
        } catch (\Throwable) {
            return $utcMysql;
        }
    }

    private function formatUtcNullable(mixed $utcMysql): ?string
    {
        if (!is_string($utcMysql) || $utcMysql === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($utcMysql, new DateTimeZone('UTC'));

            return $dt->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return $utcMysql;
        }
    }

    private function sendInviteNotification(
        string $recipientId,
        AuthenticatedUser $actor,
        string $roundId,
        string $roundTitle,
    ): void {
        try {
            $actorRow = $this->users->findById($actor->id);
            $actorName = is_string($actorRow['displayName'] ?? null) ? $actorRow['displayName'] : 'Jemand';
            $this->notifications->create(
                userId: $recipientId,
                type: 'color_hunt_invite',
                title: 'Einladung zu Color Hunt',
                body: "{$actorName} hat dich zu „{$roundTitle}“ eingeladen.",
                data: [
                    ['relation' => 'actor', 'object' => 'User', 'identifier' => $actor->id],
                    ['relation' => 'color_hunt_round', 'object' => 'ColorHuntRound', 'identifier' => $roundId],
                ],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('ColorHunt invite notification failed: ' . $e->getMessage());
        }
    }

    private function sendEndedNotification(string $recipientId, string $roundId, string $roundTitle): void
    {
        try {
            $this->notifications->create(
                userId: $recipientId,
                type: 'color_hunt_ended',
                title: 'Color Hunt beendet',
                body: "„{$roundTitle}“ ist beendet — alle Boards sind jetzt freigeschaltet!",
                data: [
                    ['relation' => 'color_hunt_round', 'object' => 'ColorHuntRound', 'identifier' => $roundId],
                ],
            );
        } catch (\Throwable $e) {
            $this->logger->warning('ColorHunt ended notification failed: ' . $e->getMessage());
        }
    }
}
