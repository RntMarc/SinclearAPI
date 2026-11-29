<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Minecraft\MinecraftServerAddresses;

/**
 * Parsing und Validierung der optionalen Serveradressen fuer den Live-Status.
 * Ohne Datenbank testbar.
 */
final class MinecraftServerAddressesTest extends TestCase
{
    public function testEmptyConfigurationHasNoAddresses(): void
    {
        $addresses = new MinecraftServerAddresses('');

        self::assertSame([], $addresses->all());
        self::assertNull($addresses->forServer('MedionSMP'));
        self::assertNull($addresses->forServer(null));
        self::assertNull($addresses->forServer(''));
    }

    public function testParsesTrimmedPairsWithAndWithoutPort(): void
    {
        $addresses = new MinecraftServerAddresses(
            ' MedionSMP = play.medionsmp.de:25565 , Creative=creative.medionsmp.de ',
        );

        self::assertSame(
            [
                'MedionSMP' => 'play.medionsmp.de:25565',
                'Creative' => 'creative.medionsmp.de',
            ],
            $addresses->all(),
        );
        self::assertSame('play.medionsmp.de:25565', $addresses->forServer('MedionSMP'));
        self::assertSame('creative.medionsmp.de', $addresses->forServer('Creative'));
        self::assertNull($addresses->forServer('Unknown'));
    }

    public function testIgnoresInvalidPairs(): void
    {
        $addresses = new MinecraftServerAddresses(
            'NoAddress,=play.example.de,Bad Id=play.example.de,'
            . 'BadPort=play.example.de:0,TooHigh=play.example.de:70000,'
            . 'BadChars=play example.de,Valid=play.example.de',
        );

        self::assertSame(['Valid' => 'play.example.de'], $addresses->all());
    }

    public function testLastPairWinsForDuplicates(): void
    {
        $addresses = new MinecraftServerAddresses(
            'MedionSMP=old.example.de,MedionSMP=new.example.de',
        );

        self::assertSame('new.example.de', $addresses->forServer('MedionSMP'));
    }
}
