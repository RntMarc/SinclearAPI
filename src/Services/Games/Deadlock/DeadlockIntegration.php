<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Games\Deadlock;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Services\Games\GameStatsCache;
use Sinclear\Api\Services\Games\GameStatsIntegrationInterface;

/**
 * Deadlock-Integration (Valve) ueber die inoffizielle Deadlock API.
 *
 * Normalisierte Cache-Struktur pro Account:
 * {
 *   "accountId": "179673173",
 *   "rank": { "badge": 0, "rank": 0, "subrank": 0, "name": "Obscurus", "iconUrl": "...", "lastMatch": null },
 *   "heroStats": [
 *     { "heroId": 2, "heroName": "Seven", "heroIconUrl": "...", "matchesPlayed": 2, ... }
 *   ],
 *   "matchHistory": [
 *     { "matchId": 124029819, "heroId": 87, "heroName": "Nurse Harrow", "heroIconUrl": "...", ... }
 *   ],
 *   "syncedAt": "2026-10-25T14:00:00Z"
 * }
 *
 * Die Anzeigenamen und Bild-URLs stammen aus den Asset-Endpunkten der
 * Deadlock API. Sie werden in `_heroes.json`/`_ranks.json` (TTL 24 h) gecacht,
 * damit die rund 2 MB grosse Helden-Antwort nicht stuendlich geladen wird.
 * Ist der Asset-Abruf nicht verfuegbar, werden die Statistiken trotzdem
 * geschrieben; die Asset-Felder bleiben dann `null`.
 */
