<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Controllers\StoryController;
use Sinclear\Api\Services\NotificationPreferenceService;
use Sinclear\Api\Services\StoryOverlayService;
use Sinclear\Api\Services\TripMemoryService;

final class StoryOverlayServiceTest extends TestCase
{
    public function testExtractMentionedUserIdsDeduplicatesAndExcludesAuthor(): void
    {
        $overlays = [
            ['type' => 'mention', 'targetId' => 'user-2'],
            ['type' => 'mention', 'targetId' => 'user-1'],
            ['type' => 'recipe', 'targetId' => 'recipe-1'],
            ['type' => 'mention', 'targetId' => 'user-2'],
            ['type' => 'mention', 'targetId' => 'user-3'],
        ];

        self::assertSame(
            ['user-2', 'user-3'],
            StoryOverlayService::extractMentionedUserIds($overlays, 'user-1'),
        );
    }

    public function testExtractForumPostLabelHandlesStructuredContent(): void
    {
        self::assertSame(
            'Sommerfest im Park',
            StoryOverlayService::extractForumPostLabel([
                'type' => 'text',
                'content' => json_encode(['text' => "  Sommerfest\nim   Park  "]),
            ]),
        );

        self::assertSame(
            'Musik-Beitrag',
            StoryOverlayService::extractForumPostLabel([
                'type' => 'music',
                'content' => json_encode([]),
            ]),
        );

        self::assertSame(
            'https://example.org',
            StoryOverlayService::extractForumPostLabel([
                'type' => 'web',
                'content' => json_encode(['urls' => ['https://example.org']]),
            ]),
        );
    }

    public function testNormalizeLabelTruncatesAndFallsBack(): void
    {
        self::assertSame('Fallback', StoryOverlayService::normalizeLabel('   ', 'Fallback'));
        $long = str_repeat('a', 160);
        $normalized = StoryOverlayService::normalizeLabel($long, 'Fallback');
        self::assertLessThanOrEqual(120, mb_strwidth($normalized));
    }

    public function testStoryMentionIsRegisteredInNotificationPreferences(): void
    {
        self::assertContains('story_mention', NotificationPreferenceService::KNOWN_TYPES);
    }

    public function testOverlayServiceIsRequiredForDependencyInjection(): void
    {
        // PHP-DI füllt optionale Parameter mit Default (null) nicht per Autowiring.
        foreach ([StoryController::class, TripMemoryService::class] as $class) {
            $constructor = (new \ReflectionClass($class))->getConstructor();
            self::assertNotNull($constructor);
            $parameter = null;
            foreach ($constructor->getParameters() as $candidate) {
                if ($candidate->getName() === 'overlayService') {
                    $parameter = $candidate;
                    break;
                }
            }

            self::assertNotNull($parameter);
            self::assertFalse($parameter->isOptional());
            self::assertFalse($parameter->allowsNull());
        }
    }
}
