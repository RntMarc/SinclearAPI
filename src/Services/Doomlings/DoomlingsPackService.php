<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Doomlings;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sinclear\Api\Repository\DoomlingsCardRepository;
use ZipArchive;

/**
 * Manages the Doomlings card pack stored outside Git under `var/doomlings/pack/`.
 *
 * Responsibilities:
 * - Serving card catalog + metadata (including monotonic `cacheGeneration` for remote client cache invalidation)
 * - Serving protected card/asset images (never exposed publicly via web root)
 * - Generating & caching lightweight thumbnails for Low-Data clients
 * - Admin ZIP export & strictly validated atomic ZIP import
 * - CLI / deploy sync (`bin/sync-doomlings-pack.php`, invoked by `update.sh`)
 */
final readonly class DoomlingsPackService
{
    public const string CARD_KEY_REGEX = '/^(trait|age|catastrophe)-[a-z0-9]+(?:-[a-z0-9]+)*$/';
    private const array ALLOWED_TYPES = ['trait', 'age', 'catastrophe'];
    private const array ALLOWED_COLORS = ['blue', 'green', 'red', 'purple', 'colorless'];
    private const array ALLOWED_ASSET_KEYS = ['back-trait', 'back-age'];
    private const array ALLOWED_IMAGE_MIMES = [
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/jpeg' => 'jpg',
    ];
    private const int MAX_ZIP_ENTRIES = 600;
    private const int MAX_ZIP_UNCOMPRESSED_BYTES = 180 * 1024 * 1024; // 180 MB
    private const int MAX_SINGLE_IMAGE_BYTES = 5 * 1024 * 1024; // 5 MB
    private const int THUMB_MAX_WIDTH = 300;

    private string $storageRoot;

    public function __construct(
        private DoomlingsCardRepository $cardRepo,
        private LoggerInterface $logger,
        ?string $storageRoot = null,
    ) {
        $this->storageRoot = $storageRoot ?? dirname(__DIR__, 3) . '/var/doomlings';
    }

    public function packDir(): string
    {
        return $this->storageRoot . '/pack';
    }

    public function thumbDir(): string
    {
        return $this->storageRoot . '/thumbs';
    }

    /**
     * Lightweight metadata endpoint for clients to check whether their local cache
     * was remotely invalidated (`cacheGeneration`) or the pack changed (`packHash`).
     *
     * @return array<string, mixed>
     */
    public function getPackMeta(): array
    {
        $meta = $this->cardRepo->getPackMeta();
        $meta['availableAssets'] = $this->detectDiskAssets();
        return $meta;
    }

    /**
     * Detailed status for Admin dashboard / Admin API.
     *
     * @return array<string, mixed>
     */
    public function getAdminStatus(): array
    {
        $meta = $this->cardRepo->getPackMeta();
        $cards = $this->cardRepo->listAll();
        $packDir = $this->packDir();
        $diskPresent = is_file($packDir . '/cards.json');

        $missingImages = [];
        $totalBytes = 0;
        $byType = ['trait' => 0, 'age' => 0, 'catastrophe' => 0];

        foreach ($cards as $card) {
            $type = (string) ($card['cardType'] ?? '');
            if (isset($byType[$type])) {
                $byType[$type]++;
            }
            $rel = (string) ($card['image'] ?? '');
            $abs = $packDir . '/' . ltrim($rel, '/');
            if ($rel === '' || !is_file($abs)) {
                $missingImages[] = (string) $card['cardKey'];
            } else {
                $totalBytes += (int) (filesize($abs) ?: 0);
            }
        }

        return [
            'meta' => $meta,
            'diskPackPresent' => $diskPresent,
            'counts' => [
                'total' => count($cards),
                'trait' => $byType['trait'],
                'age' => $byType['age'],
                'catastrophe' => $byType['catastrophe'],
            ],
            'missingImagesCount' => count($missingImages),
            'missingImages' => array_slice($missingImages, 0, 20),
            'totalImageBytes' => $totalBytes,
            'availableAssets' => $this->detectDiskAssets(),
        ];
    }

    /**
     * Full catalog + metadata for authenticated Beyond clients.
     *
     * @return array{meta: array<string, mixed>, cards: list<array<string, mixed>>}
     */
    public function getCatalog(): array
    {
        $meta = $this->getPackMeta();
        $cards = $this->cardRepo->listAll();

        // Fallback: if DB has not been synced yet but disk pack exists, auto-sync once
        if ($cards === [] && is_file($this->packDir() . '/cards.json')) {
            try {
                $this->syncFromDisk(null, false);
                $meta = $this->getPackMeta();
                $cards = $this->cardRepo->listAll();
            } catch (\Throwable $e) {
                $this->logger->warning('[DOOMLINGS] Auto-sync from disk failed: {err}', ['err' => $e->getMessage()]);
            }
        }

        return [
            'meta' => $meta,
            'cards' => $cards,
        ];
    }

    /**
     * Loads a card image from the protected `var/doomlings/pack/` directory.
     *
     * @return array{bytes: string, mime: string, etag: string, cacheGeneration: int}
     */
    public function getCardImage(string $cardKey, string $variant = 'full'): array
    {
        if (!preg_match(self::CARD_KEY_REGEX, $cardKey)) {
            throw new InvalidArgumentException('invalid_card_key');
        }

        $card = $this->cardRepo->findByKey($cardKey);
        if ($card === null) {
            throw new InvalidArgumentException('card_not_found');
        }

        $rel = ltrim((string) ($card['image'] ?? ''), '/');
        if ($rel === '' || str_contains($rel, '..')) {
            throw new InvalidArgumentException('image_not_found');
        }

        $abs = $this->packDir() . '/' . $rel;
        if (!is_file($abs)) {
            throw new InvalidArgumentException('image_not_found');
        }

        $meta = $this->cardRepo->getPackMeta();
        $gen = (int) ($meta['cacheGeneration'] ?? 1);
        $hash = (string) ($card['imageHash'] ?? '');
        if ($hash === '') {
            $hash = hash_file('sha256', $abs) ?: '';
        }

        if ($variant === 'thumb') {
            $thumb = $this->getOrCreateThumbnail($abs, $cardKey, $hash);
            if ($thumb !== null) {
                return [
                    'bytes' => $thumb['bytes'],
                    'mime' => $thumb['mime'],
                    'etag' => '"' . $gen . '-thumb-' . substr($hash, 0, 16) . '"',
                    'cacheGeneration' => $gen,
                ];
            }
        }

        $bytes = file_get_contents($abs);
        if ($bytes === false) {
            throw new InvalidArgumentException('image_not_found');
        }

        return [
            'bytes' => $bytes,
            'mime' => $this->detectMime($bytes) ?? 'image/png',
            'etag' => '"' . $gen . '-full-' . substr($hash, 0, 16) . '"',
            'cacheGeneration' => $gen,
        ];
    }

    /**
     * Loads an optional custom pack asset (`back-trait`, `back-age`).
     *
     * @return array{bytes: string, mime: string, etag: string, cacheGeneration: int}
     */
    public function getAssetImage(string $assetKey): array
    {
        if (!in_array($assetKey, self::ALLOWED_ASSET_KEYS, true)) {
            throw new InvalidArgumentException('asset_not_found');
        }

        $path = $this->findAssetFile($assetKey);
        if ($path === null) {
            throw new InvalidArgumentException('asset_not_found');
        }

        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new InvalidArgumentException('asset_not_found');
        }

        $meta = $this->cardRepo->getPackMeta();
        $gen = (int) ($meta['cacheGeneration'] ?? 1);
        $hash = hash('sha256', $bytes);

        return [
            'bytes' => $bytes,
            'mime' => $this->detectMime($bytes) ?? 'image/png',
            'etag' => '"' . $gen . '-asset-' . substr($hash, 0, 16) . '"',
            'cacheGeneration' => $gen,
        ];
    }

    /**
     * Marks all remote client caches for deletion by incrementing `cacheGeneration`.
     *
     * @return array<string, mixed>
     */
    public function invalidateClientCaches(?string $actorUserId = null): array
    {
        $this->clearThumbCache();
        return $this->cardRepo->incrementCacheGeneration($actorUserId);
    }

    /**
     * Reads `var/doomlings/pack/cards.json` (+ optional `manifest.json`) from disk,
     * validates all referenced images, and syncs them into MySQL.
     *
     * @return array<string, mixed>
     */
    public function syncFromDisk(?string $actorUserId = null, bool $forceIncrementCache = false): array
    {
        $packDir = $this->packDir();
        $validated = $this->validatePackDirectory($packDir);
        $this->clearThumbCache();

        return $this->cardRepo->replaceCatalog(
            $validated['meta'],
            $validated['cards'],
            $actorUserId,
            $forceIncrementCache,
        );
    }

    /**
     * Exports the active Doomlings card pack (manifest.json, cards.json, cards/*, assets/*)
     * as a self-contained ZIP archive in a temporary file. Caller MUST unlink the file after streaming.
     *
     * @return array{path: string, filename: string, cardCount: int}
     */
    public function exportZip(): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('zip_extension_missing');
        }

        $meta = $this->cardRepo->getPackMeta();
        $cards = $this->cardRepo->listAll();
        if ($cards === []) {
            throw new InvalidArgumentException('pack_empty');
        }

        $packDir = $this->packDir();
        $tmpZip = tempnam(sys_get_temp_dir(), 'doomlings_export_');
        if ($tmpZip === false) {
            throw new RuntimeException('export_temp_failed');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpZip);
            throw new RuntimeException('export_zip_open_failed');
        }

        try {
            $exportedCards = [];
            foreach ($cards as $card) {
                $rel = ltrim((string) ($card['image'] ?? ''), '/');
                $abs = $packDir . '/' . $rel;
                if ($rel !== '' && is_file($abs)) {
                    $zip->addFile($abs, $rel);
                }
                $exportedCards[] = [
                    'cardKey' => $card['cardKey'],
                    'edition' => $card['edition'],
                    'cardType' => $card['cardType'],
                    'subtypes' => $card['subtypes'],
                    'colors' => $card['colors'],
                    'points' => $card['points'],
                    'copies' => $card['copies'],
                    'collectionNumber' => $card['collectionNumber'],
                    'image' => $card['image'],
                    'imageHash' => $card['imageHash'],
                    'en' => $card['en'],
                    'de' => $card['de'],
                    'finalCatastrophe' => $card['finalCatastrophe'],
                ];
            }

            $assetsMap = [];
            foreach (self::ALLOWED_ASSET_KEYS as $assetKey) {
                $assetPath = $this->findAssetFile($assetKey);
                if ($assetPath !== null) {
                    $relAsset = 'assets/' . basename($assetPath);
                    $zip->addFile($assetPath, $relAsset);
                    $assetsMap[$assetKey === 'back-trait' ? 'backTrait' : 'backAge'] = $relAsset;
                }
            }

            $cardsJson = json_encode([
                'schemaVersion' => 1,
                'cards' => $exportedCards,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            $zip->addFromString('cards.json', $cardsJson);

            $manifest = [
                'schemaVersion' => 1,
                'packId' => $meta['packId'] ?? 'doomlings-base-1st-ed',
                'edition' => $meta['edition'] ?? 'first_edition',
                'label' => $meta['label'] ?? 'Doomlings Base Game (1st Edition)',
                'exportedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'cardCount' => count($exportedCards),
                'packHash' => $meta['packHash'] ?? '',
                'assets' => $assetsMap,
            ];
            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            $zip->addFromString('manifest.json', $manifestJson);
        } finally {
            $zip->close();
        }

        $editionSlug = preg_replace('/[^a-z0-9_-]+/', '-', strtolower((string) ($meta['edition'] ?? 'first_edition'))) ?: 'pack';
        $filename = sprintf('doomlings-pack-%s-%s.zip', $editionSlug, gmdate('Ymd'));

        return [
            'path' => $tmpZip,
            'filename' => $filename,
            'cardCount' => count($cards),
        ];
    }

    /**
     * Validates an uploaded ZIP archive, atomically replaces `var/doomlings/pack/`,
     * syncs MySQL, clears thumbnails, and increments `cacheGeneration` so all clients refresh.
     *
     * @return array<string, mixed>
     */
    public function importZip(string $zipPath, ?string $actorUserId = null): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('zip_extension_missing');
        }
        if (!is_file($zipPath) || filesize($zipPath) === 0) {
            throw new InvalidArgumentException('zip_file_missing');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new InvalidArgumentException('invalid_zip_archive');
        }

        $stagingDir = $this->storageRoot . '/staging-' . bin2hex(random_bytes(8));
        if (!@mkdir($stagingDir, 0750, true) && !is_dir($stagingDir)) {
            $zip->close();
            throw new RuntimeException('staging_dir_failed');
        }

        try {
            $numFiles = $zip->numFiles;
            if ($numFiles === 0 || $numFiles > self::MAX_ZIP_ENTRIES) {
                throw new InvalidArgumentException('zip_entry_count_invalid');
            }

            // Detect optional single top-level wrapper folder (e.g. "doomlings-pack/cards.json")
            $prefix = $this->detectSingleWrapperPrefix($zip);
            $totalUncompressed = 0;

            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    continue;
                }
                $rawName = (string) $stat['name'];
                // Skip macOS metadata and directory entries
                if (str_ends_with($rawName, '/') || str_starts_with($rawName, '__MACOSX/') || str_contains($rawName, '/.')) {
                    continue;
                }

                $relName = $prefix !== '' && str_starts_with($rawName, $prefix)
                    ? substr($rawName, strlen($prefix))
                    : $rawName;
                $relName = ltrim($relName, '/');
                if ($relName === '' || str_starts_with($relName, '.')) {
                    continue;
                }

                // Zip-Slip & strict allowlist check
                if (str_contains($relName, '..') || str_contains($relName, '\\')) {
                    throw new InvalidArgumentException('zip_unsafe_path:' . $relName);
                }
                if (!$this->isAllowedPackPath($relName)) {
                    throw new InvalidArgumentException('zip_unexpected_file:' . $relName);
                }

                $size = (int) ($stat['size'] ?? 0);
                $totalUncompressed += $size;
                if ($totalUncompressed > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
                    throw new InvalidArgumentException('zip_too_large');
                }
                if ((str_starts_with($relName, 'cards/') || str_starts_with($relName, 'assets/')) && $size > self::MAX_SINGLE_IMAGE_BYTES) {
                    throw new InvalidArgumentException('image_too_large:' . $relName);
                }

                $stream = $zip->getStream($rawName);
                if ($stream === false) {
                    throw new InvalidArgumentException('zip_read_failed:' . $relName);
                }
                $content = stream_get_contents($stream);
                fclose($stream);
                if ($content === false) {
                    throw new InvalidArgumentException('zip_read_failed:' . $relName);
                }

                $destPath = $stagingDir . '/' . $relName;
                $destParent = dirname($destPath);
                if (!is_dir($destParent) && !@mkdir($destParent, 0750, true) && !is_dir($destParent)) {
                    throw new RuntimeException('staging_write_failed');
                }
                file_put_contents($destPath, $content);
            }
            $zip->close();

            // Strict validation of cards.json, manifest.json, naming rules & image MIME types
            $validated = $this->validatePackDirectory($stagingDir);

            // Write normalized manifest.json into staging so disk always matches DB
            $manifestOut = $validated['meta'];
            $manifestOut['exportedAt'] = gmdate('Y-m-d\TH:i:s\Z');
            file_put_contents(
                $stagingDir . '/manifest.json',
                json_encode($manifestOut, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
            );

            // Atomic swap on disk with rollback safety
            $packDir = $this->packDir();
            $backupDir = $this->storageRoot . '/backup-' . bin2hex(random_bytes(6));
            $hadOld = is_dir($packDir);
            if ($hadOld && !@rename($packDir, $backupDir)) {
                throw new RuntimeException('pack_swap_backup_failed');
            }
            if (!@rename($stagingDir, $packDir)) {
                if ($hadOld) {
                    @rename($backupDir, $packDir);
                }
                throw new RuntimeException('pack_swap_activate_failed');
            }

            try {
                // Always increment cacheGeneration on admin ZIP upload so every app drops stale images
                $updatedMeta = $this->cardRepo->replaceCatalog(
                    $validated['meta'],
                    $validated['cards'],
                    $actorUserId,
                    true,
                );
            } catch (\Throwable $dbError) {
                // Rollback filesystem swap on DB failure
                $this->removeDirectory($packDir);
                if ($hadOld) {
                    @rename($backupDir, $packDir);
                }
                throw $dbError;
            }

            if ($hadOld) {
                $this->removeDirectory($backupDir);
            }
            $this->clearThumbCache();

            return [
                'meta' => $updatedMeta,
                'importedCards' => count($validated['cards']),
                'availableAssets' => $this->detectDiskAssets(),
            ];
        } catch (\Throwable $e) {
            if ($zip->status !== 0 || $zip->numFiles > 0) {
                @$zip->close();
            }
            $this->removeDirectory($stagingDir);
            throw $e;
        }
    }

    /**
     * Validates a pack directory (cards.json + manifest.json + images + naming rules).
     *
     * @return array{meta: array<string, mixed>, cards: list<array<string, mixed>>}
     */
    public function validatePackDirectory(string $dir): array
    {
        $cardsJsonPath = $dir . '/cards.json';
        if (!is_file($cardsJsonPath)) {
            throw new InvalidArgumentException('missing_cards_json');
        }

        $cardsRaw = file_get_contents($cardsJsonPath);
        if ($cardsRaw === false) {
            throw new InvalidArgumentException('invalid_cards_json');
        }
        $cardsDoc = json_decode($cardsRaw, true);
        if (!is_array($cardsDoc) || !isset($cardsDoc['cards']) || !is_array($cardsDoc['cards'])) {
            throw new InvalidArgumentException('invalid_cards_json_schema');
        }
        if (($cardsDoc['schemaVersion'] ?? 1) !== 1) {
            throw new InvalidArgumentException('unsupported_schema_version');
        }
        if ($cardsDoc['cards'] === []) {
            throw new InvalidArgumentException('cards_list_empty');
        }

        $manifest = [];
        $manifestPath = $dir . '/manifest.json';
        if (is_file($manifestPath)) {
            $mRaw = file_get_contents($manifestPath);
            $decoded = is_string($mRaw) ? json_decode($mRaw, true) : null;
            if (!is_array($decoded)) {
                throw new InvalidArgumentException('invalid_manifest_json');
            }
            if (($decoded['schemaVersion'] ?? 1) !== 1) {
                throw new InvalidArgumentException('unsupported_schema_version');
            }
            $manifest = $decoded;
        }

        $normalizedCards = [];
        $seenKeys = [];
        $hashCtx = hash_init('sha256');
        hash_update($hashCtx, $cardsRaw);

        foreach ($cardsDoc['cards'] as $idx => $entry) {
            if (!is_array($entry)) {
                throw new InvalidArgumentException('invalid_card_entry:' . $idx);
            }
            $cardKey = trim((string) ($entry['cardKey'] ?? ''));
            if (!preg_match(self::CARD_KEY_REGEX, $cardKey)) {
                throw new InvalidArgumentException('invalid_card_key:' . $cardKey);
            }
            if (isset($seenKeys[$cardKey])) {
                throw new InvalidArgumentException('duplicate_card_key:' . $cardKey);
            }
            $seenKeys[$cardKey] = true;

            $cardType = (string) ($entry['cardType'] ?? '');
            if (!in_array($cardType, self::ALLOWED_TYPES, true)) {
                throw new InvalidArgumentException('invalid_card_type:' . $cardKey);
            }
            if (!str_starts_with($cardKey, $cardType . '-')) {
                throw new InvalidArgumentException('card_key_type_mismatch:' . $cardKey);
            }

            $colors = array_values(array_map(
                static fn(mixed $v): string => strtolower(trim((string) $v)),
                (array) ($entry['colors'] ?? [])
            ));
            if ($colors === []) {
                $colors = ['colorless'];
            }
            foreach ($colors as $col) {
                if (!in_array($col, self::ALLOWED_COLORS, true)) {
                    throw new InvalidArgumentException('invalid_card_color:' . $cardKey);
                }
            }

            $en = is_array($entry['en'] ?? null) ? $entry['en'] : [];
            $de = is_array($entry['de'] ?? null) ? $entry['de'] : [];
            if (trim((string) ($en['name'] ?? '')) === '') {
                throw new InvalidArgumentException('missing_card_name:' . $cardKey);
            }

            // Image validation: must be `cards/<cardKey>.(png|webp|jpg)` and exist with valid MIME
            $imgRel = ltrim((string) ($entry['image'] ?? ''), '/');
            if (!preg_match('/^cards\/' . preg_quote($cardKey, '/') . '\.(png|webp|jpg)$/', $imgRel)) {
                throw new InvalidArgumentException('invalid_card_image_name:' . $cardKey);
            }
            $imgAbs = $dir . '/' . $imgRel;
            if (!is_file($imgAbs)) {
                throw new InvalidArgumentException('missing_card_image:' . $imgRel);
            }
            $imgBytes = file_get_contents($imgAbs);
            if ($imgBytes === false || $imgBytes === '') {
                throw new InvalidArgumentException('empty_card_image:' . $imgRel);
            }
            $mime = $this->detectMime($imgBytes);
            if ($mime === null || !isset(self::ALLOWED_IMAGE_MIMES[$mime])) {
                throw new InvalidArgumentException('invalid_image_mime:' . $imgRel);
            }
            $imgHash = hash('sha256', $imgBytes);
            hash_update($hashCtx, $imgHash);

            $normalizedCards[] = [
                'cardKey' => $cardKey,
                'edition' => (string) ($entry['edition'] ?? $manifest['edition'] ?? 'first_edition'),
                'cardType' => $cardType,
                'subtypes' => array_values(array_map(
                    static fn(mixed $v): string => strtolower(trim((string) $v)),
                    (array) ($entry['subtypes'] ?? [])
                )),
                'colors' => $colors,
                'points' => $entry['points'] ?? null,
                'copies' => max(1, (int) ($entry['copies'] ?? 1)),
                'collectionNumber' => isset($entry['collectionNumber']) && is_numeric($entry['collectionNumber'])
                    ? (int) $entry['collectionNumber']
                    : null,
                'image' => $imgRel,
                'imageHash' => $imgHash,
                'en' => [
                    'name' => trim((string) ($en['name'] ?? '')),
                    'text' => trim((string) ($en['text'] ?? '')),
                    'flavor' => trim((string) ($en['flavor'] ?? '')),
                ],
                'de' => [
                    'name' => trim((string) ($de['name'] ?? $en['name'] ?? '')),
                    'text' => trim((string) ($de['text'] ?? $en['text'] ?? '')),
                    'flavor' => trim((string) ($de['flavor'] ?? '')),
                ],
                'finalCatastrophe' => is_array($entry['finalCatastrophe'] ?? null) ? [
                    'en' => trim((string) ($entry['finalCatastrophe']['en'] ?? '')),
                    'de' => trim((string) ($entry['finalCatastrophe']['de'] ?? $entry['finalCatastrophe']['en'] ?? '')),
                ] : null,
            ];
        }

        // Validate optional assets if present
        $assetsMap = [];
        foreach (self::ALLOWED_ASSET_KEYS as $assetKey) {
            foreach (['png', 'webp', 'jpg'] as $ext) {
                $candidate = $dir . '/assets/' . $assetKey . '.' . $ext;
                if (is_file($candidate)) {
                    $bytes = file_get_contents($candidate);
                    if ($bytes === false || $this->detectMime($bytes) === null) {
                        throw new InvalidArgumentException('invalid_asset_image:' . $assetKey);
                    }
                    hash_update($hashCtx, hash('sha256', $bytes));
                    $assetsMap[$assetKey === 'back-trait' ? 'backTrait' : 'backAge'] = 'assets/' . $assetKey . '.' . $ext;
                    break;
                }
            }
        }

        $meta = [
            'schemaVersion' => 1,
            'packId' => (string) ($manifest['packId'] ?? 'doomlings-base-1st-ed'),
            'edition' => (string) ($manifest['edition'] ?? 'first_edition'),
            'label' => (string) ($manifest['label'] ?? 'Doomlings Base Game (1st Edition)'),
            'cardCount' => count($normalizedCards),
            'packHash' => hash_final($hashCtx),
            'assets' => $assetsMap,
        ];

        return ['meta' => $meta, 'cards' => $normalizedCards];
    }

    private function isAllowedPackPath(string $relPath): bool
    {
        if ($relPath === 'manifest.json' || $relPath === 'cards.json') {
            return true;
        }
        if (preg_match('/^cards\/(trait|age|catastrophe)-[a-z0-9]+(?:-[a-z0-9]+)*\.(png|webp|jpg)$/', $relPath)) {
            return true;
        }
        if (preg_match('/^assets\/(back-trait|back-age)\.(png|webp|jpg)$/', $relPath)) {
            return true;
        }
        return false;
    }

    private function detectSingleWrapperPrefix(ZipArchive $zip): string
    {
        $topDirs = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || str_starts_with($name, '__MACOSX/')) {
                continue;
            }
            $parts = explode('/', ltrim($name, '/'));
            if (count($parts) === 1) {
                return '';
            }
            $topDirs[$parts[0]] = true;
            if (count($topDirs) > 1) {
                return '';
            }
        }
        if (count($topDirs) === 1) {
            $only = (string) array_key_first($topDirs);
            if (!in_array($only, ['cards', 'assets'], true)) {
                return $only . '/';
            }
        }
        return '';
    }

    /** @return list<string> */
    private function detectDiskAssets(): array
    {
        $found = [];
        foreach (self::ALLOWED_ASSET_KEYS as $key) {
            if ($this->findAssetFile($key) !== null) {
                $found[] = $key;
            }
        }
        return $found;
    }

    private function findAssetFile(string $assetKey): ?string
    {
        foreach (['png', 'webp', 'jpg'] as $ext) {
            $path = $this->packDir() . '/assets/' . $assetKey . '.' . $ext;
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    /** @return array{bytes: string, mime: string}|null */
    private function getOrCreateThumbnail(string $sourcePath, string $cardKey, string $hash): ?array
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }

        $thumbDir = $this->thumbDir();
        if (!is_dir($thumbDir)) {
            @mkdir($thumbDir, 0750, true);
        }

        $useWebp = function_exists('imagewebp');
        $ext = $useWebp ? 'webp' : 'jpg';
        $mime = $useWebp ? 'image/webp' : 'image/jpeg';
        $thumbFile = $thumbDir . '/' . $cardKey . '-' . substr($hash, 0, 12) . '.' . $ext;

        if (is_file($thumbFile)) {
            $cached = file_get_contents($thumbFile);
            if ($cached !== false && $cached !== '') {
                return ['bytes' => $cached, 'mime' => $mime];
            }
        }

        $raw = file_get_contents($sourcePath);
        if ($raw === false) {
            return null;
        }
        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return null;
        }

        $w = imagesx($img);
        $h = imagesy($img);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($img);
            return null;
        }

        $targetW = min(self::THUMB_MAX_WIDTH, $w);
        $targetH = max(1, (int) round($h * ($targetW / $w)));
        $dst = imagecreatetruecolor($targetW, $targetH);
        if ($dst === false) {
            imagedestroy($img);
            return null;
        }

        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $targetW, $targetH, $w, $h);
        imagedestroy($img);

        ob_start();
        $ok = $useWebp ? @imagewebp($dst, null, 78) : @imagejpeg($dst, null, 80);
        $out = ob_get_clean();
        imagedestroy($dst);

        if (!$ok || !is_string($out) || $out === '') {
            return null;
        }

        @file_put_contents($thumbFile, $out);
        return ['bytes' => $out, 'mime' => $mime];
    }

    private function clearThumbCache(): void
    {
        $this->removeDirectory($this->thumbDir());
    }

    private function detectMime(string $bytes): ?string
    {
        if (!class_exists(\finfo::class)) {
            return null;
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->buffer($bytes);
        return is_string($mime) ? $mime : null;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
