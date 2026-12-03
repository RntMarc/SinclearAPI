<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Announcement\AnnouncementInput;

/**
 * Validierung der Ankuendigungs-Eingaben (ohne Datenbank testbar).
 */
final class AnnouncementInputTest extends TestCase
{
    public function testNormalizesFullInput(): void
    {
        $data = AnnouncementInput::normalize([
            'title' => '  Wartung heute Abend  ',
            'text' => 'Der Server ist ab 22 Uhr kurz offline.',
            'severity' => 'warning',
            'linkUrl' => '/forum',
            'linkLabel' => 'Zum Forum',
            'isActive' => 'true',
            'validFrom' => '2026-12-03T18:00:00+01:00',
            'validUntil' => null,
        ]);

        self::assertSame('Wartung heute Abend', $data['title']);
        self::assertSame('warning', $data['severity']);
        self::assertSame('/forum', $data['linkUrl']);
        self::assertSame('Zum Forum', $data['linkLabel']);
        self::assertTrue($data['isActive']);
        self::assertSame('2026-12-03 17:00:00', $data['validFrom']);
        self::assertNull($data['validUntil']);
    }

    public function testNaiveWallTimeUsesAdminTimezone(): void
    {
        $data = AnnouncementInput::normalize([
            'title' => 'Test',
            'text' => 'Test',
            'validUntil' => '2026-12-24T18:30',
        ]);

        // Europe/Berlin ist im Dezember UTC+1.
        self::assertSame('2026-12-24 17:30:00', $data['validUntil']);
    }

    public function testAllowsOnlyAppRoutesAndHttpsLinks(): void
    {
        self::assertTrue(AnnouncementInput::isValidLink('/forum'));
        self::assertTrue(AnnouncementInput::isValidLink('https://sinclear.de/hilfe'));
        self::assertFalse(AnnouncementInput::isValidLink('//evil.example'));
        self::assertFalse(AnnouncementInput::isValidLink('http://sinclear.de'));
        self::assertFalse(AnnouncementInput::isValidLink('javascript:alert(1)'));
    }

    public function testRejectsMissingTitleAndInvalidSeverity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('title_required');
        AnnouncementInput::normalize(['text' => 'Text']);
    }

    public function testRejectsInvalidSeverity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_severity');
        AnnouncementInput::normalize([
            'title' => 'Titel',
            'text' => 'Text',
            'severity' => 'urgent',
        ]);
    }

    public function testRejectsInvalidLink(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_link_url');
        AnnouncementInput::normalize([
            'title' => 'Titel',
            'text' => 'Text',
            'linkUrl' => 'http://insecure.example',
        ]);
    }

    public function testRejectsInvertedWindow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_validity_window');

        $data = AnnouncementInput::normalize([
            'title' => 'Titel',
            'text' => 'Text',
            'validFrom' => '2026-12-05T10:00:00Z',
            'validUntil' => '2026-12-04T10:00:00Z',
        ]);
        AnnouncementInput::assertValidityWindow($data['validFrom'], $data['validUntil']);
    }

    public function testDropsLabelWithoutLink(): void
    {
        $data = AnnouncementInput::normalize([
            'title' => 'Titel',
            'text' => 'Text',
            'linkUrl' => null,
            'linkLabel' => 'Mehr',
        ]);

        self::assertNull($data['linkUrl']);
        self::assertNull($data['linkLabel']);
    }

    public function testPartialInputOnlyContainsGivenFields(): void
    {
        $data = AnnouncementInput::normalize(['isActive' => false], true);

        self::assertSame(['isActive' => false], $data);
    }
}
