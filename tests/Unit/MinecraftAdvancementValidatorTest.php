<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Minecraft\MinecraftAdvancementValidator;
use Sinclear\Api\Services\Minecraft\MinecraftValidationException;

final class MinecraftAdvancementValidatorTest extends TestCase
{
    private MinecraftAdvancementValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new MinecraftAdvancementValidator();
    }

    public function testCatalogAndPlayersAreNormalized(): void
    {
        $result = $this->validator->validate($this->payload());

        self::assertSame('MedionSMP', $result['serverId']);
        self::assertSame('world', $result['world']);
        self::assertSame('2026-12-14 20:00:00.000', $result['collectedAt']);
        self::assertNotNull($result['catalog']);
        self::assertSame('minecraft:story/mine_stone', $result['catalog'][0]['key']);
        self::assertSame('task', $result['catalog'][0]['frame']);
        self::assertFalse($result['catalog'][0]['hidden']);
        self::assertCount(1, $result['players']);
        self::assertSame('minecraft:story/mine_stone', $result['players'][0]['completed'][0]['key']);
        self::assertSame('2026-12-14 18:10:00.000', $result['players'][0]['completed'][0]['completedAt']);
    }

    public function testCatalogOnlyAndPlayersOnlyAreAllowed(): void
    {
        $catalogOnly = $this->payload();
        $catalogOnly['players'] = [];
        self::assertNotNull($this->validator->validate($catalogOnly)['catalog']);

        $playersOnly = $this->payload();
        unset($playersOnly['catalog']);
        $result = $this->validator->validate($playersOnly);
        self::assertNull($result['catalog']);
        self::assertCount(1, $result['players']);
    }

    public function testEmptyPayloadIsRejected(): void
    {
        $payload = $this->payload();
        $payload['catalog'] = [];
        $payload['players'] = [];

        self::assertSame('required', $this->details($payload)['players']);
    }

    public function testInvalidFrameAndDuplicateCatalogKey(): void
    {
        $payload = $this->payload();
        $payload['catalog'][0]['frame'] = 'legendary';
        $payload['catalog'][] = $payload['catalog'][0];

        $details = $this->details($payload);
        self::assertSame('invalid_frame', $details['catalog.0.frame']);
        self::assertSame('duplicate_key', $details['catalog.1.key']);
    }

    public function testInvalidCompletedTimestamp(): void
    {
        $payload = $this->payload();
        $payload['players'][0]['completed'][0]['completedAt'] = '2026-12-14T18:10:00';

        self::assertSame('invalid_timestamp', $this->details($payload)['players.0.completed.0.completedAt']);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function details(array $payload): array
    {
        try {
            $this->validator->validate($payload);
        } catch (MinecraftValidationException $e) {
            $map = [];
            foreach ($e->details as $detail) {
                $map[$detail['field']] = $detail['error'];
            }
            return $map;
        }

        self::fail('expected validation exception');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'schemaVersion' => 1,
            'serverId' => 'MedionSMP',
            'world' => 'world',
            'collectedAt' => '2026-12-14T20:00:00Z',
            'catalogHash' => str_repeat('a', 64),
            'catalog' => [[
                'key' => 'minecraft:story/mine_stone',
                'parent' => 'minecraft:story/root',
                'root' => 'minecraft:story/root',
                'frame' => 'task',
                'titleKey' => 'advancements.story.mine_stone.title',
                'title' => 'Stone Age',
                'descriptionKey' => 'advancements.story.mine_stone.description',
                'description' => 'Mine Stone with your new Pickaxe',
                'icon' => 'minecraft:wooden_pickaxe',
                'hidden' => false,
            ]],
            'players' => [[
                'uuid' => 'f6d584ff-9577-472b-9aa2-88b7878eac37',
                'name' => 'Notch',
                'completed' => [[
                    'key' => 'minecraft:story/mine_stone',
                    'completedAt' => '2026-12-14T18:10:00Z',
                ]],
            ]],
        ];
    }
}
