<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Games\Siege;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Application\Settings;

/**
 * Schlanker HTTP-Client fuer die stats.cc Rainbow Six Siege v2 API.
 *
 * - Sendet `x-api-key` auf jedem Request
 * - Verfolgt `x-quota-*`-Header ueber {@see SiegeQuotaGuard}
 * - Respektiert `RateLimit-*`-Header (Pacing fuer Sandbox 1 req/s bzw. Free 2 req/s)
 * - Wiederholt transiente Fehler (`429 rate_limited`, `5xx`) bis zu 2x, aber
 *   niemals `429 quota_exceeded`
 */
final class SiegeClient
{
    private const string USER_AGENT = 'SinclearBeyondAPI/2.0 (https://sinclear.app)';
    private const int HTTP_TIMEOUT = 15;
    private const int MAX_ATTEMPTS = 3;
    public const int MAX_BATCH_IDS = 10;

    private readonly Client $httpClient;
    private readonly string $baseUrl;
    private readonly string $apiKey;

    /** @var callable(int): void */
    private $sleeper;

    private ?int $lastRateLimitRemaining = null;
    private float $nextAllowedRequestAt = 0.0;

    /**
     * @param (callable(int): void)|null $sleeper Optionaler Sleep-Callback (Mikrosekunden) fuer Tests
     */
    public function __construct(
        Settings $settings,
        private readonly LoggerInterface $logger,
        private readonly SiegeQuotaGuard $quotaGuard,
        ?Client $httpClient = null,
        ?callable $sleeper = null,
    ) {
        $games = $settings->games;
        $this->baseUrl = rtrim((string) ($games['siege_base_url'] ?? 'https://api.stats.cc/siege'), '/');
        $this->apiKey = trim((string) ($games['siege_api_key'] ?? ''));
        $this->httpClient = $httpClient ?? new Client([
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'application/json',
            ],
        ]);
        $this->sleeper = $sleeper ?? static function (int $microseconds): void {
            if ($microseconds > 0) {
                usleep($microseconds);
            }
        };
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Spiel-Stammdaten (Seasons, Ranks, Operators, Maps, Playlists, Modes).
     * Zaehlt NICHT gegen die Quota.
     *
     * @return array<string, mixed>
     */
    public function config(string $locale = 'de'): array
    {
        $data = $this->requestJson(
            method: 'GET',
            path: '/v2/config',
            countsAgainstQuota: false,
            extraHeaders: ['x-locale' => $locale],
        );

        /** @var array<string, mixed> $result */
        $result = array_is_list($data) ? [] : $data;

        return $result;
    }

