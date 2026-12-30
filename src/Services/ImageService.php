<?php

namespace Sinclear\Api\Services;

use Psr\Log\LoggerInterface;

final readonly class ImageService
{
    private const int MAX_IMAGE_SIZE = 200 * 1024;
    private const int MAX_IMAGE_DIMENSION = 1000;
    private const array ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    private const array STICKER_MIME_TYPES = ['image/png', 'image/webp'];
    private const float RATIO_TOLERANCE = 0.05;

    public function __construct(
        private LoggerInterface $logger,
        private MediaService $media,
    ) {}

    /**
     * Validates a base64-encoded image string.
     *
     * @param string $imageData Base64-encoded image data
     * @param int|null $maxSize Max decoded size in bytes (null = self::MAX_IMAGE_SIZE)
     * @param int|null $maxDimension Max width or height in pixels (null = self::MAX_IMAGE_DIMENSION)
     * @param float|null $expectedRatio Expected width/height ratio (e.g. 3.5 for banners). Tolerance ±5%.
     * @return string Original validated base64 data
     * @throws \InvalidArgumentException On validation failure
     */
    public function validate(string $imageData, ?int $maxSize = null, ?int $maxDimension = null, ?float $expectedRatio = null, bool $generateThumbnail = true): string
    {
        $maxSize ??= self::MAX_IMAGE_SIZE;
        $maxDimension ??= self::MAX_IMAGE_DIMENSION;

        $this->logger->debug('ImageService: validating image', [
            'base64_length' => strlen($imageData),
            'max_size' => $maxSize,
            'max_dimension' => $maxDimension,
        ]);

        if ($imageData === '') {
            throw new \InvalidArgumentException('invalid_image');
        }

        $decoded = base64_decode($imageData, true);
        if ($decoded === false) {
            $this->logger->warning('ImageService: base64 decode failed');
            throw new \InvalidArgumentException('invalid_image_encoding');
        }

        $decodedSize = strlen($decoded);
        $this->logger->debug('ImageService: decoded size', [
            'decoded_bytes' => $decodedSize,
            'max_allowed' => $maxSize,
        ]);

        if ($decodedSize > $maxSize) {
            $this->logger->debug('ImageService: image too large', [
                'decoded_bytes' => $decodedSize,
                'max_allowed' => $maxSize,
            ]);
            throw new \InvalidArgumentException('image_too_large');
        }

        $imageInfo = @getimagesizefromstring($decoded);
        if ($imageInfo === false) {
            $this->logger->debug('ImageService: not a valid image');
            throw new \InvalidArgumentException('invalid_image_format');
        }

        $mimeType = $imageInfo['mime'];
        $width = $imageInfo[0];
        $height = $imageInfo[1];

        $this->logger->debug('ImageService: image info', [
            'mime' => $mimeType,
            'width' => $width,
            'height' => $height,
        ]);

        if (!in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            $this->logger->debug('ImageService: unsupported mime type', [
                'mime' => $mimeType,
                'allowed' => self::ALLOWED_MIME_TYPES,
            ]);
            throw new \InvalidArgumentException('unsupported_image_format');
        }

        if ($width > $maxDimension || $height > $maxDimension) {
            $this->logger->debug('ImageService: dimensions too large', [
                'width' => $width,
                'height' => $height,
                'max' => $maxDimension,
            ]);
            throw new \InvalidArgumentException('image_dimensions_too_large');
        }

        if ($expectedRatio !== null && $height > 0) {
            $actualRatio = $width / $height;
            $minRatio = $expectedRatio * (1 - self::RATIO_TOLERANCE);
            $maxRatio = $expectedRatio * (1 + self::RATIO_TOLERANCE);
            if ($actualRatio < $minRatio || $actualRatio > $maxRatio) {
                $this->logger->debug('ImageService: aspect ratio mismatch', [
                    'expected' => $expectedRatio,
                    'actual' => round($actualRatio, 3),
                    'min' => round($minRatio, 3),
                    'max' => round($maxRatio, 3),
                ]);
                throw new \InvalidArgumentException('invalid_image_aspect_ratio');
            }
        }

        $this->logger->debug('ImageService: validation passed');

        // Vorschaubild bereits beim Upload einmalig erzeugen, damit der erste
        // Low-Data-Request nicht live skalieren muss. Fehler sind unkritisch
        // (das Thumbnail wird dann lazily nachgeholt).
        if ($generateThumbnail) {
            try {
                $this->media->thumbnail($imageData);
            } catch (\Throwable $e) {
                $this->logger->debug('ImageService: thumbnail generation failed: ' . $e->getMessage());
            }
        }

        return $imageData;
    }

    /**
     * Validates an image and returns its metadata.
     *
     * `contentHash` is the SHA-256 hash of the decoded image bytes (not of the
     * Base64 string). Chat attachments use it for retry dedupe, analogous to
     * the Story dedupe.
     *
     * @return array{image: string, mimeType: string, width: int, height: int, sizeBytes: int, contentHash: string}
     * @throws \InvalidArgumentException On validation failure
     */
    public function validateWithMetadata(
        string $imageData,
        ?int $maxSize = null,
        ?int $maxDimension = null,
        ?float $expectedRatio = null,
        bool $generateThumbnail = true,
    ): array {
        $validated = $this->validate($imageData, $maxSize, $maxDimension, $expectedRatio, $generateThumbnail);

        $decoded = base64_decode($validated, true);
        if ($decoded === false) {
            throw new \InvalidArgumentException('invalid_image_encoding');
        }

        $imageInfo = @getimagesizefromstring($decoded);
        if ($imageInfo === false) {
            throw new \InvalidArgumentException('invalid_image_format');
        }

        return [
            'image' => $validated,
            'mimeType' => (string) $imageInfo['mime'],
            'width' => (int) $imageInfo[0],
            'height' => (int) $imageInfo[1],
            'sizeBytes' => strlen($decoded),
            'contentHash' => hash('sha256', $decoded),
        ];
    }

    /**
     * Validates a static sticker image (PNG or WebP) with real transparency.
     *
     * Enforces:
     * - Base64 validity, max byte size and max dimensions
     * - MIME type in `image/png`, `image/webp`
     * - Static image only (rejects APNG and animated WebP)
     * - At least one pixel with alpha < opaque
     *
     * @return array{image: string, mimeType: string, width: int, height: int, sizeBytes: int, contentHash: string}
     * @throws \InvalidArgumentException On validation failure
     */
    public function validateStickerWithMetadata(
        string $imageData,
        int $maxSize = self::MAX_IMAGE_SIZE,
        int $maxDimension = self::MAX_IMAGE_DIMENSION,
    ): array {
        if ($imageData === '') {
            throw new \InvalidArgumentException('invalid_image');
        }

        $decoded = base64_decode($imageData, true);
        if ($decoded === false) {
            $this->logger->warning('ImageService: sticker base64 decode failed');
            throw new \InvalidArgumentException('invalid_image_encoding');
        }

        $decodedSize = strlen($decoded);
        if ($decodedSize > $maxSize) {
            throw new \InvalidArgumentException('image_too_large');
        }

        $imageInfo = @getimagesizefromstring($decoded);
        if ($imageInfo === false) {
            throw new \InvalidArgumentException('invalid_image_format');
        }

        $mimeType = (string) $imageInfo['mime'];
        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];

        if (!in_array($mimeType, self::STICKER_MIME_TYPES, true)) {
            throw new \InvalidArgumentException('unsupported_image_format');
        }

        if ($width > $maxDimension || $height > $maxDimension) {
            throw new \InvalidArgumentException('image_dimensions_too_large');
        }

        if (self::isAnimatedImage($decoded, $mimeType)) {
            throw new \InvalidArgumentException('animated_image_not_supported');
        }

        if (!$this->hasTransparentPixel($decoded)) {
            throw new \InvalidArgumentException('image_missing_alpha');
        }

        try {
            $this->media->thumbnail($imageData, preserveAlpha: true);
        } catch (\Throwable $e) {
            $this->logger->debug('ImageService: sticker thumbnail generation failed: ' . $e->getMessage());
        }

        return [
            'image' => $imageData,
            'mimeType' => $mimeType,
            'width' => $width,
            'height' => $height,
            'sizeBytes' => $decodedSize,
            'contentHash' => hash('sha256', $decoded),
        ];
    }

    /**
     * Detects animated PNG (APNG `acTL` chunk) or animated WebP (`VP8X`
     * animation flag or `ANIM`/`ANMF` chunk).
     */
    public static function isAnimatedImage(string $decoded, string $mimeType): bool
    {
        if ($mimeType === 'image/png') {
            return self::isAnimatedPng($decoded);
        }
        if ($mimeType === 'image/webp') {
            return self::isAnimatedWebp($decoded);
        }
        return false;
    }

    private static function isAnimatedPng(string $decoded): bool
    {
        $len = strlen($decoded);
        if ($len < 24 || substr($decoded, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return false;
        }

        $offset = 8;
        while ($offset + 8 <= $len) {
            $chunkLenUnpacked = unpack('N', substr($decoded, $offset, 4));
            if ($chunkLenUnpacked === false) {
                return false;
            }
            $chunkLen = (int) $chunkLenUnpacked[1];
            $chunkType = substr($decoded, $offset + 4, 4);

            if ($chunkType === 'acTL') {
                return true;
            }
            if ($chunkType === 'IDAT' || $chunkType === 'IEND') {
                return false;
            }

            if ($chunkLen < 0 || $offset + 12 + $chunkLen > $len) {
                return false;
            }
            $offset += 12 + $chunkLen;
        }

        return false;
    }

    private static function isAnimatedWebp(string $decoded): bool
    {
        $len = strlen($decoded);
        if ($len < 12 || substr($decoded, 0, 4) !== 'RIFF' || substr($decoded, 8, 4) !== 'WEBP') {
            return false;
        }

        $offset = 12;
        while ($offset + 8 <= $len) {
            $fourCc = substr($decoded, $offset, 4);
            $chunkSizeUnpacked = unpack('V', substr($decoded, $offset + 4, 4));
            if ($chunkSizeUnpacked === false) {
                return false;
            }
            $chunkSize = (int) $chunkSizeUnpacked[1];

            if ($fourCc === 'ANIM' || $fourCc === 'ANMF') {
                return true;
            }
            if ($fourCc === 'VP8X' && $chunkSize >= 1 && $offset + 9 <= $len) {
                $flags = ord($decoded[$offset + 8]);
                if (($flags & 0x02) !== 0) {
                    return true;
                }
            }

            $step = 8 + $chunkSize + ($chunkSize & 1);
            if ($chunkSize < 0 || $offset + $step > $len) {
                return false;
            }
            $offset += $step;
        }

        return false;
    }

    private function hasTransparentPixel(string $decoded): bool
    {
        if (!function_exists('imagecreatefromstring')) {
            $this->logger->warning('ImageService: GD unavailable for sticker alpha validation');
            throw new \InvalidArgumentException('image_validation_unavailable');
        }

        $image = @imagecreatefromstring($decoded);
        if ($image === false) {
            throw new \InvalidArgumentException('invalid_image_format');
        }

        if (!imageistruecolor($image) && function_exists('imagepalettetotruecolor')) {
            imagepalettetotruecolor($image);
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $isTrueColor = imageistruecolor($image);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $colorIndex = imagecolorat($image, $x, $y);
                if ($colorIndex === false) {
                    continue;
                }
                if ($isTrueColor) {
                    // GD 7-bit alpha: 0 = fully opaque, 127 = fully transparent.
                    if ((($colorIndex >> 24) & 0x7F) > 0) {
                        return true;
                    }
                } else {
                    $rgba = imagecolorsforindex($image, $colorIndex);
                    if (($rgba['alpha'] ?? 0) > 0) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}