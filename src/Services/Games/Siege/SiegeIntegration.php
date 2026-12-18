<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Games\Siege;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Application\Settings;
use Sinclear\Api\Services\Games\GameStatsCache;
use Sinclear\Api\Services\Games\GameStatsIntegrationInterface;

/**
 * Rainbow Six Siege X Integration ueber die stats.cc v2 API (PC-only).
 *
 * Budget-schonender 3-Stufen-Abruf fuer das Free-Tier (250/Tag, 5.000/Monat):
 * 1. `GET /v2/config` zaehlt 0 Quota und wird 24 h im Aux-Cache gehalten.
 * 2. `POST /v2/profiles/batch` liefert bis zu 10 Vollprofile fuer 1 Quota.
 * 3. `/matches` (mit `after`-Cursor), `/operators`, `/maps` und `/sessions`
 *    werden nur fuer Profile mit geaendertem Fingerabdruck (oder Erst-Sync)
 *    abgerufen, priorisiert nach aeltestem `detailsSyncedAt`.
 * 4. `GET /v2/matches/{match_id}` laeuft strikt On-Demand mit 30-Tage-Cache.
 */
final readonly class SiegeIntegration implements GameStatsIntegrationInterface
{
    public const string SLUG = 'siege';

    private const string PLATFORM = 'pc';
    private const int DEFAULT_REFRESH_INTERVAL = 10800; // 3 Stunden
    private const int JITTER_TOLERANCE_SECONDS = 60;
    private const int CONFIG_TTL = 86400; // 24 Stunden (0 Quota)
    private const int MATCH_CACHE_TTL = 2592000; // 30 Tage (abgeschlossene Matches sind unveraenderlich)
    private const int MAX_MATCHES = 100;
    private const int MAX_SESSIONS = 100;
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const string USERNAME_PATTERN = '/^[A-Za-z0-9._-]{2,32}$/';

    private int $refreshIntervalSeconds;

    /** @var callable(): int */
    private mixed $clock;

    /**
     * @param (callable(): int)|null $clock Optionaler Zeitgeber (Unix-Sekunden) fuer Tests
     */
    public function __construct(
        private SiegeClient $client,
        private SiegeQuotaGuard $quotaGuard,
        private GameStatsCache $cache,
        private LoggerInterface $logger,
        Settings $settings,
        ?callable $clock = null,
    ) {
        $interval = (int) ($settings->games['siege_refresh_interval'] ?? self::DEFAULT_REFRESH_INTERVAL);
        $this->refreshIntervalSeconds = $interval > 0 ? $interval : self::DEFAULT_REFRESH_INTERVAL;
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function refreshAll(array $accounts): void
    {
        if (!$this->client->isConfigured()) {
            $this->logger->debug('Siege stats refresh skipped: SIEGE_API_KEY not configured');

            return;
        }

        $nowTs = ($this->clock)();
        $now = (new DateTimeImmutable('@' . $nowTs))->setTimezone(new DateTimeZone('UTC'));

        if ($accounts === []) {
            $this->writeRefreshMeta($now);

            return;
        }

        $hasUncached = $this->hasUncachedAccounts($accounts);
        if (!$hasUncached && !$this->isRefreshDue($nowTs)) {
            $this->logger->debug('Siege stats refresh skipped: interval not elapsed yet');

            return;
        }

        $config = $this->loadConfig();

        $accountIds = array_values(array_unique(array_filter(
            array_map(static fn (array $account): string => trim((string) ($account['accountId'] ?? '')), $accounts),
            static fn (string $id): bool => $id !== '',
        )));

        $fetchedProfiles = $this->fetchFullProfiles($accountIds);
        if ($fetchedProfiles === [] && !$this->quotaGuard->canSpendForCron(1)) {
            $this->logger->info('Siege stats refresh deferred: daily/monthly cron budget reached', [
                'quota' => $this->quotaGuard->snapshot(),
            ]);

            return;
        }

        /** @var array<string, array{profile: array<string, mixed>, existing: array<string, mixed>|null, fingerprint: string, needsDetails: bool, detailsSyncedAt: string|null}> $workItems */
        $workItems = [];
        foreach ($fetchedProfiles as $profileId => $rawProfile) {
            $existing = $this->cache->read(self::SLUG, $profileId, 0);
            $fingerprint = $this->profileFingerprint($rawProfile);
            $prevFingerprint = is_string($existing['profileFingerprint'] ?? null)
                ? $existing['profileFingerprint']
                : null;
            $detailsSyncedAt = is_string($existing['detailsSyncedAt'] ?? null)
                ? $existing['detailsSyncedAt']
                : null;

            $workItems[$profileId] = [
                'profile' => $rawProfile,
                'existing' => $existing,
                'fingerprint' => $fingerprint,
                'needsDetails' => $detailsSyncedAt === null || $prevFingerprint !== $fingerprint,
                'detailsSyncedAt' => $detailsSyncedAt,
            ];
        }

        // Accounts mit Aenderungen oder ohne Details nach aeltestem
        // `detailsSyncedAt` sortieren (null = neu verknuepft zuerst).
        $detailQueue = array_keys(array_filter(
            $workItems,
            static fn (array $item): bool => $item['needsDetails'],
        ));
        usort($detailQueue, static function (string $a, string $b) use ($workItems): int {
            $tsA = $workItems[$a]['detailsSyncedAt'];
            $tsB = $workItems[$b]['detailsSyncedAt'];
            if ($tsA === null && $tsB === null) {
                return 0;
            }
            if ($tsA === null) {
                return -1;
            }
            if ($tsB === null) {
                return 1;
            }

            return strcmp($tsA, $tsB);
        });

        $detailsRefreshed = 0;
        $quotaExhausted = false;

        foreach ($detailQueue as $profileId) {
            if ($quotaExhausted || !$this->quotaGuard->canSpendForCron(1)) {
                break;
            }

            $existing = $workItems[$profileId]['existing'];
            $existingMatches = self::listOfMaps($existing['matchHistory'] ?? null);
            $existingOperators = self::listOfMaps($existing['operators'] ?? null);
            $existingMaps = self::listOfMaps($existing['maps'] ?? null);
            $existingSessions = self::listOfMaps($existing['sessions'] ?? null);

            $matches = $existingMatches;
            $operators = $existingOperators;
            $maps = $existingMaps;
            $sessions = $existingSessions;
            $allDetailPartsFetched = true;

            // 1) Match-History (inkrementell via `after={lastMatchId}`)
            try {
                $lastMatchId = $this->latestMatchId($existingMatches);
                $newRawMatches = $this->fetchMatchesIncremental($profileId, $lastMatchId);
                $normalizedNew = $this->normalizeMatches($newRawMatches, $config);
                $matches = $this->mergeMatchHistory($normalizedNew, $existingMatches);
            } catch (SiegeApiException $e) {
                $allDetailPartsFetched = false;
                if ($e->isQuotaExceeded()) {
                    $quotaExhausted = true;
                } else {
                    $this->logger->warning('Siege match history unavailable', [
                        'profileId' => $profileId,
                        'status' => $e->status,
                        'kind' => $e->errorKind,
                    ]);
                }
            }

            // 2) Operator-Stats
            if (!$quotaExhausted && $this->quotaGuard->canSpendForCron(1)) {
                try {
                    $rawOperators = $this->client->profileOperators($profileId);
                    $operators = $this->normalizeOperators($rawOperators, $config);
                } catch (SiegeApiException $e) {
                    $allDetailPartsFetched = false;
                    if ($e->isQuotaExceeded()) {
                        $quotaExhausted = true;
                    } else {
                        $this->logger->warning('Siege operator stats unavailable', [
                            'profileId' => $profileId,
                            'status' => $e->status,
                            'kind' => $e->errorKind,
                        ]);
                    }
                }
            } else {
                $allDetailPartsFetched = false;
            }

            // 3) Map-Stats
            if (!$quotaExhausted && $this->quotaGuard->canSpendForCron(1)) {
                try {
                    $rawMaps = $this->client->profileMaps($profileId);
                    $maps = $this->normalizeMaps($rawMaps, $config);
                } catch (SiegeApiException $e) {
                    $allDetailPartsFetched = false;
                    if ($e->isQuotaExceeded()) {
                        $quotaExhausted = true;
                    } else {
                        $this->logger->warning('Siege map stats unavailable', [
                            'profileId' => $profileId,
                            'status' => $e->status,
                            'kind' => $e->errorKind,
                        ]);
                    }
                }
            } else {
                $allDetailPartsFetched = false;
            }

            // 4) Ranked-Sessions (RP-Verlauf dieser Saison)
            if (!$quotaExhausted && $this->quotaGuard->canSpendForCron(1)) {
                try {
                    $rawSessions = $this->client->profileSessions($profileId);
                    $sessions = $this->normalizeSessions($rawSessions, $config);
                } catch (SiegeApiException $e) {
                    $allDetailPartsFetched = false;
                    if ($e->isQuotaExceeded()) {
                        $quotaExhausted = true;
                    } else {
                        $this->logger->warning('Siege ranked sessions unavailable', [
                            'profileId' => $profileId,
                            'status' => $e->status,
                            'kind' => $e->errorKind,
                        ]);
                    }
                }
            } else {
                $allDetailPartsFetched = false;
            }

            $normalized = $this->buildCachedPayload(
                profileId: $profileId,
                rawProfile: $workItems[$profileId]['profile'],
                config: $config,
                fingerprint: $workItems[$profileId]['fingerprint'],
                matches: $matches,
                operators: $operators,
                maps: $maps,
                sessions: $sessions,
                detailsSyncedAt: $allDetailPartsFetched ? self::isoUtc($now) : $workItems[$profileId]['detailsSyncedAt'],
                syncedAt: self::isoUtc($now),
            );
            $this->cache->write(self::SLUG, $profileId, $normalized);
            unset($workItems[$profileId]);
            $detailsRefreshed++;
        }

        // Alle uebrigen (unveraenderten oder mangels Budget zurueckgestellten)
        // Profile mit frischen Profildaten aktualisieren, Detail-Listen erhalten.
        foreach ($workItems as $profileId => $item) {
            $existing = $item['existing'];
            $normalized = $this->buildCachedPayload(
                profileId: $profileId,
                rawProfile: $item['profile'],
                config: $config,
                fingerprint: $item['needsDetails']
                    ? (is_string($existing['profileFingerprint'] ?? null) ? $existing['profileFingerprint'] : '')
                    : $item['fingerprint'],
                matches: self::listOfMaps($existing['matchHistory'] ?? null),
                operators: self::listOfMaps($existing['operators'] ?? null),
                maps: self::listOfMaps($existing['maps'] ?? null),
                sessions: self::listOfMaps($existing['sessions'] ?? null),
                detailsSyncedAt: $item['detailsSyncedAt'],
                syncedAt: self::isoUtc($now),
            );
            $this->cache->write(self::SLUG, $profileId, $normalized);
        }

        $this->cache->cleanScoped(self::SLUG, 'matches', self::MATCH_CACHE_TTL);
        $this->writeRefreshMeta($now);

        $this->logger->info('Siege stats refreshed', [
            'accounts' => count($accounts),
            'profilesFetched' => count($fetchedProfiles),
            'detailsRefreshed' => $detailsRefreshed,
            'quota' => $this->quotaGuard->snapshot(),
        ]);
    }

    public function getCachedStats(string $accountId): ?array
    {
        // Kein Ablauf beim Lesen: bei Quota-Pause bleiben letzte bekannte Stats sichtbar.
        return $this->cache->read(self::SLUG, $accountId, 0);
    }

    public function getCacheMeta(): array
    {
        return $this->cache->meta(self::SLUG, $this->refreshIntervalSeconds);
    }

    public function resolveProfile(string $input): array
    {
        if (!$this->client->isConfigured()) {
            throw new InvalidArgumentException('game_api_unavailable');
        }

        $cleaned = trim($input);
        if (str_starts_with(strtolower($cleaned), 'pc:')) {
            $cleaned = trim(substr($cleaned, 3));
        }

        if ($cleaned === '') {
            throw new InvalidArgumentException('invalid_account_id');
        }

        $isUuid = preg_match(self::UUID_PATTERN, $cleaned) === 1;
        if (!$isUuid && preg_match(self::USERNAME_PATTERN, $cleaned) !== 1) {
            throw new InvalidArgumentException('invalid_account_id');
        }

        if (!$this->quotaGuard->canSpendInteractive()) {
            throw new InvalidArgumentException('game_api_unavailable');
        }

        try {
            $profile = $isUuid
                ? $this->client->profileById(strtolower($cleaned))
                : $this->client->profileByUsername($cleaned, self::PLATFORM);
        } catch (SiegeApiException $e) {
            if ($e->isProfileNotAllowed()) {
                throw new InvalidArgumentException('profile_not_allowed');
            }
            if ($e->status === 400) {
                throw new InvalidArgumentException('invalid_account_id');
            }

            throw new InvalidArgumentException('game_api_unavailable');
        }

        if ($profile === null) {
            throw new InvalidArgumentException('account_not_found');
        }

        $platform = strtolower((string) ($profile['platform'] ?? ''));
        if ($platform !== '' && $platform !== self::PLATFORM) {
            throw new InvalidArgumentException('account_not_found');
        }

        $profileId = strtolower(trim((string) ($profile['id'] ?? '')));
        if ($profileId === '' || preg_match(self::UUID_PATTERN, $profileId) !== 1) {
            throw new InvalidArgumentException('account_not_found');
        }

        $username = is_string($profile['username'] ?? null) && $profile['username'] !== ''
            ? $profile['username']
            : $cleaned;
        $userId = is_string($profile['user_id'] ?? null) && $profile['user_id'] !== ''
            ? $profile['user_id']
            : null;
        $vanity = is_string($profile['vanity'] ?? null) && $profile['vanity'] !== ''
            ? $profile['vanity']
            : null;

        return [
            'accountId' => $profileId,
            'displayName' => $username,
            'avatarUrl' => self::resolveAvatarUrl($profile),
            'profile' => [
                'platform' => self::PLATFORM,
                'username' => $username,
                'userId' => $userId,
                'vanity' => $vanity,
                'profileUrl' => self::buildProfileUrl($username, $profileId),
            ],
        ];
    }

    public function isPushBased(): bool
    {
        return false;
    }

    /**
     * Laedt detaillierte Match-Daten (Scoreboard, Runden, Operator-Picks)
     * on-demand mit 30-Tage-Cache. Nur Matches, die im Cache eines verknuepften
     * Beyond-Accounts vorkommen, werden ausgeliefert.
     *
     * @param list<array<string, mixed>> $beyondAccounts
     * @return array<string, mixed>|null
     */
    public function getMatchDetail(string $matchId, array $beyondAccounts): ?array
    {
        $matchId = $this->validateMatchId($matchId);
        $byAccountId = $this->indexBeyondAccounts($beyondAccounts);

        $cached = $this->cache->readScoped(self::SLUG, 'matches', $matchId, self::MATCH_CACHE_TTL);
        if ($cached !== null) {
            return $this->attachBeyondPlayers($cached, $byAccountId);
        }

        if (!$this->isMatchKnownForBeyondAccounts($matchId, $beyondAccounts)) {
            return null;
        }

        if (!$this->client->isConfigured() || !$this->quotaGuard->canSpendInteractive()) {
            throw new SiegeApiException(
                status: 429,
                errorKind: 'quota_exceeded',
                message: 'siege_quota_exceeded',
            );
        }

        $raw = $this->client->matchDetail($matchId);
        if ($raw === null) {
            return null;
        }

        $config = $this->loadConfig();
        $normalized = $this->normalizeMatchDetail($matchId, $raw, $config);

        $this->cache->writeScoped(self::SLUG, 'matches', $matchId, $normalized);

        return $this->attachBeyondPlayers($normalized, $byAccountId);
    }

    /**
     * @param list<string> $accountIds
     * @return array<string, array<string, mixed>>
     */
    private function fetchFullProfiles(array $accountIds): array
    {
        $result = [];

        foreach (array_chunk($accountIds, SiegeClient::MAX_BATCH_IDS) as $chunk) {
            if (!$this->quotaGuard->canSpendForCron(1)) {
                break;
            }

            try {
                $rows = $this->client->profilesBatch($chunk);
                foreach ($rows as $row) {
                    $id = strtolower(trim((string) ($row['id'] ?? '')));
                    if ($id !== '') {
                        $result[$id] = $row;
                    }
                }
            } catch (SiegeApiException $e) {
                if ($e->isQuotaExceeded()) {
                    break;
                }

                // Sandbox-Fallback: enthaelt ein Batch eine nicht zugelassene ID,
                // lehnt die API den gesamten Batch mit 403 profile_not_allowed ab
                // (zaehlt 0 Quota). Wir fallen dann gezielt auf Einzelabrufe zurueck.
                if ($e->isProfileNotAllowed()) {
                    foreach ($chunk as $singleId) {
                        if (!$this->quotaGuard->canSpendForCron(1)) {
                            break 2;
                        }
                        try {
                            $single = $this->client->profileById($singleId);
                            if ($single !== null) {
                                $id = strtolower(trim((string) ($single['id'] ?? $singleId)));
                                $result[$id] = $single;
                            }
                        } catch (SiegeApiException $singleError) {
                            if ($singleError->isQuotaExceeded()) {
                                break 2;
                            }
                            if (!$singleError->isProfileNotAllowed()) {
                                $this->logger->warning('Siege single profile fallback failed', [
                                    'profileId' => $singleId,
                                    'status' => $singleError->status,
                                ]);
                            }
                        }
                    }
                    continue;
                }

                $this->logger->warning('Siege profile batch unavailable', [
                    'status' => $e->status,
                    'kind' => $e->errorKind,
                    'count' => count($chunk),
                ]);
            }
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchMatchesIncremental(string $profileId, ?string $afterMatchId): array
    {
        try {
            return $this->client->profileMatches($profileId, $afterMatchId, 20);
        } catch (SiegeApiException $e) {
            // Falls die gespeicherte `after`-Match-ID bei stats.cc nicht mehr existiert,
            // einmalig ohne Cursor abrufen.
            if ($afterMatchId !== null && $e->status === 404 && $e->errorKind === 'unknown_match') {
                if (!$this->quotaGuard->canSpendForCron(1)) {
                    return [];
                }

                return $this->client->profileMatches($profileId, null, 20);
            }

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadConfig(): array
    {
        $cached = $this->cache->readAux(self::SLUG, 'config', self::CONFIG_TTL);
        if (is_array($cached) && $cached !== []) {
            /** @var array<string, mixed> $cached */
            return $cached;
        }

        try {
            $config = $this->client->config('de');
        } catch (SiegeApiException $e) {
            $this->logger->warning('Siege config fetch unavailable', [
                'status' => $e->status,
                'kind' => $e->errorKind,
            ]);

            return [];
        }

        if ($config !== []) {
            $this->cache->writeAux(self::SLUG, 'config', $config);
        }

        return $config;
    }

    /**
     * @param list<array<string, mixed>> $accounts
     */
    private function hasUncachedAccounts(array $accounts): bool
    {
        foreach ($accounts as $account) {
            $accountId = trim((string) ($account['accountId'] ?? ''));
            if ($accountId !== '' && $this->cache->read(self::SLUG, $accountId, 0) === null) {
                return true;
            }
        }

        return false;
    }

    private function isRefreshDue(int $nowTs): bool
    {
        $meta = $this->cache->meta(self::SLUG, $this->refreshIntervalSeconds);
        $nextRefreshAt = $meta['nextRefreshAt'];
        if ($nextRefreshAt === null) {
            return true;
        }

        $nextTs = strtotime($nextRefreshAt);
        if ($nextTs === false) {
            return true;
        }

        return $nowTs + self::JITTER_TOLERANCE_SECONDS >= $nextTs;
    }

    private function writeRefreshMeta(DateTimeImmutable $now): void
    {
        $nextRefresh = $now->modify('+' . $this->refreshIntervalSeconds . ' seconds');
        $this->cache->writeMeta(
            self::SLUG,
            self::isoUtc($now),
            self::isoUtc($nextRefresh),
            $this->refreshIntervalSeconds,
        );
    }

    /**
     * Erzeugt einen kompakten Fingerabdruck der relevanten Profil-Felder, um
     * echte Spielaktivitaet fuer die Delta-Aktualisierung zu erkennen.
     *
     * @param array<string, mixed> $profile
     */
    private function profileFingerprint(array $profile): string
    {
        $payload = [
            'updated_at' => $profile['updated_at'] ?? null,
            'last_played_at' => $profile['last_played_at'] ?? null,
            'level' => $profile['level'] ?? null,
            'hs' => $profile['hs'] ?? null,
            'ranked_season_records' => $profile['ranked_season_records'] ?? null,
            'ranked_solo_season_records' => $profile['ranked_solo_season_records'] ?? null,
            'season_mode_records' => $profile['season_mode_records'] ?? null,
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $rawProfile
     * @param array<string, mixed> $config
     * @param list<array<string, mixed>> $matches
     * @param list<array<string, mixed>> $operators
     * @param list<array<string, mixed>> $maps
     * @param list<array<string, mixed>> $sessions
     * @return array<string, mixed>
     */
    private function buildCachedPayload(
        string $profileId,
        array $rawProfile,
        array $config,
        string $fingerprint,
        array $matches,
        array $operators,
        array $maps,
        array $sessions,
        ?string $detailsSyncedAt,
        string $syncedAt,
    ): array {
        $username = is_string($rawProfile['username'] ?? null) ? $rawProfile['username'] : $profileId;
        $currentSeasonSlug = $this->currentSeasonSlug($config);
        $seasons = $this->normalizeSeasons($rawProfile, $config);
        $currentSeasonInfo = $currentSeasonSlug !== null
            ? $this->resolveSeasonInfo($currentSeasonSlug, $config)
            : null;

        $rankedRecords = is_array($rawProfile['ranked_season_records'] ?? null)
            ? $rawProfile['ranked_season_records']
            : [];
        $soloRecords = is_array($rawProfile['ranked_solo_season_records'] ?? null)
            ? $rawProfile['ranked_solo_season_records']
            : [];

        $rank = $this->pickActiveRankRecord($rankedRecords, $currentSeasonSlug, $config);
        $rankedSolo = $this->pickActiveRankRecord($soloRecords, $currentSeasonSlug, $config);
        $overall = $this->aggregateOverallStats($rawProfile);

        $rawBans = is_array($rawProfile['bans'] ?? null) ? $rawProfile['bans'] : [];
        $bans = [];
        foreach ($rawBans as $ban) {
            if (!is_array($ban)) {
                continue;
            }
            $reasonSlug = is_string($ban['reason'] ?? null) ? $ban['reason'] : '';
            $bans[] = [
                'reasonSlug' => $reasonSlug,
                'reasonName' => $this->lookupDisplay($config, 'ban_reasons', $reasonSlug),
                'createdAt' => is_string($ban['created_at'] ?? null) ? $ban['created_at'] : null,
                'expiredAt' => is_string($ban['expired_at'] ?? null) ? $ban['expired_at'] : null,
            ];
        }

        return [
            'accountId' => $profileId,
            'username' => $username,
            'platform' => self::PLATFORM,
            'level' => (int) ($rawProfile['level'] ?? 0),
            'headshotRate' => self::percentToRatio($rawProfile['hs'] ?? null),
            'avatarUrl' => self::resolveAvatarUrl($rawProfile),
            'profileUrl' => self::buildProfileUrl($username, $profileId),
            'lastPlayedAt' => is_string($rawProfile['last_played_at'] ?? null) ? $rawProfile['last_played_at'] : null,
            'updatedAt' => is_string($rawProfile['updated_at'] ?? null) ? $rawProfile['updated_at'] : null,
            'currentSeason' => $currentSeasonInfo,
            'rank' => $rank,
            'rankedSolo' => $rankedSolo,
            'overall' => $overall,
            'seasons' => $seasons,
            'sessions' => $sessions,
            'operators' => $operators,
            'maps' => $maps,
            'matchHistory' => $matches,
            'bans' => $bans,
            'profileFingerprint' => $fingerprint,
            'detailsSyncedAt' => $detailsSyncedAt,
            'syncedAt' => $syncedAt,
        ];
    }

    /**
     * @param array<string, mixed> $records
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    private function pickActiveRankRecord(array $records, ?string $currentSeasonSlug, array $config): ?array
    {
        if ($records === []) {
            return null;
        }

        $chosenSlug = null;
        if ($currentSeasonSlug !== null && is_array($records[$currentSeasonSlug] ?? null)) {
            $chosenSlug = $currentSeasonSlug;
        } else {
            // Neueste Saison anhand Year/Season aus Config waehlen.
            $bestOrder = -1;
            foreach ($records as $slug => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $order = $this->seasonSortOrder((string) $slug, $config);
                if ($order >= $bestOrder) {
                    $bestOrder = $order;
                    $chosenSlug = (string) $slug;
                }
            }
        }

        if ($chosenSlug === null || !is_array($records[$chosenSlug] ?? null)) {
            return null;
        }

        return $this->normalizeRankRecord($chosenSlug, $records[$chosenSlug], $config);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function normalizeRankRecord(string $seasonSlug, array $record, array $config): array
    {
        $rankSlug = is_string($record['rank'] ?? null) ? $record['rank'] : '';
        $maxRankSlug = is_string($record['max_rank'] ?? null) ? $record['max_rank'] : '';
        $rankInfo = $this->resolveRankInfo($rankSlug, $config);
        $maxRankInfo = $this->resolveRankInfo($maxRankSlug, $config);
        $seasonInfo = $this->resolveSeasonInfo($seasonSlug, $config);

        return [
            'seasonSlug' => $seasonSlug,
            'seasonName' => $seasonInfo['name'],
            'rankSlug' => $rankSlug,
            'rankName' => $rankInfo['name'],
            'tierSlug' => $rankInfo['tierSlug'],
            'tierName' => $rankInfo['tierName'],
            'tierColor' => $rankInfo['tierColor'],
            'rankPoints' => (int) ($record['rank_points'] ?? 0),
            'maxRankSlug' => $maxRankSlug,
            'maxRankName' => $maxRankInfo['name'],
            'maxRankPoints' => (int) ($record['max_rank_points'] ?? 0),
            'rankPosition' => isset($record['rank_position']) ? (int) $record['rank_position'] : null,
            'maxRankPosition' => isset($record['max_rank_position']) ? (int) $record['max_rank_position'] : null,
            'minPoints' => $rankInfo['minPoints'],
            'maxPoints' => $rankInfo['maxPoints'],
        ];
    }

    /**
     * @param array<string, mixed> $rawProfile
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private function normalizeSeasons(array $rawProfile, array $config): array
    {
        $rankedRecords = is_array($rawProfile['ranked_season_records'] ?? null)
            ? $rawProfile['ranked_season_records']
            : [];
        $modeRecords = is_array($rawProfile['season_mode_records'] ?? null)
            ? $rawProfile['season_mode_records']
            : [];

        $seasonSlugs = array_values(array_unique(array_merge(
            array_filter(array_keys($rankedRecords), 'is_string'),
            array_filter(array_keys($modeRecords), 'is_string'),
        )));

        $rows = [];
        foreach ($seasonSlugs as $slug) {
            $seasonInfo = $this->resolveSeasonInfo($slug, $config);
            $ranked = is_array($rankedRecords[$slug] ?? null) ? $rankedRecords[$slug] : null;
            $rankInfo = $ranked !== null
                ? $this->resolveRankInfo((string) ($ranked['rank'] ?? ''), $config)
                : null;
            $maxRankInfo = $ranked !== null
                ? $this->resolveRankInfo((string) ($ranked['max_rank'] ?? ''), $config)
                : null;

            $modes = is_array($modeRecords[$slug] ?? null) ? $modeRecords[$slug] : [];
            $totals = $this->sumModeRecords($modes);

            $rows[] = [
                'seasonSlug' => $slug,
                'seasonName' => $seasonInfo['name'],
                'year' => $seasonInfo['year'],
                'season' => $seasonInfo['season'],
                'primaryColor' => $seasonInfo['primaryColor'],
                'rankSlug' => $ranked !== null ? (string) ($ranked['rank'] ?? '') : null,
                'rankName' => $rankInfo['name'] ?? null,
                'tierSlug' => $rankInfo['tierSlug'] ?? null,
                'tierName' => $rankInfo['tierName'] ?? null,
                'tierColor' => $rankInfo['tierColor'] ?? null,
                'rankPoints' => $ranked !== null ? (int) ($ranked['rank_points'] ?? 0) : null,
                'maxRankSlug' => $ranked !== null ? (string) ($ranked['max_rank'] ?? '') : null,
                'maxRankName' => $maxRankInfo['name'] ?? null,
                'maxRankPoints' => $ranked !== null ? (int) ($ranked['max_rank_points'] ?? 0) : null,
                'rankPosition' => $ranked !== null && isset($ranked['rank_position']) ? (int) $ranked['rank_position'] : null,
                'matches' => $totals['matches'],
                'wins' => $totals['wins'],
                'losses' => $totals['losses'],
                'draws' => $totals['draws'],
                'abandons' => $totals['abandons'],
                'winRate' => $totals['winRate'],
                'kills' => $totals['kills'],
                'deaths' => $totals['deaths'],
                'assists' => $totals['assists'],
                'headshots' => $totals['headshots'],
                'kd' => $totals['kd'],
                'headshotRate' => $totals['headshotRate'],
                '_sortOrder' => $this->seasonSortOrder($slug, $config),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['_sortOrder'] <=> $a['_sortOrder']);

        return array_map(static function (array $row): array {
            unset($row['_sortOrder']);

            return $row;
        }, $rows);
    }

    /**
     * @param array<string, mixed> $rawProfile
     * @return array<string, mixed>
     */
    private function aggregateOverallStats(array $rawProfile): array
    {
        $modeRecords = is_array($rawProfile['season_mode_records'] ?? null)
            ? $rawProfile['season_mode_records']
            : [];

        $flat = [];
        foreach ($modeRecords as $modes) {
            if (!is_array($modes)) {
                continue;
            }
            foreach ($modes as $record) {
                if (is_array($record)) {
                    $flat[] = $record;
                }
            }
        }

        $totals = $this->sumModeRecords($flat);
        if ($totals['headshotRate'] === null) {
            $totals['headshotRate'] = self::percentToRatio($rawProfile['hs'] ?? null);
        }

        return $totals;
    }

    /**
     * @param array<array-key, mixed> $records
     * @return array{matches: int, wins: int, losses: int, draws: int, abandons: int, winRate: float, kills: int, deaths: int, assists: int, headshots: int, kd: float, kda: float, headshotRate: float|null, killsPerMatch: float}
     */
    private function sumModeRecords(array $records): array
    {
        $matches = 0;
        $wins = 0;
        $losses = 0;
        $draws = 0;
        $abandons = 0;
        $kills = 0;
        $deaths = 0;
        $assists = 0;
        $headshots = 0;
        $hasHeadshots = false;

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }
            $matches += (int) ($record['matches'] ?? 0);
            $wins += (int) ($record['wins'] ?? 0);
            $losses += (int) ($record['losses'] ?? 0);
            $draws += (int) ($record['draws'] ?? 0);
            $abandons += (int) ($record['abandons'] ?? 0);
            $kills += (int) ($record['kills'] ?? 0);
            $deaths += (int) ($record['deaths'] ?? 0);
            $assists += (int) ($record['assists'] ?? 0);
            if (isset($record['headshots'])) {
                $headshots += (int) $record['headshots'];
                $hasHeadshots = true;
            }
        }

        $decided = $wins + $losses;
        $winRate = $decided > 0 ? round($wins / $decided, 4) : 0.0;
        $kd = $deaths > 0 ? round($kills / $deaths, 4) : (float) $kills;
        $kda = $deaths > 0 ? round(($kills + $assists) / $deaths, 4) : (float) ($kills + $assists);
        $headshotRate = ($hasHeadshots && $kills > 0) ? round($headshots / $kills, 4) : null;
        $killsPerMatch = $matches > 0 ? round($kills / $matches, 4) : 0.0;

        return [
            'matches' => $matches,
            'wins' => $wins,
            'losses' => $losses,
            'draws' => $draws,
            'abandons' => $abandons,
            'winRate' => $winRate,
            'kills' => $kills,
            'deaths' => $deaths,
            'assists' => $assists,
            'headshots' => $headshots,
            'kd' => $kd,
            'kda' => $kda,
            'headshotRate' => $headshotRate,
            'killsPerMatch' => $killsPerMatch,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private function normalizeOperators(array $rows, array $config): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            $slug = is_string($row['operator'] ?? null) ? $row['operator'] : '';
            if ($slug === '') {
                continue;
            }

            $opMeta = $this->lookupEntry($config, 'operators', $slug);
            $sideSlug = is_string($opMeta['side'] ?? null) ? $opMeta['side'] : null;
            $ctuSlug = is_string($opMeta['ctu'] ?? null) ? $opMeta['ctu'] : null;

            $roundsPlayed = (int) ($row['rounds_played'] ?? 0);
            $wins = (int) ($row['wins'] ?? 0);
            $losses = (int) ($row['losses'] ?? 0);
            $kills = (int) ($row['kills'] ?? 0);
            $deaths = (int) ($row['deaths'] ?? 0);
            $assists = (int) ($row['assists'] ?? 0);
            $headshots = (int) ($row['headshots'] ?? 0);
            $decided = $wins + $losses;

            $normalized[] = [
                'operatorSlug' => $slug,
                'operatorName' => is_string($opMeta['display'] ?? null) ? $opMeta['display'] : self::humanizeSlug($slug),
                'side' => $sideSlug,
                'sideName' => $sideSlug !== null ? $this->lookupDisplay($config, 'operator_sides', $sideSlug) : null,
                'color' => is_string($opMeta['color'] ?? null) ? $opMeta['color'] : null,
                'ctu' => $ctuSlug !== null ? $this->lookupDisplay($config, 'ctus', $ctuSlug) : null,
                'roundsPlayed' => $roundsPlayed,
                'wins' => $wins,
                'losses' => $losses,
                'winRate' => $decided > 0 ? round($wins / $decided, 4) : 0.0,
                'kills' => $kills,
                'deaths' => $deaths,
                'assists' => $assists,
                'headshots' => $headshots,
                'kd' => $deaths > 0 ? round($kills / $deaths, 4) : (float) $kills,
                'headshotRate' => $kills > 0 ? round($headshots / $kills, 4) : 0.0,
                'openingKills' => (int) ($row['opening_kills'] ?? 0),
                'openingDeaths' => (int) ($row['opening_deaths'] ?? 0),
                'clutchesWon' => self::sumClutches($row, 'wins'),
                'clutchesLost' => self::sumClutches($row, 'losses'),
                'multiKills2k' => (int) ($row['kills_2k'] ?? 0),
                'multiKills3k' => (int) ($row['kills_3k'] ?? 0),
                'multiKills4k' => (int) ($row['kills_4k'] ?? 0),
                'multiKills5k' => (int) ($row['kills_5k'] ?? 0),
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => $b['roundsPlayed'] <=> $a['roundsPlayed']);

        return $normalized;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private function normalizeMaps(array $rows, array $config): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            $slug = is_string($row['map'] ?? null) ? $row['map'] : '';
            if ($slug === '') {
                continue;
            }

            $matchesPlayed = (int) ($row['matches_played'] ?? 0);
            $wins = (int) ($row['wins'] ?? 0);
            $losses = (int) ($row['losses'] ?? 0);
            $draws = (int) ($row['draws'] ?? 0);
            $abandons = (int) ($row['abandons'] ?? 0);
            $kills = (int) ($row['kills'] ?? 0);
            $deaths = (int) ($row['deaths'] ?? 0);
            $assists = (int) ($row['assists'] ?? 0);
            $headshots = (int) ($row['headshots'] ?? 0);
            $decided = $wins + $losses;

            $normalized[] = [
                'mapSlug' => $slug,
                'mapName' => $this->lookupDisplay($config, 'maps', $slug),
                'matchesPlayed' => $matchesPlayed,
                'wins' => $wins,
                'losses' => $losses,
                'draws' => $draws,
                'abandons' => $abandons,
                'winRate' => $decided > 0 ? round($wins / $decided, 4) : 0.0,
                'rounds' => (int) ($row['rounds'] ?? 0),
                'roundWins' => (int) ($row['round_wins'] ?? 0),
                'roundLosses' => (int) ($row['round_losses'] ?? 0),
                'kills' => $kills,
                'deaths' => $deaths,
                'assists' => $assists,
                'headshots' => $headshots,
                'kd' => $deaths > 0 ? round($kills / $deaths, 4) : (float) $kills,
                'headshotRate' => $kills > 0 ? round($headshots / $kills, 4) : 0.0,
                'playtimeSeconds' => (int) ($row['playtime'] ?? 0),
                'clutchesWon' => isset($row['clutch_wins']) ? (int) $row['clutch_wins'] : self::sumClutches($row, 'wins'),
                'openingKills' => (int) ($row['opening_kills'] ?? 0),
                'openingDeaths' => (int) ($row['opening_deaths'] ?? 0),
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => $b['matchesPlayed'] <=> $a['matchesPlayed']);

        return $normalized;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private function normalizeSessions(array $rows, array $config): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            $createdAt = is_string($row['created_at'] ?? null) ? $row['created_at'] : null;
            $rankSlug = is_string($row['rank'] ?? null) ? $row['rank'] : '';
            $rankInfo = $this->resolveRankInfo($rankSlug, $config);

            $normalized[] = [
                'createdAt' => $createdAt,
                'rankSlug' => $rankSlug,
                'rankName' => $rankInfo['name'],
                'tierColor' => $rankInfo['tierColor'],
                'rankPoints' => isset($row['rank_points']) ? (int) $row['rank_points'] : null,
                'rankPointsDelta' => isset($row['rank_points_delta']) ? (int) $row['rank_points_delta'] : null,
                'topRankPosition' => isset($row['top_rank_position']) ? (int) $row['top_rank_position'] : null,
                'wins' => (int) ($row['wins'] ?? 0),
                'losses' => (int) ($row['losses'] ?? 0),
                'abandons' => (int) ($row['abandons'] ?? 0),
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => strcmp((string) ($a['createdAt'] ?? ''), (string) ($b['createdAt'] ?? '')));

        if (count($normalized) > self::MAX_SESSIONS) {
            $normalized = array_slice($normalized, -self::MAX_SESSIONS);
        }

        return $normalized;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private function normalizeMatches(array $rows, array $config): array
    {
        $normalized = [];
        foreach ($rows as $row) {
            $matchId = is_string($row['id'] ?? null) ? strtolower(trim($row['id'])) : '';
            if ($matchId === '') {
                continue;
            }

            $summary = is_array($row['player_summary'] ?? null) ? $row['player_summary'] : [];
            $scores = is_array($row['scores'] ?? null)
                ? array_values(array_map(static fn (mixed $s): int => (int) $s, $row['scores']))
                : [];
            $playerTeam = (int) ($summary['team'] ?? 0);
            $teamScore = $scores[$playerTeam] ?? 0;
            $enemyScore = $scores[$playerTeam === 0 ? 1 : 0] ?? 0;

            $playlistSlug = is_string($row['playlist'] ?? null) ? $row['playlist'] : '';
            $modeSlug = is_string($row['mode'] ?? null) ? $row['mode'] : '';
            $mapSlug = is_string($row['map'] ?? null) ? $row['map'] : '';
            $outcomeSlug = is_string($summary['outcome'] ?? null) ? $summary['outcome'] : '';

            $startedAt = is_string($row['started_at'] ?? null) ? $row['started_at'] : null;
            $endedAt = is_string($row['ended_at'] ?? null) ? $row['ended_at'] : null;
            $duration = self::durationSeconds($startedAt, $endedAt);

            $session = is_array($row['ranked_session'] ?? null)
                ? $row['ranked_session']
                : (is_array($row['ranked_solo_session'] ?? null) ? $row['ranked_solo_session'] : null);
            $sessionRankSlug = is_array($session) && is_string($session['rank'] ?? null) ? $session['rank'] : null;
            $sessionRankInfo = $sessionRankSlug !== null ? $this->resolveRankInfo($sessionRankSlug, $config) : null;

            $normalized[] = [
                'matchId' => $matchId,
                'playlistSlug' => $playlistSlug,
                'playlistName' => $this->lookupDisplay($config, 'playlists', $playlistSlug),
                'modeSlug' => $modeSlug,
                'modeName' => $this->lookupDisplay($config, 'modes', $modeSlug),
                'mapSlug' => $mapSlug,
                'mapName' => $this->lookupDisplay($config, 'maps', $mapSlug),
                'datacenterSlug' => is_string($row['datacenter'] ?? null) ? $row['datacenter'] : null,
                'endReasonSlug' => is_string($row['end_reason'] ?? null) ? $row['end_reason'] : null,
                'scores' => $scores,
                'playerTeam' => $playerTeam,
                'teamScore' => $teamScore,
                'enemyScore' => $enemyScore,
                'outcome' => $outcomeSlug,
                'outcomeName' => $this->lookupDisplay($config, 'profile_match_outcomes', $outcomeSlug),
                'startedAt' => $startedAt,
                'endedAt' => $endedAt,
                'durationSeconds' => $duration,
                'kills' => (int) ($summary['kills'] ?? 0),
                'deaths' => (int) ($summary['deaths'] ?? 0),
                'assists' => (int) ($summary['assists'] ?? 0),
                'headshots' => (int) ($summary['headshots'] ?? 0),
                'rounds' => (int) ($summary['rounds'] ?? 0),
                'roundWins' => (int) ($summary['round_wins'] ?? 0),
                'roundLosses' => (int) ($summary['round_losses'] ?? 0),
                'openingKills' => (int) ($summary['opening_kills'] ?? 0),
                'openingDeaths' => (int) ($summary['opening_deaths'] ?? 0),
                'clutchesWon' => self::sumClutches($summary, 'wins'),
                'rankPoints' => is_array($session) && isset($session['rank_points']) ? (int) $session['rank_points'] : null,
                'rankPointsDelta' => is_array($session) && isset($session['rank_points_delta']) ? (int) $session['rank_points_delta'] : null,
                'rankSlug' => $sessionRankSlug,
                'rankName' => $sessionRankInfo['name'] ?? null,
                'tierColor' => $sessionRankInfo['tierColor'] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * @param list<array<string, mixed>> $newMatches
     * @param list<array<string, mixed>> $existingMatches
     * @return list<array<string, mixed>>
     */
    private function mergeMatchHistory(array $newMatches, array $existingMatches): array
    {
        /** @var array<string, array<string, mixed>> $byId */
        $byId = [];
        foreach ($existingMatches as $match) {
            $id = is_string($match['matchId'] ?? null) ? $match['matchId'] : '';
            if ($id !== '') {
                $byId[$id] = $match;
            }
        }
        foreach ($newMatches as $match) {
            $id = is_string($match['matchId'] ?? null) ? $match['matchId'] : '';
            if ($id !== '') {
                $byId[$id] = $match;
            }
        }

        $merged = array_values($byId);
        usort($merged, static fn (array $a, array $b): int => strcmp(
            (string) ($b['endedAt'] ?? $b['startedAt'] ?? ''),
            (string) ($a['endedAt'] ?? $a['startedAt'] ?? ''),
        ));

        return array_slice($merged, 0, self::MAX_MATCHES);
    }

    /**
     * @param list<array<string, mixed>> $existingMatches
     */
    private function latestMatchId(array $existingMatches): ?string
    {
        $first = $existingMatches[0] ?? null;
        if (!is_array($first)) {
            return null;
        }

        $id = is_string($first['matchId'] ?? null) ? trim($first['matchId']) : '';

        return ($id !== '' && preg_match(self::UUID_PATTERN, $id) === 1) ? $id : null;
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function normalizeMatchDetail(string $matchId, array $raw, array $config): array
    {
        $playlistSlug = is_string($raw['playlist'] ?? null) ? $raw['playlist'] : '';
        $modeSlug = is_string($raw['mode'] ?? null) ? $raw['mode'] : '';
        $mapSlug = is_string($raw['map'] ?? null) ? $raw['map'] : '';
        $endReasonSlug = is_string($raw['end_reason'] ?? null) ? $raw['end_reason'] : '';
        $scores = is_array($raw['scores'] ?? null)
            ? array_values(array_map(static fn (mixed $s): int => (int) $s, $raw['scores']))
            : [];
        $startedAt = is_string($raw['started_at'] ?? null) ? $raw['started_at'] : null;
        $endedAt = is_string($raw['ended_at'] ?? null) ? $raw['ended_at'] : null;

        /** @var array<string, array<string, mixed>> $profilesById */
        $profilesById = [];
        $rawProfiles = is_array($raw['profiles'] ?? null) ? $raw['profiles'] : [];
        foreach ($rawProfiles as $p) {
            if (!is_array($p)) {
                continue;
            }
            $pid = strtolower(trim((string) ($p['id'] ?? '')));
            if ($pid !== '') {
                $profilesById[$pid] = $p;
            }
        }

        $players = [];
        $usernameById = [];
        $rawSummaries = is_array($raw['player_summaries'] ?? null) ? $raw['player_summaries'] : [];
        foreach ($rawSummaries as $summary) {
            if (!is_array($summary)) {
                continue;
            }
            $pid = strtolower(trim((string) ($summary['profile_id'] ?? '')));
            $profileMeta = $profilesById[$pid] ?? null;
            $username = is_string($summary['username'] ?? null) && $summary['username'] !== ''
                ? $summary['username']
                : (is_string($profileMeta['username'] ?? null) ? $profileMeta['username'] : 'Spieler');
            if ($pid !== '') {
                $usernameById[$pid] = $username;
            }

            $session = is_array($profileMeta['ranked_session'] ?? null)
                ? $profileMeta['ranked_session']
                : (is_array($profileMeta['ranked_solo_session'] ?? null) ? $profileMeta['ranked_solo_session'] : null);
            $rankSlug = is_array($session) && is_string($session['rank'] ?? null) ? $session['rank'] : null;
            $rankInfo = $rankSlug !== null ? $this->resolveRankInfo($rankSlug, $config) : null;

            $players[] = [
                'profileId' => $pid,
                'username' => $username,
                'team' => (int) ($summary['team'] ?? 0),
                'outcome' => is_string($summary['outcome'] ?? null) ? $summary['outcome'] : '',
                'kills' => (int) ($summary['kills'] ?? 0),
                'deaths' => (int) ($summary['deaths'] ?? 0),
                'assists' => (int) ($summary['assists'] ?? 0),
                'headshots' => (int) ($summary['headshots'] ?? 0),
                'rounds' => (int) ($summary['rounds'] ?? 0),
                'openingKills' => (int) ($summary['opening_kills'] ?? 0),
                'openingDeaths' => (int) ($summary['opening_deaths'] ?? 0),
                'clutchesWon' => self::sumClutches($summary, 'wins'),
                'multiKills2k' => (int) ($summary['kills_2k'] ?? 0),
                'multiKills3k' => (int) ($summary['kills_3k'] ?? 0),
                'multiKills4k' => (int) ($summary['kills_4k'] ?? 0),
                'multiKills5k' => (int) ($summary['kills_5k'] ?? 0),
                'rankSlug' => $rankSlug,
                'rankName' => $rankInfo['name'] ?? null,
                'tierColor' => $rankInfo['tierColor'] ?? null,
                'rankPoints' => is_array($session) && isset($session['rank_points']) ? (int) $session['rank_points'] : null,
                'rankPointsDelta' => is_array($session) && isset($session['rank_points_delta']) ? (int) $session['rank_points_delta'] : null,
                'beyondUser' => null,
            ];
        }

        usort($players, static function (array $a, array $b): int {
            $teamCmp = $a['team'] <=> $b['team'];
            if ($teamCmp !== 0) {
                return $teamCmp;
            }
            $killsCmp = $b['kills'] <=> $a['kills'];
            if ($killsCmp !== 0) {
                return $killsCmp;
            }

            return $a['deaths'] <=> $b['deaths'];
        });

        $rounds = [];
        $rawRounds = is_array($raw['rounds'] ?? null) ? $raw['rounds'] : [];
        foreach ($rawRounds as $round) {
            if (!is_array($round)) {
                continue;
            }
            $roundEndSlug = is_string($round['end_reason'] ?? null) ? $round['end_reason'] : '';
            $roundScores = is_array($round['scores'] ?? null)
                ? array_values(array_map(static fn (mixed $s): int => (int) $s, $round['scores']))
                : [];

            $roundPlayers = [];
            $rawRoundPlayers = is_array($round['player_summaries'] ?? null) ? $round['player_summaries'] : [];
            foreach ($rawRoundPlayers as $rp) {
                if (!is_array($rp)) {
                    continue;
                }
                $pid = strtolower(trim((string) ($rp['profile_id'] ?? '')));
                $opSlug = is_string($rp['operator'] ?? null) && $rp['operator'] !== '' ? $rp['operator'] : null;
                $opMeta = $opSlug !== null ? $this->lookupEntry($config, 'operators', $opSlug) : null;
                $roundPlayers[] = [
                    'profileId' => $pid,
                    'username' => $usernameById[$pid] ?? 'Spieler',
                    'operatorSlug' => $opSlug,
                    'operatorName' => $opSlug !== null
                        ? (is_string($opMeta['display'] ?? null) ? $opMeta['display'] : self::humanizeSlug($opSlug))
                        : null,
                    'operatorSide' => is_string($opMeta['side'] ?? null) ? $opMeta['side'] : null,
                    'kills' => (int) ($rp['kills'] ?? 0),
                    'deaths' => (int) ($rp['deaths'] ?? 0),
                    'assists' => (int) ($rp['assists'] ?? 0),
                    'headshots' => (int) ($rp['headshots'] ?? 0),
                    'outcome' => is_string($rp['outcome'] ?? null) ? $rp['outcome'] : '',
                    'clutch' => (int) ($rp['clutch'] ?? 0),
                ];
            }

            $rounds[] = [
                'index' => (int) ($round['index'] ?? count($rounds)),
                'winnerTeam' => isset($round['winner_team']) ? (int) $round['winner_team'] : null,
                'endReasonSlug' => $roundEndSlug,
                'endReasonName' => $this->lookupDisplay($config, 'round_end_reasons', $roundEndSlug),
                'scores' => $roundScores,
                'players' => $roundPlayers,
            ];
        }

        usort($rounds, static fn (array $a, array $b): int => $a['index'] <=> $b['index']);

        return [
            'matchId' => $matchId,
            'playlistSlug' => $playlistSlug,
            'playlistName' => $this->lookupDisplay($config, 'playlists', $playlistSlug),
            'modeSlug' => $modeSlug,
            'modeName' => $this->lookupDisplay($config, 'modes', $modeSlug),
            'mapSlug' => $mapSlug,
            'mapName' => $this->lookupDisplay($config, 'maps', $mapSlug),
            'datacenterSlug' => is_string($raw['datacenter'] ?? null) ? $raw['datacenter'] : null,
            'endReasonSlug' => $endReasonSlug,
            'endReasonName' => $this->lookupDisplay($config, 'end_game_reasons', $endReasonSlug),
            'scores' => $scores,
            'startedAt' => $startedAt,
            'endedAt' => $endedAt,
            'durationSeconds' => self::durationSeconds($startedAt, $endedAt),
            'players' => $players,
            'rounds' => $rounds,
        ];
    }

    /**
     * @param array<string, mixed> $detail
     * @param array<string, array{userId: string, displayName: string|null, avatarUrl: string|null}> $byAccountId
     * @return array<string, mixed>
     */
    private function attachBeyondPlayers(array $detail, array $byAccountId): array
    {
        if (!is_array($detail['players'] ?? null)) {
            return $detail;
        }

        foreach ($detail['players'] as $idx => $player) {
            if (!is_array($player)) {
                continue;
            }
            $pid = strtolower(trim((string) ($player['profileId'] ?? '')));
            $detail['players'][$idx]['beyondUser'] = $pid !== '' ? ($byAccountId[$pid] ?? null) : null;
        }

        return $detail;
    }

    private function validateMatchId(string $matchId): string
    {
        $matchId = strtolower(trim($matchId));
        if ($matchId === '' || preg_match(self::UUID_PATTERN, $matchId) !== 1) {
            throw new InvalidArgumentException('invalid_match_id');
        }

        return $matchId;
    }

    /**
     * @param list<array<string, mixed>> $beyondAccounts
     * @return array<string, array{userId: string, displayName: string|null, avatarUrl: string|null}>
     */
    private function indexBeyondAccounts(array $beyondAccounts): array
    {
        $indexed = [];
        foreach ($beyondAccounts as $account) {
            $accountId = strtolower(trim((string) ($account['accountId'] ?? '')));
            $userId = (string) ($account['userId'] ?? '');
            if ($accountId === '' || $userId === '') {
                continue;
            }

            $indexed[$accountId] = [
                'userId' => $userId,
                'displayName' => is_string($account['displayName'] ?? null) ? $account['displayName'] : null,
                'avatarUrl' => is_string($account['avatarUrl'] ?? null) ? $account['avatarUrl'] : null,
            ];
        }

        return $indexed;
    }

    /**
     * @param list<array<string, mixed>> $beyondAccounts
     */
    private function isMatchKnownForBeyondAccounts(string $matchId, array $beyondAccounts): bool
    {
        foreach ($beyondAccounts as $account) {
            $accountId = strtolower(trim((string) ($account['accountId'] ?? '')));
            if ($accountId === '') {
                continue;
            }

            $stats = $this->cache->read(self::SLUG, $accountId, 0);
            if ($stats === null) {
                continue;
            }

            $history = $stats['matchHistory'] ?? null;
            if (!is_array($history)) {
                continue;
            }

            foreach ($history as $match) {
                if (is_array($match) && strtolower((string) ($match['matchId'] ?? '')) === $matchId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function currentSeasonSlug(array $config): ?string
    {
        $constants = is_array($config['constants'] ?? null) ? $config['constants'] : [];
        $slugs = is_array($constants['slugs'] ?? null) ? $constants['slugs'] : [];

        return is_string($slugs['current_season'] ?? null) && $slugs['current_season'] !== ''
            ? $slugs['current_season']
            : null;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{slug: string, name: string, year: int|null, season: int|null, primaryColor: string|null, secondaryColor: string|null}
     */
    private function resolveSeasonInfo(string $slug, array $config): array
    {
        $entry = $this->lookupEntry($config, 'seasons', $slug);

        return [
            'slug' => $slug,
            'name' => is_string($entry['display'] ?? null) ? $entry['display'] : self::humanizeSlug($slug),
            'year' => isset($entry['year']) ? (int) $entry['year'] : null,
            'season' => isset($entry['season']) ? (int) $entry['season'] : null,
            'primaryColor' => is_string($entry['primary_color'] ?? null) ? $entry['primary_color'] : null,
            'secondaryColor' => is_string($entry['secondary_color'] ?? null) ? $entry['secondary_color'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function seasonSortOrder(string $slug, array $config): int
    {
        $entry = $this->lookupEntry($config, 'seasons', $slug);
        if (isset($entry['year'], $entry['season'])) {
            return ((int) $entry['year']) * 100 + ((int) $entry['season']);
        }
        if (is_string($entry['started_at'] ?? null)) {
            $ts = strtotime($entry['started_at']);
            if ($ts !== false) {
                return $ts;
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{name: string, tierSlug: string|null, tierName: string|null, tierColor: string|null, minPoints: int|null, maxPoints: int|null}
     */
    private function resolveRankInfo(string $rankSlug, array $config): array
    {
        $rank = $this->lookupEntry($config, 'ranks', $rankSlug);
        $tierSlug = is_string($rank['tier'] ?? null) ? $rank['tier'] : null;
        $tier = $tierSlug !== null ? $this->lookupEntry($config, 'rank_tiers', $tierSlug) : null;

        return [
            'name' => is_string($rank['display'] ?? null) ? $rank['display'] : self::humanizeSlug($rankSlug),
            'tierSlug' => $tierSlug,
            'tierName' => is_string($tier['display'] ?? null) ? $tier['display'] : ($tierSlug !== null ? self::humanizeSlug($tierSlug) : null),
            'tierColor' => is_string($tier['color'] ?? null) ? $tier['color'] : null,
            'minPoints' => isset($rank['min_points']) ? (int) $rank['min_points'] : null,
            'maxPoints' => isset($rank['max_points']) ? (int) $rank['max_points'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function lookupEntry(array $config, string $collection, string $slug): array
    {
        if ($slug === '' || !is_array($config[$collection] ?? null)) {
            return [];
        }

        $entry = $config[$collection][$slug] ?? null;

        return is_array($entry) ? $entry : [];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function lookupDisplay(array $config, string $collection, string $slug): string
    {
        $entry = $this->lookupEntry($config, $collection, $slug);
        if (is_string($entry['display'] ?? null) && $entry['display'] !== '') {
            return $entry['display'];
        }

        return self::humanizeSlug($slug);
    }

    /**
     * @param array<string, mixed> $profile
     */
    private static function resolveAvatarUrl(array $profile): ?string
    {
        $custom = $profile['avatar_url'] ?? null;
        if (is_string($custom) && trim($custom) !== '') {
            return trim($custom);
        }

        $userId = $profile['user_id'] ?? null;
        if (is_string($userId) && preg_match(self::UUID_PATTERN, trim($userId)) === 1) {
            return 'https://ubisoft-avatars.akamaized.net/' . strtolower(trim($userId)) . '/default_256_256.png';
        }

        return null;
    }

    private static function buildProfileUrl(string $username, string $profileId): string
    {
        return 'https://stats.cc/siege/' . rawurlencode($username) . '/' . rawurlencode($profileId);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function sumClutches(array $row, string $suffix): int
    {
        $total = 0;
        for ($i = 1; $i <= 5; $i++) {
            $total += (int) ($row["clutch_1v{$i}_{$suffix}"] ?? 0);
        }

        return $total;
    }

    private static function percentToRatio(mixed $value): float
    {
        if (!is_numeric($value)) {
            return 0.0;
        }
        $num = (float) $value;
        if ($num <= 0.0) {
            return 0.0;
        }

        return $num > 1.0 ? round($num / 100.0, 4) : round($num, 4);
    }

    private static function durationSeconds(?string $startedAt, ?string $endedAt): int
    {
        if ($startedAt === null || $endedAt === null) {
            return 0;
        }
        $start = strtotime($startedAt);
        $end = strtotime($endedAt);
        if ($start === false || $end === false || $end <= $start) {
            return 0;
        }

        return $end - $start;
    }

    private static function humanizeSlug(string $slug): string
    {
        if ($slug === '') {
            return '';
        }

        return ucwords(str_replace(['-', '_'], ' ', $slug));
    }

    private static function isoUtc(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function listOfMaps(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $result[] = $entry;
            }
        }

        return $result;
    }
}