    /**
     * Vollprofil anhand von Plattform und aktuellem Benutzernamen.
     *
     * @return array<string, mixed>|null null bei 404 unknown_profile
     */
    public function profileByUsername(string $username, string $platform = 'pc'): ?array
    {
        try {
            $data = $this->requestJson(
                method: 'GET',
                path: '/v2/profiles/' . rawurlencode($platform) . '/' . rawurlencode($username),
                query: ['increment_views' => 'false'],
            );
        } catch (SiegeApiException $e) {
            if ($e->status === 404) {
                return null;
            }

            throw $e;
        }

        if (array_is_list($data)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Vollprofil anhand der Profile-UUID.
     *
     * @return array<string, mixed>|null null bei 404 unknown_profile
     */
    public function profileById(string $profileId): ?array
    {
        try {
            $data = $this->requestJson(
                method: 'GET',
                path: '/v2/profiles/' . rawurlencode($profileId),
                query: ['increment_views' => 'false'],
            );
        } catch (SiegeApiException $e) {
            if ($e->status === 404) {
                return null;
            }

            throw $e;
        }

        if (array_is_list($data)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Laedt bis zu 10 Vollprofile in einem einzigen Request (1 Quota-Einheit).
     *
     * @param list<string> $profileIds 1 bis 10 Profile-UUIDs
     * @return list<array<string, mixed>>
     */
    public function profilesBatch(array $profileIds): array
    {
        if ($profileIds === []) {
            return [];
        }

        $data = $this->requestJson(
            method: 'POST',
            path: '/v2/profiles/batch',
            jsonBody: ['profile_ids' => array_slice($profileIds, 0, self::MAX_BATCH_IDS)],
        );

        return array_values(array_filter($data, static fn (mixed $entry): bool => is_array($entry)));
    }

    /**
     * Match-History eines Profils (juengste zuerst, max. 20 pro Seite).
     *
     * @return list<array<string, mixed>>
     */
    public function profileMatches(string $profileId, ?string $after = null, int $limit = 20): array
    {
        $query = ['limit' => (string) max(1, min(20, $limit))];
        if ($after !== null && $after !== '') {
            $query['after'] = $after;
        }

        $data = $this->requestJson(
            method: 'GET',
            path: '/v2/profiles/' . rawurlencode($profileId) . '/matches',
            query: $query,
        );

        return array_values(array_filter($data, static fn (mixed $entry): bool => is_array($entry)));
    }

    /**
     * Operator-Statistiken eines Profils.
     *
     * @return list<array<string, mixed>>
     */
    public function profileOperators(string $profileId, ?string $season = null, ?string $playlist = null): array
    {
        $query = [];
        if ($season !== null && $season !== '') {
            $query['season'] = $season;
        }
        if ($playlist !== null && $playlist !== '') {
            $query['playlist'] = $playlist;
        }

        $data = $this->requestJson(
            method: 'GET',
            path: '/v2/profiles/' . rawurlencode($profileId) . '/operators',
            query: $query,
        );

        return array_values(array_filter($data, static fn (mixed $entry): bool => is_array($entry)));
    }

    /**
     * Map-Statistiken eines Profils.
     *
     * @return list<array<string, mixed>>
     */
    public function profileMaps(string $profileId, ?string $season = null, ?string $playlist = null): array
    {
        $query = [];
        if ($season !== null && $season !== '') {
            $query['season'] = $season;
        }
        if ($playlist !== null && $playlist !== '') {
            $query['playlist'] = $playlist;
        }

        $data = $this->requestJson(
            method: 'GET',
            path: '/v2/profiles/' . rawurlencode($profileId) . '/maps',
            query: $query,
        );

        return array_values(array_filter($data, static fn (mixed $entry): bool => is_array($entry)));
    }

    /**
     * Ranked-Sessions der laufenden Saison (RP-Verlauf).
     *
     * @return list<array<string, mixed>>
     */
    public function profileSessions(string $profileId, ?string $playlist = null): array
    {
        $query = [];
        if ($playlist !== null && $playlist !== '') {
            $query['playlist'] = $playlist;
        }

        $data = $this->requestJson(
            method: 'GET',
            path: '/v2/profiles/' . rawurlencode($profileId) . '/sessions',
            query: $query,
        );

        return array_values(array_filter($data, static fn (mixed $entry): bool => is_array($entry)));
    }

    /**
     * Vollstaendige Match-Details (Runden, Scoreboard, teilnehmende Profile).
     *
     * @return array<string, mixed>|null null bei 404 unknown_match
     */
    public function matchDetail(string $matchId): ?array
    {
        try {
            $data = $this->requestJson(
                method: 'GET',
                path: '/v2/matches/' . rawurlencode($matchId),
            );
        } catch (SiegeApiException $e) {
            if ($e->status === 404) {
                return null;
            }

            throw $e;
        }

        if (array_is_list($data)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed>|null $jsonBody
     * @param array<string, string> $extraHeaders
     * @return array<array-key, mixed>
     */
    private function requestJson(
        string $method,
        string $path,
        array $query = [],
        ?array $jsonBody = null,
        bool $countsAgainstQuota = true,
        array $extraHeaders = [],
    ): array {
        $headers = array_merge([
            'User-Agent' => self::USER_AGENT,
            'Accept' => 'application/json',
        ], $extraHeaders);

        if ($this->apiKey !== '') {
            $headers['x-api-key'] = $this->apiKey;
        }

        $options = ['headers' => $headers];
        if ($query !== []) {
            $options['query'] = $query;
        }
        if ($jsonBody !== null) {
            $options['json'] = $jsonBody;
        }

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $this->paceBeforeRequest($countsAgainstQuota);

            try {
                $response = $this->httpClient->request($method, $this->baseUrl . $path, $options);
                $this->recordHeaders($response, $countsAgainstQuota, true);

                $body = (string) $response->getBody();
                $data = json_decode($body, true);

                return is_array($data) ? $data : [];
            } catch (BadResponseException $e) {
                $response = $e->getResponse();
                $status = $response->getStatusCode();
                $decoded = json_decode((string) $response->getBody(), true);
                $errorKind = is_array($decoded) && is_string($decoded['kind'] ?? null)
                    ? $decoded['kind']
                    : null;
                $requestId = $this->extractRequestId($response, is_array($decoded) ? $decoded : null);
                $retryAfter = $this->parseIntHeader($response, 'Retry-After');
                $quotaReset = $this->parseIntHeader($response, 'x-quota-reset');

                // Laut stats.cc-Doku zaehlen 5xx, 403, 405, 413 und 429 NICHT gegen die Quota.
                $charged = $countsAgainstQuota
                    && $status < 500
                    && !in_array($status, [401, 403, 405, 413, 429], true);

                $this->recordHeaders($response, $charged, false);

                if ($status === 429 && $errorKind === 'quota_exceeded') {
                    $this->quotaGuard->recordQuotaExceeded($retryAfter, $quotaReset);
                    $this->logger->warning('Siege API quota exceeded', [
                        'path' => $path,
                        'retryAfter' => $retryAfter,
                        'requestId' => $requestId,
                    ]);

                    throw new SiegeApiException(
                        status: $status,
                        errorKind: $errorKind,
                        retryAfter: $retryAfter,
                        requestId: $requestId,
                        message: 'siege_quota_exceeded',
                    );
                }

                $isRetryable = ($status >= 500 || $status === 429) && $attempt < self::MAX_ATTEMPTS;
                if ($isRetryable) {
                    $waitSeconds = ($retryAfter !== null && $retryAfter > 0)
                        ? min($retryAfter, 8)
                        : (0.5 * (2 ** ($attempt - 1)));
                    ($this->sleeper)((int) round($waitSeconds * 1_000_000));
                    continue;
                }

                $this->logger->warning('Siege API request failed', [
                    'path' => $path,
                    'status' => $status,
                    'kind' => $errorKind,
                    'retryAfter' => $retryAfter,
                    'requestId' => $requestId,
                ]);

                throw new SiegeApiException(
                    status: $status,
                    errorKind: $errorKind,
                    retryAfter: $retryAfter,
                    requestId: $requestId,
                    message: 'siege_api_error',
                );
            } catch (RequestException|GuzzleException $e) {
                if ($attempt < self::MAX_ATTEMPTS) {
                    $waitSeconds = 0.5 * (2 ** ($attempt - 1));
                    ($this->sleeper)((int) round($waitSeconds * 1_000_000));
                    continue;
                }

                $this->logger->warning('Siege API request failed', [
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);

                throw new SiegeApiException(
                    status: 0,
                    message: 'siege_api_unreachable',
                );
            }
        }

        throw new SiegeApiException(status: 0, message: 'siege_api_unreachable');
    }

    private function paceBeforeRequest(bool $rateLimitedRoute): void
    {
        if (!$rateLimitedRoute) {
            return;
        }

        $now = microtime(true);
        if ($this->lastRateLimitRemaining === 0 && $this->nextAllowedRequestAt > $now) {
            $waitMicros = (int) ceil(($this->nextAllowedRequestAt - $now) * 1_000_000);
            ($this->sleeper)($waitMicros);
        }
    }

    private function recordHeaders(ResponseInterface $response, bool $countedAgainstQuota, bool $recordQuota): void
    {
        $rlRemaining = $this->parseIntHeader($response, 'RateLimit-Remaining');
        $rlReset = $this->parseIntHeader($response, 'RateLimit-Reset');

        if ($rlRemaining !== null) {
            $this->lastRateLimitRemaining = $rlRemaining;
            if ($rlRemaining === 0) {
                $delay = ($rlReset !== null && $rlReset > 0) ? min($rlReset, 5) : 1;
                $this->nextAllowedRequestAt = microtime(true) + $delay;
            }
        }

        $quotaLimit = $this->parseIntHeader($response, 'x-quota-limit');
        $quotaRemaining = $this->parseIntHeader($response, 'x-quota-remaining');
        $quotaReset = $this->parseIntHeader($response, 'x-quota-reset');

        if ($recordQuota || $countedAgainstQuota || $quotaRemaining !== null) {
            $this->quotaGuard->recordResponse(
                countedAgainstQuota: $countedAgainstQuota,
                quotaLimit: $quotaLimit,
                quotaRemaining: $quotaRemaining,
                quotaReset: $quotaReset,
            );
        }
    }

    /**
     * @param array<array-key, mixed>|null $decoded
     */
    private function extractRequestId(ResponseInterface $response, ?array $decoded): ?string
    {
        $header = trim($response->getHeaderLine('x-request-id'));
        if ($header !== '') {
            return $header;
        }

        if ($decoded !== null && is_string($decoded['request_id'] ?? null) && $decoded['request_id'] !== '') {
            return $decoded['request_id'];
        }

        return null;
    }

    private function parseIntHeader(ResponseInterface $response, string $name): ?int
    {
        $raw = trim($response->getHeaderLine($name));
        if ($raw === '' || !preg_match('/^-?\d+$/', $raw)) {
            return null;
        }

        return (int) $raw;
    }
}
