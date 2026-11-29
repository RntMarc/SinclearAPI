<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Minecraft;

/**
 * Optionale oeffentliche Serveradressen (`serverId` → `host[:port]`).
 *
 * Die API fragt die Adressen selbst nie ab. Sie werden nur in den
 * Lese-Antworten mitgeliefert, damit Clients den Live-Status direkt bei einem
 * Status-Anbieter (z. B. mcstatus.io) abrufen koennen, statt jede
 * Status-Aktualisierung ueber die API zu leiten.
 *
 * Quelle ist `MINECRAFT_SERVER_ADDRESSES` (Format:
 * `ServerId=host:port,ServerId2=host`). Ungueltige Paare werden ignoriert,
 * damit ein Tippfehler in der Konfiguration keine kaputte Antwort erzeugt.
 */
final readonly class MinecraftServerAddresses
{
    private const string SERVER_ID_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';
    private const string ADDRESS_PATTERN = '/^[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?$/';

    /** @var array<string, string> */
    private array $addresses;

    public function __construct(string $raw)
    {
        $addresses = [];
        foreach (explode(',', $raw) as $pair) {
            $pair = trim($pair);
            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }

            [$serverId, $address] = explode('=', $pair, 2);
            $serverId = trim($serverId);
            $address = trim($address);

            if (preg_match(self::SERVER_ID_PATTERN, $serverId) !== 1
                || !self::isValidAddress($address)
            ) {
                continue;
            }

            $addresses[$serverId] = $address;
        }

        $this->addresses = $addresses;
    }

    /**
     * Oeffentliche Adresse eines Servers oder `null`, wenn keine hinterlegt ist.
     */
    public function forServer(?string $serverId): ?string
    {
        if ($serverId === null || $serverId === '') {
            return null;
        }

        return $this->addresses[$serverId] ?? null;
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        return $this->addresses;
    }

    private static function isValidAddress(string $address): bool
    {
        if (preg_match(self::ADDRESS_PATTERN, $address) !== 1) {
            return false;
        }

        $colon = strrpos($address, ':');
        if ($colon === false) {
            return true;
        }

        $port = (int) substr($address, $colon + 1);

        return $port >= 1 && $port <= 65535;
    }
}
