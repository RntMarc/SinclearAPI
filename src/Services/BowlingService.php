<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use InvalidArgumentException;
use Sinclear\Api\Repository\BowlingRepository;
use Sinclear\Api\Repository\DiscoverPlaceRepository;
use Sinclear\Api\Repository\UserRepository;
use Sinclear\Api\Security\Auth\AuthenticatedUser;
use Sinclear\Api\Security\Policy\BowlingPolicy;
use Sinclear\Api\Services\Bowling\BowlingScoreCalculator;
use Sinclear\Api\Support\DateTimeValue;

final readonly class BowlingService
{
    public const array VALID_MODES = ['standard', 'disco', 'handicap', 'team'];
    public const array VALID_SORTS = ['date_desc', 'date_asc', 'high_score', 'rounds'];
    public const array VALID_LEADERBOARD_SORTS = [
        'avg',
        'best',
        'total_pins',
        'rounds',
        'strikes',
        'strike_rate',
        'spare_rate',
        'wins',
    ];

    private const int MAX_ROUNDS = 20;
    private const int MAX_PLAYERS_PER_ROUND = 12;
    private const int MAX_PHOTO_BYTES = 5 * 1024 * 1024;
    private const int MAX_GUEST_NAME_LENGTH = 80;
    private const int MAX_LOCATION_NAME_LENGTH = 191;

    public function __construct(
        private BowlingRepository $repository,
        private BowlingScoreCalculator $calculator,
        private BowlingPolicy $policy,
        private UserRepository $users,
        private DiscoverPlaceRepository $places,
        private ?MediaService $mediaService = null,
        private ?NotificationService $notificationService = null,
    ) {}

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function listMatches(array $filters): array
    {
        $normalized = $this->normalizeQueryFilters($filters);
        $sort = isset($filters['sort']) && is_string($filters['sort']) ? $filters['sort'] : 'date_desc';
        if (!in_array($sort, self::VALID_SORTS, true)) {
            $sort = 'date_desc';
        }

        return $this->repository->listMatches([
            ...$normalized,
            'sort' => $sort,
            'limit' => isset($filters['limit']) && is_numeric($filters['limit']) ? (int) $filters['limit'] : 30,
            'offset' => isset($filters['offset']) && is_numeric($filters['offset']) ? (int) $filters['offset'] : 0,
        ]);
    }

    /** @return array<string, mixed>|null */
    public function getMatch(string $matchId): ?array
    {
        return $this->repository->findMatchById($matchId);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createMatch(AuthenticatedUser $actor, array $payload): array
    {
        $normalized = $this->validateMatchPayload($payload, isUpdate: false);
        $matchId = $this->repository->createMatch([
            'createdByUserId' => $actor->id,
            ...$normalized,
        ]);

        $match = $this->repository->findMatchById($matchId);
        if ($match === null) {
            throw new \RuntimeException('Failed to load created bowling match');
        }

        $participantIds = $this->extractParticipantIds($normalized['rounds']);
        $this->notifyAddedParticipants($actor, $match, $participantIds);

        return $match;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateMatch(AuthenticatedUser $actor, string $matchId, array $payload): array
    {
        $header = $this->repository->findMatchHeader($matchId);
        if ($header === null) {
            throw new InvalidArgumentException('match_not_found');
        }

        $existingParticipants = $this->repository->findParticipantUserIds($matchId);
        $creatorId = $header['createdByUserId'] !== null ? (string) $header['createdByUserId'] : null;
        if (!$this->policy->canEdit($actor, $creatorId, $existingParticipants)) {
            throw new InvalidArgumentException('forbidden');
        }

        $normalized = $this->validateMatchPayload($payload, isUpdate: true);
        $this->repository->updateMatch($matchId, $normalized);

        $match = $this->repository->findMatchById($matchId);
        if ($match === null) {
            throw new \RuntimeException('Failed to load updated bowling match');
        }

        $newParticipants = array_values(array_diff(
            $this->extractParticipantIds($normalized['rounds']),
            $existingParticipants,
        ));
        if ($newParticipants !== []) {
            $this->notifyAddedParticipants($actor, $match, $newParticipants);
        }

        return $match;
    }

    public function deleteMatch(AuthenticatedUser $actor, string $matchId): void
    {
        $header = $this->repository->findMatchHeader($matchId);
        if ($header === null) {
            throw new InvalidArgumentException('match_not_found');
        }

        $creatorId = $header['createdByUserId'] !== null ? (string) $header['createdByUserId'] : null;
        if (!$this->policy->canDelete($actor, $creatorId)) {
            throw new InvalidArgumentException('forbidden');
        }

        $this->repository->deleteMatch($matchId);
    }

    /**
     * Liefert das Belegfoto als Base64 (optional als Low-Data-Thumbnail).
     *
     * @return array{image: string, mime: string, isThumbnail: bool}|null
     */
    public function getMatchPhoto(string $matchId, bool $lowData): ?array
    {
        $photo = $this->repository->findPhotoByMatchId($matchId);
        if ($photo === null) {
            return null;
        }

        if ($lowData && $this->mediaService !== null) {
            $thumb = $this->mediaService->thumbnail($photo['photoBase64'], persistFull: true);
            if ($thumb !== null) {
                return [
                    'image' => $thumb['thumbnail'],
                    'mime' => $thumb['mime'],
                    'isThumbnail' => true,
                ];
            }
        }

        return [
            'image' => $photo['photoBase64'],
            'mime' => $photo['photoMime'],
            'isThumbnail' => false,
        ];
    }

    /**
     * Community-Rangliste (ausschließlich Beyond-Nutzer, keine Gäste).
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, minRounds: int, sort: string}
     */
    public function leaderboard(array $filters): array
    {
        $normalized = $this->normalizeQueryFilters($filters);
        $minRounds = isset($filters['minRounds']) && is_numeric($filters['minRounds'])
            ? max(1, min(100, (int) $filters['minRounds']))
            : 1;
        $sort = isset($filters['sort']) && is_string($filters['sort']) ? $filters['sort'] : 'avg';
        if (!in_array($sort, self::VALID_LEADERBOARD_SORTS, true)) {
            $sort = 'avg';
        }

        $rows = $this->repository->fetchMatchEntriesForAnalytics([
            'mode' => $normalized['mode'],
            'placeId' => $normalized['placeId'],
            'from' => $normalized['from'],
            'to' => $normalized['to'],
        ]);

        // Siege pro Runde bestimmen (alle Teilnehmer der Runde inkl. Gäste vergleichen? Nur Beyond-Siege oder Runden-Siege — hier Runden-Siege mit >= 2 Teilnehmern)
        $roundMax = [];
        $roundCount = [];
        foreach ($rows as $row) {
            $rId = (string) $row['roundId'];
            $score = (int) $row['totalScore'];
            $roundCount[$rId] = ($roundCount[$rId] ?? 0) + 1;
            if (!isset($roundMax[$rId]) || $score > $roundMax[$rId]) {
                $roundMax[$rId] = $score;
            }
        }

        $agg = [];
        foreach ($rows as $row) {
            $userId = $row['userId'];
            if ($userId === null) {
                continue; // Gäste werden in der Rangliste ausgeschlossen
            }
            $userId = (string) $userId;
            if (!isset($agg[$userId])) {
                $agg[$userId] = [
                    'userId' => $userId,
                    'displayName' => (string) ($row['displayName'] ?? 'Spieler'),
                    'avatarUrl' => $row['avatarUrl'] !== null ? (string) $row['avatarUrl'] : null,
                    'rounds' => 0,
                    'matches' => [],
                    'totalPins' => 0,
                    'bestScore' => 0,
                    'worstScore' => 300,
                    'wins' => 0,
                    'frameRounds' => 0,
                    'strikes' => 0,
                    'spares' => 0,
                    'fouls' => 0,
                    'gutters' => 0,
                    'splits' => 0,
                ];
            }

            $score = (int) $row['totalScore'];
            $rId = (string) $row['roundId'];
            $agg[$userId]['rounds']++;
            $agg[$userId]['matches'][(string) $row['matchId']] = true;
            $agg[$userId]['totalPins'] += $score;
            if ($score > $agg[$userId]['bestScore']) {
                $agg[$userId]['bestScore'] = $score;
            }
            if ($score < $agg[$userId]['worstScore']) {
                $agg[$userId]['worstScore'] = $score;
            }
            if (($roundCount[$rId] ?? 0) >= 2 && $score === ($roundMax[$rId] ?? -1)) {
                $agg[$userId]['wins']++;
            }

            if ($row['entryMode'] === 'frames') {
                $agg[$userId]['frameRounds']++;
                $agg[$userId]['strikes'] += (int) ($row['strikes'] ?? 0);
                $agg[$userId]['spares'] += (int) ($row['spares'] ?? 0);
                $agg[$userId]['fouls'] += (int) ($row['fouls'] ?? 0);
                $agg[$userId]['gutters'] += (int) ($row['gutters'] ?? 0);
                $agg[$userId]['splits'] += (int) ($row['splits'] ?? 0);
            }
        }

        $items = [];
        foreach ($agg as $entry) {
            if ($entry['rounds'] < $minRounds) {
                continue;
            }
            $totalFrames = $entry['frameRounds'] * 10;
            $items[] = [
                'userId' => $entry['userId'],
                'displayName' => $entry['displayName'],
                'avatarUrl' => $entry['avatarUrl'],
                'rounds' => $entry['rounds'],
                'matches' => count($entry['matches']),
                'totalPins' => $entry['totalPins'],
                'averageScore' => round($entry['totalPins'] / $entry['rounds'], 2),
                'bestScore' => $entry['bestScore'],
                'worstScore' => $entry['worstScore'],
                'wins' => $entry['wins'],
                'frameRounds' => $entry['frameRounds'],
                'strikes' => $entry['strikes'],
                'spares' => $entry['spares'],
                'fouls' => $entry['fouls'],
                'gutters' => $entry['gutters'],
                'splits' => $entry['splits'],
                'strikeRate' => $totalFrames > 0 ? round($entry['strikes'] / $totalFrames, 4) : null,
                'spareRate' => $totalFrames > 0 ? round($entry['spares'] / $totalFrames, 4) : null,
            ];
        }

        usort($items, static function (array $a, array $b) use ($sort): int {
            $valA = match ($sort) {
                'best' => (float) $a['bestScore'],
                'total_pins' => (float) $a['totalPins'],
                'rounds' => (float) $a['rounds'],
                'strikes' => (float) $a['strikes'],
                'strike_rate' => (float) ($a['strikeRate'] ?? -1.0),
                'spare_rate' => (float) ($a['spareRate'] ?? -1.0),
                'wins' => (float) $a['wins'],
                default => (float) $a['averageScore'],
            };
            $valB = match ($sort) {
                'best' => (float) $b['bestScore'],
                'total_pins' => (float) $b['totalPins'],
                'rounds' => (float) $b['rounds'],
                'strikes' => (float) $b['strikes'],
                'strike_rate' => (float) ($b['strikeRate'] ?? -1.0),
                'spare_rate' => (float) ($b['spareRate'] ?? -1.0),
                'wins' => (float) $b['wins'],
                default => (float) $b['averageScore'],
            };
            if (($valB <=> $valA) !== 0) {
                return $valB <=> $valA;
            }
            return $b['averageScore'] <=> $a['averageScore'];
        });

        return [
            'items' => $items,
            'minRounds' => $minRounds,
            'sort' => $sort,
        ];
    }

    /**
     * Einzel-Statistiken für einen Beyond-Nutzer inkl. History für Diagramme & lokale Achievements.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getUserStats(string $userId, array $filters): array
    {
        $user = $this->users->findById($userId);
        if ($user === null) {
            throw new InvalidArgumentException('user_not_found');
        }

        $normalized = $this->normalizeQueryFilters($filters);
        $rows = $this->repository->fetchMatchEntriesForAnalytics([
            'mode' => $normalized['mode'],
            'placeId' => $normalized['placeId'],
            'from' => $normalized['from'],
            'to' => $normalized['to'],
            'userId' => $userId,
        ]);

        // Runden-Meta für Siege & Gegnerzahl
        $roundScores = [];
        $roundMeta = [];
        $matchRounds = [];
        foreach ($rows as $row) {
            $rId = (string) $row['roundId'];
            $mId = (string) $row['matchId'];
            $roundScores[$rId][] = [
                'userId' => $row['userId'] !== null ? (string) $row['userId'] : null,
                'score' => (int) $row['totalScore'],
            ];
            $roundMeta[$rId] = [
                'matchId' => $mId,
                'roundNumber' => (int) $row['roundNumber'],
                'playedDate' => (string) $row['playedDate'],
                'mode' => (string) $row['mode'],
                'placeId' => $row['placeId'] !== null ? (string) $row['placeId'] : null,
                'placeLabel' => $row['placeLabel'] !== null ? (string) $row['placeLabel'] : null,
            ];
            $matchRounds[$mId][$rId] = true;
        }

        $scores = [];
        $totalPins = 0;
        $frameRounds = 0;
        $strikes = 0;
        $spares = 0;
        $fouls = 0;
        $gutters = 0;
        $splits = 0;
        $wins = 0;
        $beyondWins = 0;
        $matchesSeen = [];
        $placeCounts = [];
        $history = [];
        $buckets = [
            '<100' => 0,
            '100–129' => 0,
            '130–159' => 0,
            '160–189' => 0,
            '190–219' => 0,
            '220+' => 0,
        ];

        foreach ($rows as $row) {
            if ((string) ($row['userId'] ?? '') !== $userId) {
                continue;
            }
            $score = (int) $row['totalScore'];
            $rId = (string) $row['roundId'];
            $mId = (string) $row['matchId'];
            $scores[] = $score;
            $totalPins += $score;
            $matchesSeen[$mId] = true;

            $placeLabel = $row['placeLabel'] !== null ? trim((string) $row['placeLabel']) : '';
            if ($placeLabel !== '') {
                $placeCounts[$placeLabel] = ($placeCounts[$placeLabel] ?? 0) + 1;
            }

            if ($score < 100) {
                $buckets['<100']++;
            } elseif ($score < 130) {
                $buckets['100–129']++;
            } elseif ($score < 160) {
                $buckets['130–159']++;
            } elseif ($score < 190) {
                $buckets['160–189']++;
            } elseif ($score < 220) {
                $buckets['190–219']++;
            } else {
                $buckets['220+']++;
            }

            $participants = $roundScores[$rId] ?? [];
            $maxScore = 0;
            $hasOtherBeyond = false;
            foreach ($participants as $p) {
                if ($p['score'] > $maxScore) {
                    $maxScore = $p['score'];
                }
                if ($p['userId'] !== null && $p['userId'] !== $userId) {
                    $hasOtherBeyond = true;
                }
            }
            $won = count($participants) >= 2 && $score === $maxScore;
            if ($won) {
                $wins++;
                if ($hasOtherBeyond) {
                    $beyondWins++;
                }
            }

            $frames = null;
            if ($row['entryMode'] === 'frames') {
                $frameRounds++;
                $strikes += (int) ($row['strikes'] ?? 0);
                $spares += (int) ($row['spares'] ?? 0);
                $fouls += (int) ($row['fouls'] ?? 0);
                $gutters += (int) ($row['gutters'] ?? 0);
                $splits += (int) ($row['splits'] ?? 0);
                if (is_string($row['framesJson']) && $row['framesJson'] !== '') {
                    $decoded = json_decode($row['framesJson'], true);
                    $frames = is_array($decoded) ? $decoded : null;
                }
            }

            $history[] = [
                'matchId' => $mId,
                'roundId' => $rId,
                'roundNumber' => (int) $row['roundNumber'],
                'playedDate' => (string) $row['playedDate'],
                'mode' => (string) $row['mode'],
                'placeId' => $row['placeId'] !== null ? (string) $row['placeId'] : null,
                'placeLabel' => $placeLabel !== '' ? $placeLabel : null,
                'entryMode' => (string) $row['entryMode'],
                'totalScore' => $score,
                'handicap' => (int) $row['handicap'],
                'strikes' => $row['strikes'] !== null ? (int) $row['strikes'] : null,
                'spares' => $row['spares'] !== null ? (int) $row['spares'] : null,
                'fouls' => $row['fouls'] !== null ? (int) $row['fouls'] : null,
                'gutters' => $row['gutters'] !== null ? (int) $row['gutters'] : null,
                'splits' => $row['splits'] !== null ? (int) $row['splits'] : null,
                'won' => $won,
                'wonAgainstBeyond' => $won && $hasOtherBeyond,
                'playerCount' => count($participants),
                'frames' => $frames,
            ];
        }

        $rounds = count($scores);
        $sortedScores = $scores;
        sort($sortedScores);
        $median = 0.0;
        if ($rounds > 0) {
            $mid = intdiv($rounds, 2);
            $median = $rounds % 2 === 1
                ? (float) $sortedScores[$mid]
                : ($sortedScores[$mid - 1] + $sortedScores[$mid]) / 2.0;
        }

        arsort($placeCounts);
        $favoritePlace = $placeCounts !== [] ? (string) array_key_first($placeCounts) : null;
        $totalFrames = $frameRounds * 10;

        return [
            'user' => [
                'id' => (string) $user['id'],
                'displayName' => (string) ($user['displayName'] ?? 'Spieler'),
                'avatarUrl' => $user['image'] !== null ? (string) $user['image'] : null,
            ],
            'summary' => [
                'rounds' => $rounds,
                'matches' => count($matchesSeen),
                'totalPins' => $totalPins,
                'averageScore' => $rounds > 0 ? round($totalPins / $rounds, 2) : 0.0,
                'medianScore' => round($median, 2),
                'bestScore' => $rounds > 0 ? max($scores) : 0,
                'worstScore' => $rounds > 0 ? min($scores) : 0,
                'wins' => $wins,
                'beyondWins' => $beyondWins,
                'frameRounds' => $frameRounds,
                'strikes' => $strikes,
                'spares' => $spares,
                'fouls' => $fouls,
                'gutters' => $gutters,
                'splits' => $splits,
                'strikeRate' => $totalFrames > 0 ? round($strikes / $totalFrames, 4) : null,
                'spareRate' => $totalFrames > 0 ? round($spares / $totalFrames, 4) : null,
                'favoritePlace' => $favoritePlace,
                'distinctPlaces' => count($placeCounts),
            ],
            'distribution' => $buckets,
            'history' => $history,
        ];
    }

    /**
     * Direkter Vergleich zweier Beyond-Nutzer inkl. Head-to-Head in gemeinsamen Runden.
     *
     * @param list<string> $userIds
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function compare(array $userIds, array $filters): array
    {
        if (count($userIds) !== 2 || $userIds[0] === $userIds[1]) {
            throw new InvalidArgumentException('invalid_compare_users');
        }

        $statsA = $this->getUserStats($userIds[0], $filters);
        $statsB = $this->getUserStats($userIds[1], $filters);

        $byRoundA = [];
        foreach ($statsA['history'] as $h) {
            $byRoundA[(string) $h['roundId']] = $h;
        }

        $sharedRounds = 0;
        $winsA = 0;
        $winsB = 0;
        $draws = 0;
        $totalDiff = 0;
        $sharedHistory = [];

        foreach ($statsB['history'] as $hB) {
            $rId = (string) $hB['roundId'];
            if (!isset($byRoundA[$rId])) {
                continue;
            }
            $hA = $byRoundA[$rId];
            $sharedRounds++;
            $diff = (int) $hA['totalScore'] - (int) $hB['totalScore'];
            $totalDiff += $diff;
            if ($diff > 0) {
                $winsA++;
            } elseif ($diff < 0) {
                $winsB++;
            } else {
                $draws++;
            }

            $sharedHistory[] = [
                'matchId' => (string) $hA['matchId'],
                'roundId' => $rId,
                'roundNumber' => (int) $hA['roundNumber'],
                'playedDate' => (string) $hA['playedDate'],
                'scoreA' => (int) $hA['totalScore'],
                'scoreB' => (int) $hB['totalScore'],
                'diff' => $diff,
            ];
        }

        return [
            'players' => [$statsA, $statsB],
            'headToHead' => [
                'sharedRounds' => $sharedRounds,
                'winsA' => $winsA,
                'winsB' => $winsB,
                'draws' => $draws,
                'averageDiff' => $sharedRounds > 0 ? round($totalDiff / $sharedRounds, 2) : 0.0,
                'rounds' => $sharedHistory,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{
     *     playedDate: string,
     *     startTime: string|null,
     *     endTime: string|null,
     *     timezone: string,
     *     placeId: string|null,
     *     locationName: string|null,
     *     mode: string,
     *     updatePhoto: bool,
     *     photoBase64: string|null,
     *     photoMime: string|null,
     *     rounds: list<array{
     *         roundNumber: int,
     *         entries: list<array{
     *             position: int,
     *             userId: string|null,
     *             guestName: string|null,
     *             entryMode: string,
     *             framesJson: string|null,
     *             totalScore: int,
     *             handicap: int,
     *             strikes: int|null,
     *             spares: int|null,
     *             fouls: int|null,
     *             gutters: int|null,
     *             splits: int|null
     *         }>
     *     }>
     * }
     */
    private function validateMatchPayload(array $payload, bool $isUpdate): array
    {
        $playedDate = isset($payload['playedDate']) && is_string($payload['playedDate'])
            ? trim($payload['playedDate'])
            : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $playedDate)) {
            throw new InvalidArgumentException('invalid_played_date');
        }
        $dtCheck = \DateTimeImmutable::createFromFormat('!Y-m-d', $playedDate);
        if ($dtCheck === false || $dtCheck->format('Y-m-d') !== $playedDate) {
            throw new InvalidArgumentException('invalid_played_date');
        }

        $startTime = $this->validateOptionalTime($payload['startTime'] ?? null);
        $endTime = $this->validateOptionalTime($payload['endTime'] ?? null);
        $timezone = DateTimeValue::normalizeTimeZone(
            isset($payload['timezone']) && is_string($payload['timezone']) ? $payload['timezone'] : null
        );

        $mode = isset($payload['mode']) && is_string($payload['mode']) ? trim($payload['mode']) : 'standard';
        if (!in_array($mode, self::VALID_MODES, true)) {
            throw new InvalidArgumentException('invalid_mode');
        }

        $placeId = isset($payload['placeId']) && is_string($payload['placeId']) && trim($payload['placeId']) !== ''
            ? trim($payload['placeId'])
            : null;
        if ($placeId !== null && $this->places->findById($placeId) === null) {
            throw new InvalidArgumentException('place_not_found');
        }

        $locationName = isset($payload['locationName']) && is_string($payload['locationName'])
            ? trim($payload['locationName'])
            : '';
        $locationName = $locationName !== '' ? mb_substr($locationName, 0, self::MAX_LOCATION_NAME_LENGTH) : null;

        // Foto: bei Update nur ändern, wenn Key im Payload vorhanden ist
        $hasPhotoKey = array_key_exists('photoBase64', $payload);
        $updatePhoto = !$isUpdate || $hasPhotoKey;
        $photoBase64 = null;
        $photoMime = null;

        if ($hasPhotoKey && $payload['photoBase64'] !== null && $payload['photoBase64'] !== '') {
            if (!is_string($payload['photoBase64'])) {
                throw new InvalidArgumentException('invalid_photo');
            }
            [$photoBase64, $photoMime] = $this->validatePhoto(
                $payload['photoBase64'],
                isset($payload['photoMime']) && is_string($payload['photoMime']) ? $payload['photoMime'] : null,
            );
        }

        $rawRounds = $payload['rounds'] ?? null;
        if (!is_array($rawRounds) || $rawRounds === [] || count($rawRounds) > self::MAX_ROUNDS) {
            throw new InvalidArgumentException('invalid_rounds');
        }

        $rounds = [];
        $knownUsers = [];
        foreach ($rawRounds as $roundIdx => $rawRound) {
            if (!is_array($rawRound)) {
                throw new InvalidArgumentException('invalid_rounds');
            }
            $rawEntries = $rawRound['entries'] ?? null;
            if (!is_array($rawEntries) || $rawEntries === [] || count($rawEntries) > self::MAX_PLAYERS_PER_ROUND) {
                throw new InvalidArgumentException('invalid_entries');
            }

            $entries = [];
            $roundUsers = [];
            foreach ($rawEntries as $pos => $rawEntry) {
                if (!is_array($rawEntry)) {
                    throw new InvalidArgumentException('invalid_entries');
                }

                $userId = isset($rawEntry['userId']) && is_string($rawEntry['userId']) && trim($rawEntry['userId']) !== ''
                    ? trim($rawEntry['userId'])
                    : null;
                $guestName = isset($rawEntry['guestName']) && is_string($rawEntry['guestName'])
                    ? trim($rawEntry['guestName'])
                    : '';
                $guestName = $guestName !== '' ? mb_substr($guestName, 0, self::MAX_GUEST_NAME_LENGTH) : null;

                if (($userId === null && $guestName === null) || ($userId !== null && $guestName !== null)) {
                    throw new InvalidArgumentException('invalid_player_identity');
                }

                if ($userId !== null) {
                    if (in_array($userId, $roundUsers, true)) {
                        throw new InvalidArgumentException('duplicate_player_in_round');
                    }
                    $roundUsers[] = $userId;
                    if (!array_key_exists($userId, $knownUsers)) {
                        $knownUsers[$userId] = $this->users->findById($userId) !== null;
                    }
                    if (!$knownUsers[$userId]) {
                        throw new InvalidArgumentException('user_not_found');
                    }
                }

                $entryMode = isset($rawEntry['entryMode']) && is_string($rawEntry['entryMode'])
                    ? trim($rawEntry['entryMode'])
                    : 'frames';
                $handicap = $this->calculator->validateHandicap($rawEntry['handicap'] ?? 0);

                if ($entryMode === 'frames') {
                    $rawFrames = $rawEntry['frames'] ?? null;
                    if (!is_array($rawFrames)) {
                        throw new InvalidArgumentException('invalid_frame_count');
                    }
                    $calc = $this->calculator->calculateFrames($rawFrames);
                    $framesJson = json_encode($calc['frames'], JSON_THROW_ON_ERROR);
                    $entries[] = [
                        'position' => (int) $pos,
                        'userId' => $userId,
                        'guestName' => $guestName,
                        'entryMode' => 'frames',
                        'framesJson' => $framesJson,
                        'totalScore' => $calc['totalScore'],
                        'handicap' => $handicap,
                        'strikes' => $calc['strikes'],
                        'spares' => $calc['spares'],
                        'fouls' => $calc['fouls'],
                        'gutters' => $calc['gutters'],
                        'splits' => $calc['splits'],
                    ];
                } elseif ($entryMode === 'quick') {
                    $totalScore = $this->calculator->validateQuickScore($rawEntry['totalScore'] ?? null);
                    $entries[] = [
                        'position' => (int) $pos,
                        'userId' => $userId,
                        'guestName' => $guestName,
                        'entryMode' => 'quick',
                        'framesJson' => null,
                        'totalScore' => $totalScore,
                        'handicap' => $handicap,
                        'strikes' => null,
                        'spares' => null,
                        'fouls' => null,
                        'gutters' => null,
                        'splits' => null,
                    ];
                } else {
                    throw new InvalidArgumentException('invalid_entry_mode');
                }
            }

            $rounds[] = [
                'roundNumber' => $roundIdx + 1,
                'entries' => $entries,
            ];
        }

        return [
            'playedDate' => $playedDate,
            'startTime' => $startTime,
            'endTime' => $endTime,
            'timezone' => $timezone,
            'placeId' => $placeId,
            'locationName' => $locationName,
            'mode' => $mode,
            'updatePhoto' => $updatePhoto,
            'photoBase64' => $photoBase64,
            'photoMime' => $photoMime,
            'rounds' => $rounds,
        ];
    }

    private function validateOptionalTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('invalid_time');
        }
        $trimmed = trim($value);
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $trimmed, $m)) {
            throw new InvalidArgumentException('invalid_time');
        }

        return $m[1] . ':' . $m[2] . ':00';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function validatePhoto(string $input, ?string $mimeHint): array
    {
        $mime = $mimeHint !== null && trim($mimeHint) !== '' ? trim($mimeHint) : 'image/jpeg';
        $raw = trim($input);
        if (str_starts_with($raw, 'data:')) {
            $parts = explode(',', $raw, 2);
            if (count($parts) !== 2) {
                throw new InvalidArgumentException('invalid_photo');
            }
            if (preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64$/', $parts[0], $m)) {
                $mime = strtolower($m[1]);
            }
            $raw = $parts[1];
        }

        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new InvalidArgumentException('invalid_photo_mime');
        }

        $decoded = base64_decode($raw, strict: true);
        if ($decoded === false || $decoded === '') {
            throw new InvalidArgumentException('invalid_photo');
        }
        if (strlen($decoded) > self::MAX_PHOTO_BYTES) {
            throw new InvalidArgumentException('photo_too_large');
        }

        return [base64_encode($decoded), $mime];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{mode: string|null, placeId: string|null, userId: string|null, from: string|null, to: string|null}
     */
    private function normalizeQueryFilters(array $filters): array
    {
        $mode = isset($filters['mode']) && is_string($filters['mode']) && in_array($filters['mode'], self::VALID_MODES, true)
            ? $filters['mode']
            : null;
        $placeId = isset($filters['placeId']) && is_string($filters['placeId']) && trim($filters['placeId']) !== ''
            ? trim($filters['placeId'])
            : null;
        $userId = isset($filters['userId']) && is_string($filters['userId']) && trim($filters['userId']) !== ''
            ? trim($filters['userId'])
            : null;
        $from = isset($filters['from']) && is_string($filters['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['from'])
            ? $filters['from']
            : null;
        $to = isset($filters['to']) && is_string($filters['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters['to'])
            ? $filters['to']
            : null;

        return [
            'mode' => $mode,
            'placeId' => $placeId,
            'userId' => $userId,
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * @param list<array{entries: list<array{userId: string|null}>}> $rounds
     * @return list<string>
     */
    private function extractParticipantIds(array $rounds): array
    {
        $ids = [];
        foreach ($rounds as $round) {
            foreach ($round['entries'] as $entry) {
                if ($entry['userId'] !== null) {
                    $ids[$entry['userId']] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * @param array<string, mixed> $match
     * @param list<string> $recipientIds
     */
    private function notifyAddedParticipants(AuthenticatedUser $actor, array $match, array $recipientIds): void
    {
        if ($this->notificationService === null) {
            return;
        }

        $actorRow = $this->users->findById($actor->id);
        $actorName = trim((string) ($actorRow['displayName'] ?? ''));
        if ($actorName === '') {
            $actorName = 'Jemand';
        }
        $dateFormatted = (string) $match['playedDate'];
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateFormatted);
        if ($dt !== false) {
            $dateFormatted = $dt->format('d.m.Y');
        }

        $matchId = (string) $match['id'];
        foreach ($recipientIds as $recipientId) {
            if ($recipientId === $actor->id) {
                continue;
            }
            try {
                $this->notificationService->create(
                    userId: $recipientId,
                    type: 'bowling_match_added',
                    title: 'Neues Bowling-Match',
                    body: sprintf('%s hat dich in einem Bowling-Match vom %s eingetragen.', $actorName, $dateFormatted),
                    data: [
                        ['relation' => 'match', 'object' => 'BowlingMatch', 'identifier' => $matchId],
                        ['relation' => 'added_by', 'object' => 'User', 'identifier' => $actor->id],
                        ['relation' => 'added_user', 'object' => 'User', 'identifier' => $recipientId],
                    ],
                    respectPreferences: true,
                    dedupeKey: 'bowling_match:' . $matchId . ':user:' . $recipientId,
                );
            } catch (\Throwable) {
                // Benachrichtigungsfehler dürfen das Speichern des Matches nicht abbrechen.
            }
        }
    }
}
