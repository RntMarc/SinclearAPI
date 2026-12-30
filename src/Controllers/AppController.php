<?php

namespace Sinclear\Api\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Application\ResponseFactory;

final readonly class AppController
{
    public function __construct(
        private string $downloadsBaseUrl,
        private LoggerInterface $logger,
        private ?string $projectRoot = null,
    ) {}

    public function version(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $versionFile = $this->rootPath() . '/app_version.json';

        $this->logger->info('App version check', [
            'resolved_path' => $versionFile,
            'file_exists' => file_exists($versionFile),
            'cwd' => getcwd(),
        ]);

        if (!file_exists($versionFile)) {
            $this->logger->warning('app_version.json not found', [
                'path' => $versionFile,
            ]);
            return ResponseFactory::json(
                [
                    'error' => 'version_info_unavailable',
                    'debug' => [
                        'expected_path' => $versionFile,
                        'cwd' => getcwd(),
                    ],
                ],
                503,
                $response,
            );
        }

        $raw = file_get_contents($versionFile);

        if ($raw === false) {
            $this->logger->error('Failed to read app_version.json', [
                'path' => $versionFile,
            ]);
            return ResponseFactory::json(
                ['error' => 'version_file_unreadable'],
                503,
                $response,
            );
        }

        $data = json_decode($raw, true);

        if (!is_array($data) || empty($data['version']) || empty($data['versionCode'])) {
            $this->logger->warning('app_version.json has invalid structure', [
                'path' => $versionFile,
                'content_preview' => substr($raw, 0, 200),
            ]);
            return ResponseFactory::json(
                ['error' => 'version_info_invalid'],
                503,
                $response,
            );
        }

        $result = [
            'version' => $data['version'],
            'versionCode' => (int) $data['versionCode'],
            'downloadUrl' => $this->downloadsBaseUrl . '/' . ($data['apkFile'] ?? 'sinclear-latest.apk'),
            'changelog' => $data['changelog'] ?? [],
        ];

        return ResponseFactory::json($result, 200, $response);
    }

    public function changelogs(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $params = $request->getQueryParams();
        $sinceRaw = $params['sinceVersionCode'] ?? null;
        $sinceVersionCode = is_numeric($sinceRaw) ? (int) $sinceRaw : null;

        $limitRaw = $params['limit'] ?? 20;
        $limit = is_numeric($limitRaw) ? (int) $limitRaw : 20;
        $limit = max(1, min(100, $limit));

        $entries = $this->loadChangelogEntries();

        if ($sinceVersionCode !== null) {
            $entries = array_values(array_filter(
                $entries,
                static fn(array $entry): bool => $entry['versionCode'] > $sinceVersionCode,
            ));
        }

        $entries = array_slice($entries, 0, $limit);

        return ResponseFactory::json(['entries' => $entries], 200, $response);
    }

    private function rootPath(): string
    {
        return rtrim($this->projectRoot ?? dirname(__DIR__, 2), '/\\');
    }

    /**
     * @return list<array{version: string, versionCode: int, releasedAt: string|null, changelog: list<string>}>
     */
    private function loadChangelogEntries(): array
    {
        $historyFile = $this->rootPath() . '/changelog_history.json';
        $rawEntries = null;

        if (is_file($historyFile)) {
            $raw = file_get_contents($historyFile);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $rawEntries = array_is_list($decoded)
                        ? $decoded
                        : (isset($decoded['entries']) && is_array($decoded['entries']) ? $decoded['entries'] : []);
                }
            }
        }

        if ($rawEntries === null) {
            $versionFile = $this->rootPath() . '/app_version.json';
            if (is_file($versionFile)) {
                $raw = file_get_contents($versionFile);
                if ($raw !== false) {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $rawEntries = [$decoded];
                    }
                }
            }
        }

        if (!is_array($rawEntries)) {
            return [];
        }

        $byCode = [];
        foreach ($rawEntries as $item) {
            $normalized = $this->normalizeChangelogEntry($item);
            if ($normalized === null) {
                continue;
            }
            $code = $normalized['versionCode'];
            if (!isset($byCode[$code])) {
                $byCode[$code] = $normalized;
            }
        }

        $entries = array_values($byCode);
        usort(
            $entries,
            static fn(array $a, array $b): int => $b['versionCode'] <=> $a['versionCode'],
        );

        return $entries;
    }

    /**
     * @return array{version: string, versionCode: int, releasedAt: string|null, changelog: list<string>}|null
     */
    private function normalizeChangelogEntry(mixed $item): ?array
    {
        if (!is_array($item)) {
            return null;
        }

        $version = isset($item['version']) && is_string($item['version']) ? trim($item['version']) : '';
        if ($version === '' || !isset($item['versionCode']) || !is_numeric($item['versionCode'])) {
            return null;
        }

        $rawLines = $item['changelog'] ?? [];
        if (!is_array($rawLines)) {
            return null;
        }

        $changelog = [];
        foreach ($rawLines as $line) {
            if (!is_string($line)) {
                continue;
            }
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $changelog[] = $trimmed;
            }
        }

        if ($changelog === []) {
            return null;
        }

        $releasedAt = (isset($item['releasedAt']) && is_string($item['releasedAt']) && trim($item['releasedAt']) !== '')
            ? trim($item['releasedAt'])
            : null;

        return [
            'version' => $version,
            'versionCode' => (int) $item['versionCode'],
            'releasedAt' => $releasedAt,
            'changelog' => $changelog,
        ];
    }
}
