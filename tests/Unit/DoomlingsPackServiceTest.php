<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Repository\DoomlingsCardRepository;
use Sinclear\Api\Services\Doomlings\DoomlingsPackService;

final class DoomlingsPackServiceTest extends TestCase
{
    private string $tmpRoot;

    protected function setUp(): void
    {
        $this->tmpRoot = sys_get_temp_dir() . '/doomlings_pack_test_' . bin2hex(random_bytes(6));
        mkdir($this->tmpRoot . '/pack/cards', 0750, true);
    }

    protected function tearDown(): void
    {
        $this->rmTree($this->tmpRoot);
    }

    public function testValidatePackDirectoryAcceptsValidCanonicalPack(): void
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            true,
        );
        self::assertIsString($png);

        file_put_contents($this->tmpRoot . '/pack/cards/trait-adorable.png', $png);
        file_put_contents($this->tmpRoot . '/pack/cards.json', json_encode([
            'schemaVersion' => 1,
            'cards' => [
                [
                    'cardKey' => 'trait-adorable',
                    'edition' => 'first_edition',
                    'cardType' => 'trait',
                    'subtypes' => ['effectless'],
                    'colors' => ['purple'],
                    'points' => 4,
                    'copies' => 1,
                    'image' => 'cards/trait-adorable.png',
                    'en' => ['name' => 'Adorable', 'text' => '', 'flavor' => ''],
                    'de' => ['name' => 'Bezaubernd', 'text' => '', 'flavor' => ''],
                    'finalCatastrophe' => null,
                ],
            ],
        ]));

        $repo = (new \ReflectionClass(DoomlingsCardRepository::class))->newInstanceWithoutConstructor();
        $svc = new DoomlingsPackService($repo, new NullLogger(), $this->tmpRoot);

        $validated = $svc->validatePackDirectory($this->tmpRoot . '/pack');
        self::assertSame(1, $validated['meta']['cardCount']);
        self::assertNotEmpty($validated['meta']['packHash']);
        self::assertSame('trait-adorable', $validated['cards'][0]['cardKey']);
    }

    public function testValidatePackDirectoryRejectsInvalidImageName(): void
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            true,
        );
        file_put_contents($this->tmpRoot . '/pack/cards/WRONG.png', (string) $png);
        file_put_contents($this->tmpRoot . '/pack/cards.json', json_encode([
            'schemaVersion' => 1,
            'cards' => [
                [
                    'cardKey' => 'trait-adorable',
                    'cardType' => 'trait',
                    'colors' => ['purple'],
                    'image' => 'cards/WRONG.png',
                    'en' => ['name' => 'Adorable', 'text' => ''],
                ],
            ],
        ]));

        $repo = (new \ReflectionClass(DoomlingsCardRepository::class))->newInstanceWithoutConstructor();
        $svc = new DoomlingsPackService($repo, new NullLogger(), $this->tmpRoot);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_card_image_name:trait-adorable');
        $svc->validatePackDirectory($this->tmpRoot . '/pack');
    }

    public function testValidatePackDirectoryRejectsTypePrefixMismatch(): void
    {
        file_put_contents($this->tmpRoot . '/pack/cards.json', json_encode([
            'schemaVersion' => 1,
            'cards' => [
                [
                    'cardKey' => 'age-adorable',
                    'cardType' => 'trait',
                    'colors' => ['purple'],
                    'image' => 'cards/age-adorable.png',
                    'en' => ['name' => 'Adorable', 'text' => ''],
                ],
            ],
        ]));

        $repo = (new \ReflectionClass(DoomlingsCardRepository::class))->newInstanceWithoutConstructor();
        $svc = new DoomlingsPackService($repo, new NullLogger(), $this->tmpRoot);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('card_key_type_mismatch:age-adorable');
        $svc->validatePackDirectory($this->tmpRoot . '/pack');
    }

    private function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . '/' . $item;
            is_dir($p) ? $this->rmTree($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