final readonly class DeadlockIntegration implements GameStatsIntegrationInterface
{
    public const string SLUG = 'deadlock';

    private const string STEAM_ID64_OFFSET = '76561197960265728';
    private const int MAX_MATCHES = 150;
    private const int MAX_MMR_HISTORY = 150;
    private const int ASSET_TTL = 86400;
    private const int MATCH_CACHE_TTL = 604800;

    public function __construct(
        private DeadlockClient $client,
        private GameStatsCache $cache,
        private LoggerInterface $logger,
    ) {}

    public function refreshAll(array $accounts): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $accountIds = array_values(array_unique(array_map(
            static fn (array $account): string => (string) $account['accountId'],
            $accounts,
        )));

        $heroAssets = $accounts === [] ? [] : $this->heroAssets();
        $rankAssets = $accounts === [] ? [] : $this->rankAssets();

        $ranks = [];
        $heroStats = [];

        if ($accountIds !== []) {
            try {
                foreach ($this->client->rankBatch($accountIds) as $row) {
                    $ranks[(string) ($row['account_id'] ?? '')] = $row;
                }
            } catch (DeadlockApiException $e) {
                // Load Shedding bricht den gesamten Lauf ab; andere Fehler
                // werden protokolliert, damit die uebrigen Daten noch in den
                // Cache geschrieben werden.
                if ($e->status === 503) {
                    throw $e;
                }

                $this->logger->warning('Deadlock rank batch unavailable', [
                    'status' => $e->status,
                    'accountCount' => count($accountIds),
                ]);
            }

            try {
                foreach ($this->client->heroStats($accountIds) as $row) {
                    $heroStats[(string) ($row['account_id'] ?? '')][] = $row;
                }
            } catch (DeadlockApiException $e) {
                if ($e->status === 503) {
                    throw $e;
                }

                $this->logger->warning('Deadlock hero stats batch unavailable', [
                    'status' => $e->status,
                    'accountCount' => count($accountIds),
                ]);
            }
        }

        foreach ($accounts as $account) {
            $accountId = (string) $account['accountId'];
            $matches = [];
            $mmrRows = [];

            try {
                $matches = $this->client->matchHistory($accountId);
            } catch (DeadlockApiException $e) {
                // Load Shedding bricht den gesamten Lauf ab; der naechste
                // Cron-Lauf versucht es erneut.
                if ($e->status === 503) {
                    throw $e;
                }

                $this->logger->warning('Deadlock match history unavailable', [
                    'accountId' => $accountId,
                    'status' => $e->status,
                ]);
            }

            try {
                $mmrRows = $this->client->mmrHistory($accountId);
            } catch (DeadlockApiException $e) {
                if ($e->status === 503) {
                    throw $e;
                }

                $this->logger->warning('Deadlock MMR history unavailable', [
                    'accountId' => $accountId,
                    'status' => $e->status,
                ]);
            }

            $this->cache->write(self::SLUG, $accountId, [
                'accountId' => $accountId,
                'rank' => $this->normalizeRank($ranks[$accountId] ?? null, $rankAssets),
                'heroStats' => array_map(
                    fn (array $row): array => $this->normalizeHeroStats($row, $heroAssets),
                    $heroStats[$accountId] ?? [],
                ),
                'matchHistory' => $this->normalizeMatchHistory($matches, $heroAssets),
                'mmrHistory' => $this->normalizeMmrHistory($mmrRows, $rankAssets),
                'syncedAt' => self::isoUtc($now),
            ]);
        }

        $this->cache->cleanScoped(self::SLUG, 'matches', self::MATCH_CACHE_TTL);

        $nextRefresh = $now->modify('+' . $this->cache->ttl() . ' seconds');
        $this->cache->writeMeta(self::SLUG, self::isoUtc($now), self::isoUtc($nextRefresh));

        $this->logger->info('Deadlock stats refreshed', [
            'accounts' => count($accounts),
        ]);
    }

    public function getCachedStats(string $accountId): ?array
    {
        return $this->cache->read(self::SLUG, $accountId);
    }

    public function getCacheMeta(): array
    {
        return $this->cache->meta(self::SLUG);
    }

    public function resolveProfile(string $input): array
    {
        $accountId = $this->validateAccountId($input);

        try {
            $profiles = $this->client->steamProfiles([$accountId], true);
        } catch (DeadlockApiException $e) {
            if ($e->status === 400) {
                throw new InvalidArgumentException('account_not_found');
            }

            // Rate-Limit, Load Shedding oder Netzwerkfehler: die ID ist nicht
            // als ungueltig zu werten, sondern die API ist gerade nicht
            // verfuegbar.
            throw new InvalidArgumentException('game_api_unavailable');
        }

        foreach ($profiles as $profile) {
            if ((string) ($profile['account_id'] ?? '') !== $accountId) {
                continue;
            }

            return [
                'accountId' => $accountId,
                'displayName' => isset($profile['personaname']) ? (string) $profile['personaname'] : null,
                'avatarUrl' => isset($profile['avatarfull'])
                    ? (string) $profile['avatarfull']
                    : (isset($profile['avatar']) ? (string) $profile['avatar'] : null),
                'profile' => [
                    'steamId64' => self::steamId64($accountId),
                    'profileUrl' => isset($profile['profileurl']) ? (string) $profile['profileurl'] : null,
                ],
            ];
        }

        throw new InvalidArgumentException('account_not_found');
    }

    public function isPushBased(): bool
    {
        return false;
    }

    /**
     * Laedt detaillierte Match-Metadaten (Scoreboard, Team-Werte, Item-Builds)
     * on-demand mit langem Cache. Es werden nur Matches ausgeliefert, die
     * bereits gecacht sind oder in den Statistiken eines Beyond-Accounts
     * vorkommen.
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

        try {
            $raw = $this->client->matchMetadata($matchId);
        } catch (DeadlockApiException $e) {
            if ($e->status === 404) {
                return null;
            }

            throw $e;
        }

        if ($raw === []) {
            return null;
        }

        $heroAssets = $this->heroAssets();
        $rankAssets = $this->rankAssets();
        $itemAssets = $this->itemAssets();

        $normalized = $this->normalizeMatchDetail($matchId, $raw, $heroAssets, $rankAssets, $itemAssets);
        if ($normalized === null) {
            return null;
        }

        $this->cache->writeScoped(self::SLUG, 'matches', $matchId, $normalized);

        return $this->attachBeyondPlayers($normalized, $byAccountId);
    }

    /**
     * Validiert und normalisiert die SteamID3/Account-ID.
     */
    private function validateAccountId(string $accountId): string
    {
        $accountId = trim($accountId);

        if ($accountId === '' || !ctype_digit($accountId) || strlen($accountId) > 10) {
            throw new InvalidArgumentException('invalid_account_id');
        }

        $value = (int) $accountId;
        if ($value < 1 || $value > 4294967295) {
            throw new InvalidArgumentException('invalid_account_id');
        }

        return (string) $value;
    }

    private function validateMatchId(string $matchId): string
    {
        $matchId = trim($matchId);
        if ($matchId === '' || !ctype_digit($matchId) || strlen($matchId) > 20) {
            throw new InvalidArgumentException('invalid_match_id');
        }

        return ltrim($matchId, '0') !== '' ? ltrim($matchId, '0') : '0';
    }

    /**
     * @param list<array<string, mixed>> $beyondAccounts
     * @return array<string, array{userId: string, displayName: string|null, avatarUrl: string|null}>
     */
    private function indexBeyondAccounts(array $beyondAccounts): array
    {
        $indexed = [];
        foreach ($beyondAccounts as $account) {
            $accountId = (string) ($account['accountId'] ?? '');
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
     * Prueft, ob eine Match-ID in den gecachten Statistiken mindestens eines
     * verknuepften Beyond-Accounts vorkommt (Schutz vor Scraping fremder Matches).
     *
     * @param list<array<string, mixed>> $beyondAccounts
     */
    private function isMatchKnownForBeyondAccounts(string $matchId, array $beyondAccounts): bool
    {
        foreach ($beyondAccounts as $account) {
            $accountId = (string) ($account['accountId'] ?? '');
            if ($accountId === '') {
                continue;
            }

            $stats = $this->cache->read(self::SLUG, $accountId);
            if ($stats === null) {
                continue;
            }

            $rank = $stats['rank'] ?? null;
            if (is_array($rank)) {
                $lastMatch = $rank['lastMatch'] ?? null;
                if (is_array($lastMatch) && (string) ($lastMatch['matchId'] ?? '') === $matchId) {
                    return true;
                }
            }

            $history = $stats['matchHistory'] ?? null;
            if (is_array($history)) {
                foreach ($history as $match) {
                    if (is_array($match) && (string) ($match['matchId'] ?? '') === $matchId) {
                        return true;
                    }
                }
            }

            $mmr = $stats['mmrHistory'] ?? null;
            if (is_array($mmr)) {
                foreach ($mmr as $entry) {
                    if (is_array($entry) && (string) ($entry['matchId'] ?? '') === $matchId) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, array{name: string|null, iconUrl: string|null, cardUrl: string|null, role: string|null, tags: list<string>}>
     */
    private function heroAssets(): array
    {
        $cached = $this->readHeroAuxAssets();
        if ($cached !== []) {
            return $cached;
        }

        try {
            $rows = $this->client->heroAssets();
        } catch (DeadlockApiException $e) {
            $this->logger->warning('Deadlock hero assets unavailable', [
                'status' => $e->status,
            ]);

            return [];
        }

        $assets = [];
        foreach ($rows as $row) {
            $heroId = (int) ($row['id'] ?? 0);
            if ($heroId <= 0) {
                continue;
            }

            $images = is_array($row['images'] ?? null) ? $row['images'] : [];
            $description = is_array($row['description'] ?? null) ? $row['description'] : [];
            $rawTags = is_array($row['tags'] ?? null) ? $row['tags'] : [];
            $tags = [];
            foreach ($rawTags as $tag) {
                if (is_string($tag) && trim($tag) !== '') {
                    $tags[] = trim($tag);
                }
            }

            $role = is_string($description['role'] ?? null) && trim($description['role']) !== ''
                ? trim($description['role'])
                : (is_string($row['hero_type'] ?? null) && trim($row['hero_type']) !== ''
                    ? trim($row['hero_type'])
                    : null);

            $assets[$heroId] = [
                'name' => is_string($row['name'] ?? null) ? $row['name'] : null,
                'iconUrl' => self::firstString($images, ['icon_image_small', 'icon_hero_card']),
                'cardUrl' => self::firstString($images, ['icon_hero_card', 'icon_hero_card_webp', 'icon_image_small']),
                'role' => $role,
                'tags' => array_values(array_unique($tags)),
            ];
        }

        if ($assets === []) {
            $this->logger->warning('Deadlock hero assets empty');

            return [];
        }

        $this->cache->writeAux(self::SLUG, 'heroes', $assets);

        return $assets;
    }

    /**
     * @return array<int, array{name: string|null, iconUrl: string|null}>
     */
    private function rankAssets(): array
    {
        $cached = $this->readAuxAssets('ranks');
        if ($cached !== []) {
            return $cached;
        }

        try {
            $rows = $this->client->rankAssets();
        } catch (DeadlockApiException $e) {
            $this->logger->warning('Deadlock rank assets unavailable', [
                'status' => $e->status,
            ]);

            return [];
        }

        $assets = [];
        foreach ($rows as $row) {
            $tier = (int) ($row['tier'] ?? -1);
            if ($tier < 0) {
                continue;
            }

            $images = is_array($row['images'] ?? null) ? $row['images'] : [];
            $assets[$tier] = [
                'name' => is_string($row['name'] ?? null) ? $row['name'] : null,
                'iconUrl' => self::firstString($images, ['large', 'small']),
            ];
        }

        if ($assets === []) {
            $this->logger->warning('Deadlock rank assets empty');

            return [];
        }

        $this->cache->writeAux(self::SLUG, 'ranks', $assets);

        return $assets;
    }

    /**
     * @return array<int, array{name: string|null, iconUrl: string|null, slotType: string|null, tier: int|null, cost: int|null, type: string|null}>
     */
    private function itemAssets(): array
    {
        $cached = $this->readItemAuxAssets();
        if ($cached !== []) {
            return $cached;
        }

        try {
            $rows = $this->client->itemAssets();
        } catch (DeadlockApiException $e) {
            $this->logger->warning('Deadlock item assets unavailable', [
                'status' => $e->status,
            ]);

            return [];
        }

        $assets = [];
        foreach ($rows as $row) {
            $itemId = (int) ($row['id'] ?? 0);
            if ($itemId <= 0) {
                continue;
            }

            $slotType = is_string($row['item_slot_type'] ?? null) && $row['item_slot_type'] !== ''
                ? strtolower($row['item_slot_type'])
                : null;
            $type = is_string($row['type'] ?? null) && $row['type'] !== ''
                ? strtolower($row['type'])
                : null;

            $assets[$itemId] = [
                'name' => is_string($row['name'] ?? null) ? $row['name'] : null,
                'iconUrl' => self::firstString($row, [
                    'shop_image_small_webp',
                    'shop_image_webp',
                    'shop_image_small',
                    'shop_image',
                    'image_webp',
                    'image',
                ]),
                'slotType' => $slotType,
                'tier' => isset($row['item_tier']) ? (int) $row['item_tier'] : null,
                'cost' => isset($row['cost']) ? (int) $row['cost'] : null,
                'type' => $type,
            ];
        }

        if ($assets === []) {
            $this->logger->warning('Deadlock item assets empty');

            return [];
        }

        $this->cache->writeAux(self::SLUG, 'items', $assets);

        return $assets;
    }

    /**
     * @return array<int, array{name: string|null, iconUrl: string|null, cardUrl: string|null, role: string|null, tags: list<string>}>
     */
    private function readHeroAuxAssets(): array
    {
        $cached = $this->cache->readAux(self::SLUG, 'heroes', self::ASSET_TTL);
        if ($cached === null) {
            return [];
        }

        $assets = [];
        foreach ($cached as $key => $asset) {
            if (!is_array($asset)) {
                continue;
            }

            $id = (int) $key;
            if ($id < 0) {
                continue;
            }

            $rawTags = is_array($asset['tags'] ?? null) ? $asset['tags'] : [];
            $tags = [];
            foreach ($rawTags as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $tags[] = $tag;
                }
            }

            $assets[$id] = [
                'name' => is_string($asset['name'] ?? null) ? $asset['name'] : null,
                'iconUrl' => is_string($asset['iconUrl'] ?? null) ? $asset['iconUrl'] : null,
                'cardUrl' => is_string($asset['cardUrl'] ?? null) ? $asset['cardUrl'] : null,
                'role' => is_string($asset['role'] ?? null) ? $asset['role'] : null,
                'tags' => $tags,
            ];
        }

        return $assets;
    }

    /**
     * @return array<int, array{name: string|null, iconUrl: string|null, slotType: string|null, tier: int|null, cost: int|null, type: string|null}>
     */
    private function readItemAuxAssets(): array
    {
        $cached = $this->cache->readAux(self::SLUG, 'items', self::ASSET_TTL);
        if ($cached === null) {
            return [];
        }

        $assets = [];
        foreach ($cached as $key => $asset) {
            if (!is_array($asset)) {
                continue;
            }

            $id = (int) $key;
            if ($id <= 0) {
                continue;
            }

            $assets[$id] = [
                'name' => is_string($asset['name'] ?? null) ? $asset['name'] : null,
                'iconUrl' => is_string($asset['iconUrl'] ?? null) ? $asset['iconUrl'] : null,
                'slotType' => is_string($asset['slotType'] ?? null) ? $asset['slotType'] : null,
                'tier' => isset($asset['tier']) ? (int) $asset['tier'] : null,
                'cost' => isset($asset['cost']) ? (int) $asset['cost'] : null,
                'type' => is_string($asset['type'] ?? null) ? $asset['type'] : null,
            ];
        }

        return $assets;
    }

    /**
     * @return array<int, array{name: string|null, iconUrl: string|null}>
     */
    private function readAuxAssets(string $name): array
    {
        $cached = $this->cache->readAux(self::SLUG, $name, self::ASSET_TTL);
        if ($cached === null) {
            return [];
        }

        $assets = [];
        foreach ($cached as $key => $asset) {
            if (!is_array($asset)) {
                continue;
            }

            $id = (int) $key;
            if ($id < 0) {
                continue;
            }

            $assets[$id] = [
                'name' => is_string($asset['name'] ?? null) ? $asset['name'] : null,
                'iconUrl' => is_string($asset['iconUrl'] ?? null) ? $asset['iconUrl'] : null,
            ];
        }

        return $assets;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $keys
     */
    private static function firstString(array $values, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $values[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $row
     * @param array<int, array{name: string|null, iconUrl: string|null}> $rankAssets
     * @return array<string, mixed>|null
     */
    private function normalizeRank(?array $row, array $rankAssets): ?array
    {
        if ($row === null) {
            return null;
        }

        $lastMatch = $row['last_match'] ?? null;
        $tier = (int) ($row['rank'] ?? 0);
        $asset = $rankAssets[$tier] ?? null;

        return [
            'badge' => (int) ($row['badge'] ?? 0),
            'rank' => $tier,
            'subrank' => (int) ($row['subrank'] ?? 0),
            'name' => $asset['name'] ?? null,
            'iconUrl' => $asset['iconUrl'] ?? null,
            'lastMatch' => is_array($lastMatch) ? [
                'matchId' => isset($lastMatch['match_id']) ? (string) $lastMatch['match_id'] : null,
                'startTime' => isset($lastMatch['start_time']) && (int) $lastMatch['start_time'] > 0
                    ? self::isoUtc((new DateTimeImmutable('@' . (int) $lastMatch['start_time']))->setTimezone(new DateTimeZone('UTC')))
                    : null,
            ] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array{name: string|null, iconUrl: string|null, cardUrl: string|null, role: string|null, tags: list<string>}> $heroAssets
     * @return array<string, mixed>
     */
    private function normalizeHeroStats(array $row, array $heroAssets): array
    {
        $matchesPlayed = (int) ($row['matches_played'] ?? 0);
        $wins = (int) ($row['wins'] ?? 0);
        $heroId = (int) ($row['hero_id'] ?? 0);
        $asset = $heroAssets[$heroId] ?? null;

        return [
            'heroId' => $heroId,
            'heroName' => $asset['name'] ?? null,
            'heroIconUrl' => $asset['iconUrl'] ?? null,
            'heroCardUrl' => $asset['cardUrl'] ?? null,
            'heroRole' => $asset['role'] ?? null,
            'heroTags' => $asset['tags'] ?? [],
            'matchesPlayed' => $matchesPlayed,
            'wins' => $wins,
            'losses' => max(0, $matchesPlayed - $wins),
            'winRate' => $matchesPlayed > 0 ? round($wins / $matchesPlayed, 4) : 0.0,
            'lastPlayed' => isset($row['last_played']) && (int) $row['last_played'] > 0
                ? self::isoUtc((new DateTimeImmutable('@' . (int) $row['last_played']))->setTimezone(new DateTimeZone('UTC')))
                : null,
            'timePlayedSeconds' => (int) ($row['time_played'] ?? 0),
            'endingLevel' => isset($row['ending_level']) ? (float) $row['ending_level'] : null,
            'kills' => (int) ($row['kills'] ?? 0),
            'deaths' => (int) ($row['deaths'] ?? 0),
            'assists' => (int) ($row['assists'] ?? 0),
            'killsPerMin' => isset($row['kills_per_min']) ? (float) $row['kills_per_min'] : null,
            'deathsPerMin' => isset($row['deaths_per_min']) ? (float) $row['deaths_per_min'] : null,
            'assistsPerMin' => isset($row['assists_per_min']) ? (float) $row['assists_per_min'] : null,
            'networthPerMin' => isset($row['networth_per_min']) ? (float) $row['networth_per_min'] : null,
            'lastHitsPerMin' => isset($row['last_hits_per_min']) ? (float) $row['last_hits_per_min'] : null,
            'deniesPerMin' => isset($row['denies_per_min']) ? (float) $row['denies_per_min'] : null,
            'damagePerMin' => isset($row['damage_per_min']) ? (float) $row['damage_per_min'] : null,
            'damageTakenPerMin' => isset($row['damage_taken_per_min']) ? (float) $row['damage_taken_per_min'] : null,
            'accuracy' => isset($row['accuracy']) ? (float) $row['accuracy'] : null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $matches
     * @param array<int, array{name: string|null, iconUrl: string|null, cardUrl: string|null, role: string|null, tags: list<string>}> $heroAssets
     * @return list<array<string, mixed>>
     */
    private function normalizeMatchHistory(array $matches, array $heroAssets): array
    {
        usort(
            $matches,
            static fn (array $a, array $b): int => (int) ($b['start_time'] ?? 0) <=> (int) ($a['start_time'] ?? 0),
        );

        $matches = array_slice($matches, 0, self::MAX_MATCHES);

        return array_map(static function (array $match) use ($heroAssets): array {
            $startTime = (int) ($match['start_time'] ?? 0);
            $heroId = (int) ($match['hero_id'] ?? 0);
            $asset = $heroAssets[$heroId] ?? null;

            return [
                'matchId' => isset($match['match_id']) ? (string) $match['match_id'] : null,
                'heroId' => $heroId,
                'heroName' => $asset['name'] ?? null,
                'heroIconUrl' => $asset['iconUrl'] ?? null,
                'heroLevel' => (int) ($match['hero_level'] ?? 0),
                'startTime' => $startTime > 0
                    ? self::isoUtc((new DateTimeImmutable('@' . $startTime))->setTimezone(new DateTimeZone('UTC')))
                    : null,
                'gameMode' => (int) ($match['game_mode'] ?? 0),
                'matchMode' => (int) ($match['match_mode'] ?? 0),
                'playerTeam' => (int) ($match['player_team'] ?? 0),
                'kills' => (int) ($match['player_kills'] ?? 0),
                'deaths' => (int) ($match['player_deaths'] ?? 0),
                'assists' => (int) ($match['player_assists'] ?? 0),
                'netWorth' => (int) ($match['net_worth'] ?? 0),
                'lastHits' => (int) ($match['last_hits'] ?? 0),
                'denies' => (int) ($match['denies'] ?? 0),
                'matchDurationSeconds' => (int) ($match['match_duration_s'] ?? 0),
                'matchResult' => (int) ($match['match_result'] ?? 0),
                'playerMatchOutcome' => (int) ($match['player_match_outcome'] ?? 0),
                'abandonedTimeSeconds' => (int) ($match['abandoned_time_s'] ?? 0),
            ];
        }, $matches);
    }

    /**
     * Normalisiert den MMR- und Rangverlauf (chronologisch aufsteigend,
     * hoechstens MAX_MMR_HISTORY juengste Eintraege).
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, array{name: string|null, iconUrl: string|null}> $rankAssets
     * @return list<array<string, mixed>>
     */
    private function normalizeMmrHistory(array $rows, array $rankAssets): array
    {
        usort(
            $rows,
            static fn (array $a, array $b): int => (int) ($a['start_time'] ?? 0) <=> (int) ($b['start_time'] ?? 0),
        );

        if (count($rows) > self::MAX_MMR_HISTORY) {
            $rows = array_slice($rows, -self::MAX_MMR_HISTORY);
        }

        return array_map(static function (array $row) use ($rankAssets): array {
            $startTime = (int) ($row['start_time'] ?? 0);
            if (isset($row['division'])) {
                $tier = (int) $row['division'];
                $subrank = (int) ($row['division_tier'] ?? $row['subrank'] ?? 0);
                $badge = (int) ($row['rank'] ?? $row['badge'] ?? ($tier * 10 + $subrank));
            } else {
                $tier = (int) ($row['rank'] ?? 0);
                $subrank = (int) ($row['subrank'] ?? 0);
                $badge = (int) ($row['badge'] ?? ($tier * 10 + $subrank));
            }

            $asset = $rankAssets[$tier] ?? null;

            return [
                'matchId' => isset($row['match_id']) ? (string) $row['match_id'] : null,
                'startTime' => $startTime > 0
                    ? self::isoUtc((new DateTimeImmutable('@' . $startTime))->setTimezone(new DateTimeZone('UTC')))
                    : null,
                'playerScore' => isset($row['player_score']) ? round((float) $row['player_score'], 2) : null,
                'badge' => $badge,
                'rank' => $tier,
                'subrank' => $subrank,
                'name' => $asset['name'] ?? null,
                'iconUrl' => $asset['iconUrl'] ?? null,
            ];
        }, $rows);
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<int, array{name: string|null, iconUrl: string|null, cardUrl: string|null, role: string|null, tags: list<string>}> $heroAssets
     * @param array<int, array{name: string|null, iconUrl: string|null}> $rankAssets
     * @param array<int, array{name: string|null, iconUrl: string|null, slotType: string|null, tier: int|null, cost: int|null, type: string|null}> $itemAssets
     * @return array<string, mixed>|null
     */
    private function normalizeMatchDetail(
        string $matchId,
        array $raw,
        array $heroAssets,
        array $rankAssets,
        array $itemAssets,
    ): ?array {
        $info = is_array($raw['match_info'] ?? null) ? $raw['match_info'] : $raw;
        $rawPlayers = is_array($info['players'] ?? null) ? $info['players'] : [];
        if ($rawPlayers === [] && !isset($info['match_id'])) {
            return null;
        }

        $startTime = (int) ($info['start_time'] ?? 0);
        $duration = (int) ($info['duration_s'] ?? $info['match_duration_s'] ?? $info['duration'] ?? 0);
        $winningTeam = isset($info['winning_team']) ? (int) $info['winning_team'] : null;
        $avgBadge0 = isset($info['average_badge_team0']) ? (int) $info['average_badge_team0'] : null;
        $avgBadge1 = isset($info['average_badge_team1']) ? (int) $info['average_badge_team1'] : null;

        $players = [];
        $teamTotals = [
            0 => ['kills' => 0, 'deaths' => 0, 'assists' => 0, 'netWorth' => 0, 'playerDamage' => 0, 'objDamage' => 0],
            1 => ['kills' => 0, 'deaths' => 0, 'assists' => 0, 'netWorth' => 0, 'playerDamage' => 0, 'objDamage' => 0],
        ];

        foreach ($rawPlayers as $rawPlayer) {
            if (!is_array($rawPlayer)) {
                continue;
            }

            $player = $this->normalizeMatchPlayer($rawPlayer, $heroAssets, $itemAssets);
            $players[] = $player;

            $team = (int) $player['team'];
            if (isset($teamTotals[$team])) {
                $teamTotals[$team]['kills'] += (int) $player['kills'];
                $teamTotals[$team]['deaths'] += (int) $player['deaths'];
                $teamTotals[$team]['assists'] += (int) $player['assists'];
                $teamTotals[$team]['netWorth'] += (int) $player['netWorth'];
                $teamTotals[$team]['playerDamage'] += (int) $player['playerDamage'];
                $teamTotals[$team]['objDamage'] += (int) $player['objDamage'];
            }
        }

        return [
            'matchId' => isset($info['match_id']) ? (string) $info['match_id'] : $matchId,
            'startTime' => $startTime > 0
                ? self::isoUtc((new DateTimeImmutable('@' . $startTime))->setTimezone(new DateTimeZone('UTC')))
                : null,
            'durationSeconds' => $duration,
            'gameMode' => (int) ($info['game_mode'] ?? 0),
            'matchMode' => (int) ($info['match_mode'] ?? 0),
            'winningTeam' => $winningTeam,
            'teams' => [
                $this->buildTeamSummary(0, $teamTotals[0], $avgBadge0, $rankAssets),
                $this->buildTeamSummary(1, $teamTotals[1], $avgBadge1, $rankAssets),
            ],
            'players' => $players,
        ];
    }

    /**
     * @param array{kills: int, deaths: int, assists: int, netWorth: int, playerDamage: int, objDamage: int} $totals
     * @param array<int, array{name: string|null, iconUrl: string|null}> $rankAssets
     * @return array<string, mixed>
     */
    private function buildTeamSummary(int $team, array $totals, ?int $avgBadge, array $rankAssets): array
    {
        $tier = $avgBadge !== null && $avgBadge > 0 ? intdiv($avgBadge, 10) : null;
        $subrank = $avgBadge !== null && $avgBadge > 0 ? $avgBadge % 10 : null;
        $asset = $tier !== null ? ($rankAssets[$tier] ?? null) : null;

        return [
            'team' => $team,
            'kills' => $totals['kills'],
            'deaths' => $totals['deaths'],
            'assists' => $totals['assists'],
            'netWorth' => $totals['netWorth'],
            'playerDamage' => $totals['playerDamage'],
            'objDamage' => $totals['objDamage'],
            'averageBadge' => $avgBadge,
            'averageRank' => $tier,
            'averageSubrank' => $subrank,
            'averageRankName' => $asset['name'] ?? null,
            'averageRankIconUrl' => $asset['iconUrl'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array{name: string|null, iconUrl: string|null, cardUrl: string|null, role: string|null, tags: list<string>}> $heroAssets
     * @param array<int, array{name: string|null, iconUrl: string|null, slotType: string|null, tier: int|null, cost: int|null, type: string|null}> $itemAssets
     * @return array<string, mixed>
     */
    private function normalizeMatchPlayer(array $row, array $heroAssets, array $itemAssets): array
    {
        $heroId = (int) ($row['hero_id'] ?? 0);
        $hero = $heroAssets[$heroId] ?? null;

        // Einige Endpunkte liefern detaillierte Stats im letzten Element von `stats[]`.
        $finalStat = [];
        if (is_array($row['stats'] ?? null) && $row['stats'] !== []) {
            $last = end($row['stats']);
            if (is_array($last)) {
                $finalStat = $last;
            }
        }

        $playerDamage = (int) ($row['player_damage'] ?? $finalStat['player_damage'] ?? 0);
        $objDamage = (int) ($row['boss_damage'] ?? $row['obj_damage'] ?? $finalStat['boss_damage'] ?? 0);
        $healing = (int) ($row['player_healing'] ?? $row['healing'] ?? $finalStat['player_healing'] ?? 0);
        $damageTaken = (int) ($row['player_damage_taken'] ?? $row['damage_taken'] ?? $finalStat['player_damage_taken'] ?? 0);
        $shotsHit = (int) ($row['shots_hit'] ?? $finalStat['shots_hit'] ?? 0);
        $shotsMissed = (int) ($row['shots_missed'] ?? $finalStat['shots_missed'] ?? 0);
        $heroLevel = (int) ($row['hero_level'] ?? $row['level'] ?? $finalStat['level'] ?? 0);

        $rawItems = is_array($row['items'] ?? null) ? $row['items'] : [];

        return [
            'accountId' => isset($row['account_id']) ? (string) $row['account_id'] : '',
            'beyondUserId' => null,
            'beyondDisplayName' => null,
            'beyondAvatarUrl' => null,
            'team' => (int) ($row['team'] ?? $row['player_team'] ?? 0),
            'heroId' => $heroId,
            'heroName' => $hero['name'] ?? null,
            'heroIconUrl' => $hero['iconUrl'] ?? null,
            'heroLevel' => $heroLevel,
            'kills' => (int) ($row['kills'] ?? $row['player_kills'] ?? 0),
            'deaths' => (int) ($row['deaths'] ?? $row['player_deaths'] ?? 0),
            'assists' => (int) ($row['assists'] ?? $row['player_assists'] ?? 0),
            'netWorth' => (int) ($row['net_worth'] ?? $finalStat['net_worth'] ?? 0),
            'lastHits' => (int) ($row['last_hits'] ?? $finalStat['creep_kills'] ?? 0),
            'denies' => (int) ($row['denies'] ?? $finalStat['denies'] ?? 0),
            'playerDamage' => $playerDamage,
            'objDamage' => $objDamage,
            'healing' => $healing,
            'damageTaken' => $damageTaken,
            'shotsHit' => $shotsHit,
            'shotsMissed' => $shotsMissed,
            'assignedLane' => isset($row['assigned_lane']) ? (int) $row['assigned_lane'] : null,
            'abandonedTimeSeconds' => (int) ($row['abandon_match_time_s'] ?? $row['abandoned_time_s'] ?? 0),
            'items' => $this->normalizeMatchItems($rawItems, $itemAssets),
        ];
    }

    /**
     * Extrahiert Shop-Upgrades aus der Item-Liste eines Match-Spielers.
     *
     * @param array<array-key, mixed> $rawItems
     * @param array<int, array{name: string|null, iconUrl: string|null, slotType: string|null, tier: int|null, cost: int|null, type: string|null}> $itemAssets
     * @return list<array<string, mixed>>
     */
    private function normalizeMatchItems(array $rawItems, array $itemAssets): array
    {
        $items = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }

            $itemId = (int) ($rawItem['item_id'] ?? 0);
            if ($itemId <= 0) {
                continue;
            }

            $asset = $itemAssets[$itemId] ?? null;
            // Nur Shop-Upgrades behalten, wenn Item-Assets bekannt sind
            // (Faehigkeiten und Basiswaffen herausfiltern).
            if ($asset !== null && $asset['type'] !== null && $asset['type'] !== 'upgrade' && $asset['slotType'] === null) {
                continue;
            }

            $soldAt = (int) ($rawItem['sold_time_s'] ?? 0);
            $purchasedAt = (int) ($rawItem['game_time_s'] ?? $rawItem['time_acquired'] ?? 0);

            $items[] = [
                'itemId' => $itemId,
                'name' => $asset['name'] ?? null,
                'iconUrl' => $asset['iconUrl'] ?? null,
                'slotType' => $asset['slotType'] ?? null,
                'tier' => $asset['tier'] ?? null,
                'cost' => $asset['cost'] ?? null,
                'purchasedAtSeconds' => $purchasedAt,
                'soldAtSeconds' => $soldAt > 0 ? $soldAt : null,
                'sold' => $soldAt > 0,
            ];
        }

        usort(
            $items,
            static fn (array $a, array $b): int => (int) $a['purchasedAtSeconds'] <=> (int) $b['purchasedAtSeconds'],
        );

        return $items;
    }

    /**
     * Ergaenzt aktuelle Beyond-Nutzerdaten dynamisch auf ein gecachtes Match.
     *
     * @param array<string, mixed> $detail
     * @param array<string, array{userId: string, displayName: string|null, avatarUrl: string|null}> $byAccountId
     * @return array<string, mixed>
     */
    private function attachBeyondPlayers(array $detail, array $byAccountId): array
    {
        if (!is_array($detail['players'] ?? null)) {
            return $detail;
        }

        $players = [];
        foreach ($detail['players'] as $player) {
            if (!is_array($player)) {
                continue;
            }

            $accountId = (string) ($player['accountId'] ?? '');
            $beyond = $byAccountId[$accountId] ?? null;
            $player['beyondUserId'] = $beyond['userId'] ?? null;
            $player['beyondDisplayName'] = $beyond['displayName'] ?? null;
            $player['beyondAvatarUrl'] = $beyond['avatarUrl'] ?? null;
            $players[] = $player;
        }

        $detail['players'] = $players;

        return $detail;
    }

    private static function isoUtc(DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function steamId64(string $accountId): string
    {
        if (!ctype_digit($accountId)) {
            return '';
        }

        return (string) ((int) $accountId + (int) self::STEAM_ID64_OFFSET);
    }
}
