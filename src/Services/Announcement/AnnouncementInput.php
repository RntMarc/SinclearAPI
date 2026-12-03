<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Announcement;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Validiert und normalisiert Eingaben fuer Ankuendigungen.
 *
 * Ohne Datenbank testbar: Die Klasse prueft nur Felder und wandelt Zeitangaben
 * in UTC-DATETIME-Werte um. Admins duerfen Zeitfenster entweder als RFC 3339
 * (mit Offset, z. B. aus dem HTML-Formular) oder als naive Wandzeit in
 * `Europe/Berlin` senden.
 */
final class AnnouncementInput
{
    public const array SEVERITIES = ['info', 'warning', 'critical'];

    public const int MAX_TITLE_LENGTH = 120;
    public const int MAX_TEXT_LENGTH = 2000;
    public const int MAX_LINK_URL_LENGTH = 500;
    public const int MAX_LINK_LABEL_LENGTH = 60;

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed> Datenbankfertige Felder
     */
    public static function normalize(array $input, bool $partial = false): array
    {
        $data = [];

        if (!$partial || array_key_exists('title', $input)) {
            $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
            if ($title === '') {
                throw new InvalidArgumentException('title_required');
            }
            if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
                throw new InvalidArgumentException('title_too_long');
            }
            $data['title'] = $title;
        }

        if (!$partial || array_key_exists('text', $input)) {
            $text = is_string($input['text'] ?? null) ? trim($input['text']) : '';
            if ($text === '') {
                throw new InvalidArgumentException('text_required');
            }
            if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
                throw new InvalidArgumentException('text_too_long');
            }
            $data['text'] = $text;
        }

        if (!$partial || array_key_exists('severity', $input)) {
            $severity = $input['severity'] ?? 'info';
            if (!is_string($severity) || !in_array($severity, self::SEVERITIES, true)) {
                throw new InvalidArgumentException('invalid_severity');
            }
            $data['severity'] = $severity;
        }

        if (!$partial || array_key_exists('linkUrl', $input)) {
            $linkUrl = is_string($input['linkUrl'] ?? null) ? trim($input['linkUrl']) : '';
            if ($linkUrl === '') {
                $data['linkUrl'] = null;
            } elseif (mb_strlen($linkUrl) > self::MAX_LINK_URL_LENGTH) {
                throw new InvalidArgumentException('link_url_too_long');
            } elseif (!self::isValidLink($linkUrl)) {
                throw new InvalidArgumentException('invalid_link_url');
            } else {
                $data['linkUrl'] = $linkUrl;
            }
        }

        if (!$partial || array_key_exists('linkLabel', $input)) {
            $linkLabel = is_string($input['linkLabel'] ?? null) ? trim($input['linkLabel']) : '';
            if ($linkLabel === '') {
                $data['linkLabel'] = null;
            } elseif (mb_strlen($linkLabel) > self::MAX_LINK_LABEL_LENGTH) {
                throw new InvalidArgumentException('link_label_too_long');
            } else {
                $data['linkLabel'] = $linkLabel;
            }
        }

        // Ein Label ohne Ziel waere im Client unsichtbar.
        if (($data['linkUrl'] ?? null) === null && isset($data['linkLabel'])) {
            $data['linkLabel'] = null;
        }

        if (!$partial || array_key_exists('isActive', $input)) {
            $data['isActive'] = self::parseBool($input['isActive'] ?? true);
        }

        if (!$partial || array_key_exists('validFrom', $input)) {
            $data['validFrom'] = self::parseTimestamp($input['validFrom'] ?? null, 'invalid_valid_from');
        }

        if (!$partial || array_key_exists('validUntil', $input)) {
            $data['validUntil'] = self::parseTimestamp($input['validUntil'] ?? null, 'invalid_valid_until');
        }

        return $data;
    }

    /**
     * Interne App-Route (`/...`) oder absolute HTTPS-URL. Protokollrelative
     * URLs (`//host`) sind bewusst nicht erlaubt.
     */
    public static function isValidLink(string $url): bool
    {
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//');
        }

        return str_starts_with($url, 'https://') && strlen($url) > strlen('https://');
    }

    /**
     * Prueft ein Zeitfenster gegen bereits gespeicherte Werte.
     */
    public static function assertValidityWindow(?string $validFrom, ?string $validUntil): void
    {
        if ($validFrom === null || $validUntil === null) {
            return;
        }

        if ($validFrom >= $validUntil) {
            throw new InvalidArgumentException('invalid_validity_window');
        }
    }

    private static function parseTimestamp(mixed $value, string $errorCode): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException($errorCode);
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        try {
            // RFC 3339 (mit Offset) wird exakt uebernommen.
            if (preg_match('/[Zz]|[+-]\d{2}:\d{2}$/', $value) === 1) {
                return DateTimeValue::toDatabase(DateTimeValue::parseInstant($value));
            }

            // Naive Wandzeit (datetime-local / MySQL-Format) in der Admin-Zone.
            $normalized = str_replace('T', ' ', $value);
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $normalized) !== 1) {
                throw new InvalidArgumentException($errorCode);
            }
            if (strlen($normalized) === 16) {
                $normalized .= ':00';
            }

            $wallTime = new DateTimeImmutable(
                $normalized,
                DateTimeValue::assertTimeZone(DateTimeValue::DEFAULT_TIMEZONE),
            );

            return DateTimeValue::toDatabase($wallTime->setTimezone(new DateTimeZone('UTC')));
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException($errorCode);
        } catch (\Throwable) {
            throw new InvalidArgumentException($errorCode);
        }
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true', 'yes', 'on' => true,
                '0', 'false', 'no', 'off' => false,
                default => throw new InvalidArgumentException('invalid_is_active'),
            };
        }

        throw new InvalidArgumentException('invalid_is_active');
    }
}
