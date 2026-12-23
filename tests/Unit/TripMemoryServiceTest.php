<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\TripMemoryService;

final class TripMemoryServiceTest extends TestCase
{
    public function testAllDayTripWindowIncludesOneDayBufferInTripTimezone(): void
    {
        $trip = [
            'state' => 'active',
            'allDay' => 1,
            'timezone' => 'Europe/Berlin', // Sommerzeit UTC+2 im August
            'startDate' => '2026-08-10',
            'endDate' => '2026-08-12',
        ];

        // 2026-08-08 21:59:59 UTC = 2026-08-08 23:59:59 CEST -> vor dem Puffer (-1 Tag = 2026-08-09)
        self::assertFalse(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-08-08 21:59:59', new DateTimeZone('UTC'))));
        // 2026-08-08 22:00:00 UTC = 2026-08-09 00:00:00 CEST -> genau im Puffer
        self::assertTrue(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-08-08 22:00:00', new DateTimeZone('UTC'))));
        // Mitten in der Reise
        self::assertTrue(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-08-11 12:00:00', new DateTimeZone('UTC'))));
        // 2026-08-13 21:59:59 UTC = 2026-08-13 23:59:59 CEST -> Ende des Puffers (+1 Tag)
        self::assertTrue(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-08-13 21:59:59', new DateTimeZone('UTC'))));
        // 2026-08-13 22:00:00 UTC = 2026-08-14 00:00:00 CEST -> außerhalb
        self::assertFalse(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-08-13 22:00:00', new DateTimeZone('UTC'))));
    }

    public function testTimedTripWindowIncludesOneDayBuffer(): void
    {
        $trip = [
            'state' => 'active',
            'allDay' => 0,
            'timezone' => 'UTC',
            'startAt' => '2026-09-10 10:00:00',
            'endAt' => '2026-09-12 18:00:00',
        ];

        self::assertFalse(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-09-09 09:59:59', new DateTimeZone('UTC'))));
        self::assertTrue(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-09-09 10:00:00', new DateTimeZone('UTC'))));
        self::assertTrue(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-09-13 18:00:00', new DateTimeZone('UTC'))));
        self::assertFalse(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-09-13 18:00:01', new DateTimeZone('UTC'))));
    }

    public function testNonActiveTripIsNeverInWindow(): void
    {
        $trip = [
            'state' => 'planning',
            'allDay' => 1,
            'timezone' => 'Europe/Berlin',
            'startDate' => '2026-08-10',
            'endDate' => '2026-08-12',
        ];

        self::assertFalse(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-08-11 12:00:00', new DateTimeZone('UTC'))));

        $trip['state'] = 'cancelled';
        self::assertFalse(TripMemoryService::isTripInWindow($trip, new DateTimeImmutable('2026-08-11 12:00:00', new DateTimeZone('UTC'))));
    }

    public function testBuildEntryFilenameAndSlugify(): void
    {
        $name = TripMemoryService::buildEntryFilename(
            new DateTimeImmutable('2026-08-15 12:30:00', new DateTimeZone('UTC')),
            new DateTimeZone('Europe/Berlin'),
            'Max Müller!',
            '550e8400-e29b-41d4-a716-446655440000',
            'png',
        );

        self::assertSame('2026-08-15_14-30_max-mueller_550e8400.png', $name);
        self::assertSame('suedtirol-2026', TripMemoryService::slugify('Südtirol 2026!'));
        self::assertSame('fallback', TripMemoryService::slugify('!!!', 'fallback'));
    }

    public function testDetectImageExtensionFromMagicBytes(): void
    {
        self::assertSame('png', TripMemoryService::detectImageExtension("\x89PNG\r\n\x1a\nxxxx"));
        self::assertSame('webp', TripMemoryService::detectImageExtension('RIFF1234WEBPxxxx'));
        self::assertSame('jpg', TripMemoryService::detectImageExtension("\xFF\xD8\xFF\xE0xxxx"));
        self::assertSame('jpg', TripMemoryService::detectImageExtension('unknown'));
    }
}
