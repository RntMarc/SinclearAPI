<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Services\DirectMessageService;
use Sinclear\Api\Services\ImageService;
use Sinclear\Api\Services\MediaService;

final class StickerValidationTest extends TestCase
{
    /** 1x1 opaque PNG (RGBA, alpha = 255). */
    private const string OPAQUE_PNG =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg==';

    /** 1x1 transparent PNG (RGBA, alpha = 0). */
    private const string TRANSPARENT_PNG =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /** 1x1 JPEG. */
    private const string JPEG_1X1 =
        '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    private function imageService(): ImageService
    {
        $logger = new NullLogger();
        return new ImageService($logger, new MediaService($logger));
    }

    public function testStaticPngIsNotDetectedAsAnimated(): void
    {
        $decoded = base64_decode(self::TRANSPARENT_PNG, true);
        self::assertIsString($decoded);
        self::assertFalse(ImageService::isAnimatedImage($decoded, 'image/png'));
    }

    public function testApngWithActlBeforeIdatIsDetectedAsAnimated(): void
    {
        $png = base64_decode(self::TRANSPARENT_PNG, true);
        self::assertIsString($png);

        $idatPos = strpos($png, 'IDAT');
        self::assertIsInt($idatPos);

        // Insert a minimal acTL chunk (length 8 + type + 8 bytes payload + CRC) right before IDAT's length field.
        $actl = pack('N', 8) . 'acTL' . pack('NN', 2, 0) . pack('N', 0);
        $apng = substr($png, 0, $idatPos - 4) . $actl . substr($png, $idatPos - 4);

        self::assertTrue(ImageService::isAnimatedImage($apng, 'image/png'));
    }

    public function testStaticWebpIsNotDetectedAsAnimated(): void
    {
        $vp8xPayload = pack('C', 0x10) . str_repeat("\x00", 9); // alpha flag only
        $body = 'WEBP' . 'VP8X' . pack('V', strlen($vp8xPayload)) . $vp8xPayload;
        $webp = 'RIFF' . pack('V', strlen($body)) . $body;

        self::assertFalse(ImageService::isAnimatedImage($webp, 'image/webp'));
    }

    public function testAnimatedWebpVp8xFlagIsDetected(): void
    {
        $vp8xPayload = pack('C', 0x12) . str_repeat("\x00", 9); // alpha + animation flag
        $body = 'WEBP' . 'VP8X' . pack('V', strlen($vp8xPayload)) . $vp8xPayload;
        $webp = 'RIFF' . pack('V', strlen($body)) . $body;

        self::assertTrue(ImageService::isAnimatedImage($webp, 'image/webp'));
    }

    public function testAnimatedWebpAnimChunkIsDetected(): void
    {
        $animPayload = str_repeat("\x00", 6);
        $body = 'WEBP' . 'ANIM' . pack('V', strlen($animPayload)) . $animPayload;
        $webp = 'RIFF' . pack('V', strlen($body)) . $body;

        self::assertTrue(ImageService::isAnimatedImage($webp, 'image/webp'));
    }

    public function testRejectsEmptyBase64(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_image');
        $this->imageService()->validateStickerWithMetadata('');
    }

    public function testRejectsJpegForSticker(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unsupported_image_format');
        $this->imageService()->validateStickerWithMetadata(self::JPEG_1X1);
    }

    public function testRejectsOversizedSticker(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('image_too_large');
        $this->imageService()->validateStickerWithMetadata(self::TRANSPARENT_PNG, maxSize: 10);
    }

    public function testRejectsAnimatedPngBeforeAlphaCheck(): void
    {
        $png = base64_decode(self::TRANSPARENT_PNG, true);
        self::assertIsString($png);
        $idatPos = strpos($png, 'IDAT');
        self::assertIsInt($idatPos);
        $actl = pack('N', 8) . 'acTL' . pack('NN', 2, 0) . pack('N', 0);
        $apng = substr($png, 0, $idatPos - 4) . $actl . substr($png, $idatPos - 4);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('animated_image_not_supported');
        $this->imageService()->validateStickerWithMetadata(base64_encode($apng));
    }

    public function testAcceptsTransparentPngWhenGdAvailable(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD extension not available locally');
        }

        $meta = $this->imageService()->validateStickerWithMetadata(self::TRANSPARENT_PNG);
        self::assertSame('image/png', $meta['mimeType']);
        self::assertSame(1, $meta['width']);
        self::assertSame(1, $meta['height']);
    }

    public function testRejectsOpaquePngWhenGdAvailable(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD extension not available locally');
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('image_missing_alpha');
        $this->imageService()->validateStickerWithMetadata(self::OPAQUE_PNG);
    }

    public function testBuildNotificationBodyForSticker(): void
    {
        self::assertSame(
            'Alice hat dir einen Sticker geschickt.',
            DirectMessageService::buildNotificationBody('Alice', '', 1, false, 'sticker'),
        );
        self::assertSame(
            'Alice hat mit einem Sticker auf deine Story geantwortet.',
            DirectMessageService::buildNotificationBody('Alice', '', 1, true, 'sticker'),
        );
        self::assertSame(
            'Alice hat dir ein Bild geschickt.',
            DirectMessageService::buildNotificationBody('Alice', '', 1, false, 'image'),
        );
    }
}
