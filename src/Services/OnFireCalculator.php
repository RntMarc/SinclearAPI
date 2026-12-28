<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Pure, database-free calculations and validations for the On Fire system.
 */
final class OnFireCalculator
{
    public const int MIN_LEVEL = 1;
    public const int MAX_LEVEL = 10;

    /** @var list<int> */
    public const array DEFAULT_THRESHOLDS = [10, 14, 18, 23, 29, 36, 44, 53, 64, 76];

    /** @var list<string> */
    public const array ALLOWED_MODES = ['end_of_next_day', 'rolling_24h'];

    /** @var list<string> */
    public const array ALLOWED_SCOPES = ['global', 'per_contact', 'per_target'];

    /**
     * Compute the level (0..10) for the given daily point total.
     *
     * @param list<int> $thresholds Strictly ascending list of 10 positive integers.
     */
    public static function computeLevel(int $points, array $thresholds): int
    {
        if ($points <= 0) {
            return 0;
        }

        $level = 0;
        foreach ($thresholds as $index => $threshold) {
            if ($index >= self::MAX_LEVEL) {
                break;
            }
            if ($points >= $threshold) {
                $level = $index + 1;
            } else {
                break;
            }
        }

        return $level;
    }

    /**
     * Compute the next level target for progress UI.
     *
     * @param list<int> $thresholds
     * @return array{nextLevel: int|null, nextThreshold: int|null}
     */
    public static function computeNextTarget(int $todayLevel, array $thresholds): array
    {
        if ($todayLevel >= self::MAX_LEVEL) {
            return ['nextLevel' => null, 'nextThreshold' => null];
        }

        $nextIndex = max(0, $todayLevel);
        if (!isset($thresholds[$nextIndex])) {
            return ['nextLevel' => null, 'nextThreshold' => null];
        }

        return [
            'nextLevel' => $nextIndex + 1,
            'nextThreshold' => (int) $thresholds[$nextIndex],
        ];
    }

    /**
     * Return the civil day (`Y-m-d`) for an instant in the given IANA timezone.
     */
    public static function dayDateForInstant(DateTimeImmutable $utcNow, string $timezone): string
    {
        $tz = DateTimeValue::assertTimeZone($timezone);
        return $utcNow->setTimezone($tz)->format('Y-m-d');
    }

    /**
     * Compute the expiry instant (in UTC) when a level is reached/updated.
     *
     * - `end_of_next_day`: 23:59:59.999 of the following civil day in the user's
     *   timezone (guarantees >= 24h even if reached at 23:30).
     * - `rolling_24h`: exact `now + 24 hours`.
     */
    public static function computeExpiresAt(
        DateTimeImmutable $utcNow,
        string $timezone,
        string $mode,
    ): DateTimeImmutable {
        $utc = new DateTimeZone('UTC');
        $nowUtc = $utcNow->setTimezone($utc);

        if ($mode === 'rolling_24h') {
            return $nowUtc->modify('+24 hours');
        }

        $tz = DateTimeValue::assertTimeZone($timezone);
        $local = $nowUtc->setTimezone($tz);
        $nextDayEnd = $local
            ->modify('+1 day')
            ->setTime(23, 59, 59, 999000);

        return $nextDayEnd->setTimezone($utc);
    }

    /**
     * Decide whether and how `OnFireStatus` should be updated when the user's
     * points for `$dayDate` reach `$newLevel`.
     *
     * Returns `null` if no change is needed.
     *
     * @param array{activeLevel: int, activeFromDay: string, expiresAt: DateTimeImmutable, levelReachedAt: DateTimeImmutable}|null $current
     * @return array{activeLevel: int, activeFromDay: string, expiresAt: DateTimeImmutable, levelReachedAt: DateTimeImmutable, levelChanged: bool}|null
     */
    public static function resolveStatusUpdate(
        ?array $current,
        int $newLevel,
        string $dayDate,
        DateTimeImmutable $utcNow,
        string $timezone,
        string $mode,
    ): ?array {
        if ($newLevel < self::MIN_LEVEL) {
            return null;
        }

        $newExpires = self::computeExpiresAt($utcNow, $timezone, $mode);
        $isExpired = $current === null || $current['expiresAt'] <= $utcNow;

        if ($isExpired) {
            return [
                'activeLevel' => $newLevel,
                'activeFromDay' => $dayDate,
                'expiresAt' => $newExpires,
                'levelReachedAt' => $utcNow->setTimezone(new DateTimeZone('UTC')),
                'levelChanged' => true,
            ];
        }

        if ($newLevel > $current['activeLevel']) {
            return [
                'activeLevel' => $newLevel,
                'activeFromDay' => $dayDate,
                'expiresAt' => $newExpires,
                'levelReachedAt' => $utcNow->setTimezone(new DateTimeZone('UTC')),
                'levelChanged' => true,
            ];
        }

        if ($newLevel === $current['activeLevel'] && $newExpires > $current['expiresAt']) {
            return [
                'activeLevel' => $newLevel,
                'activeFromDay' => $dayDate,
                'expiresAt' => $newExpires,
                'levelReachedAt' => $current['levelReachedAt'],
                'levelChanged' => false,
            ];
        }

        // Keep existing higher level until its expiresAt.
        return null;
    }

    /**
     * Validate a 10-element strictly ascending list of positive integer thresholds.
     *
     * @param mixed $value
     * @return list<int>
     * @throws InvalidArgumentException
     */
    public static function validateThresholds(mixed $value): array
    {
        if (!is_array($value) || count($value) !== self::MAX_LEVEL) {
            throw new InvalidArgumentException('invalid_level_thresholds');
        }

        $result = [];
        $previous = 0;
        foreach (array_values($value) as $item) {
            if (!is_int($item) && !(is_string($item) && preg_match('/^\d+$/', trim($item)) === 1)) {
                throw new InvalidArgumentException('invalid_level_thresholds');
            }
            $int = (int) $item;
            if ($int <= $previous || $int > 100000) {
                throw new InvalidArgumentException('invalid_level_thresholds');
            }
            $result[] = $int;
            $previous = $int;
        }

        return $result;
    }

    /**
     * Validate and normalize an admin update payload for `OnFireConfig`.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function validateConfigUpdate(array $input): array
    {
        $fields = [];

        if (array_key_exists('enabled', $input)) {
            $fields['enabled'] = self::toBoolInt($input['enabled'], 'invalid_enabled');
        }

        if (array_key_exists('minActiveMode', $input)) {
            $mode = is_string($input['minActiveMode']) ? trim($input['minActiveMode']) : '';
            if (!in_array($mode, self::ALLOWED_MODES, true)) {
                throw new InvalidArgumentException('invalid_min_active_mode');
            }
            $fields['minActiveMode'] = $mode;
        }

        if (array_key_exists('defaultTimezone', $input)) {
            $tz = is_string($input['defaultTimezone']) ? trim($input['defaultTimezone']) : '';
            try {
                $fields['defaultTimezone'] = DateTimeValue::assertTimeZone($tz)->getName();
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException('invalid_timezone');
            }
        }

        if (array_key_exists('eventRetentionDays', $input)) {
            $days = self::toNonNegativeInt($input['eventRetentionDays'], 'invalid_retention_days');
            if ($days < 1 || $days > 365) {
                throw new InvalidArgumentException('invalid_retention_days');
            }
            $fields['eventRetentionDays'] = $days;
        }

        if (array_key_exists('levelThresholds', $input)) {
            $fields['levelThresholds'] = self::validateThresholds($input['levelThresholds']);
        }

        if ($fields === []) {
            throw new InvalidArgumentException('no_fields_to_update');
        }

        return $fields;
    }

    /**
     * Validate and normalize an admin update payload for `OnFireRule`.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function validateRuleUpdate(array $input): array
    {
        $fields = [];

        if (array_key_exists('enabled', $input)) {
            $fields['enabled'] = self::toBoolInt($input['enabled'], 'invalid_enabled');
        }

        if (array_key_exists('points', $input)) {
            $points = self::toNonNegativeInt($input['points'], 'invalid_points');
            if ($points > 1000) {
                throw new InvalidArgumentException('invalid_points');
            }
            $fields['points'] = $points;
        }

        if (array_key_exists('dailyMaxCount', $input)) {
            $max = self::toNonNegativeInt($input['dailyMaxCount'], 'invalid_daily_max_count');
            if ($max > 10000) {
                throw new InvalidArgumentException('invalid_daily_max_count');
            }
            $fields['dailyMaxCount'] = $max;
        }

        if (array_key_exists('scope', $input)) {
            $scope = is_string($input['scope']) ? trim($input['scope']) : '';
            if (!in_array($scope, self::ALLOWED_SCOPES, true)) {
                throw new InvalidArgumentException('invalid_scope');
            }
            $fields['scope'] = $scope;
        }

        if (array_key_exists('cooldownSeconds', $input)) {
            $cooldown = self::toNonNegativeInt($input['cooldownSeconds'], 'invalid_cooldown_seconds');
            if ($cooldown > 604800) {
                throw new InvalidArgumentException('invalid_cooldown_seconds');
            }
            $fields['cooldownSeconds'] = $cooldown;
        }

        if ($fields === []) {
            throw new InvalidArgumentException('no_fields_to_update');
        }

        return $fields;
    }

    private static function toBoolInt(mixed $value, string $error): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if ($value === 0 || $value === 1 || $value === '0' || $value === '1') {
            return (int) $value;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if ($lower === 'true' || $lower === 'on') {
                return 1;
            }
            if ($lower === 'false' || $lower === 'off' || $lower === '') {
                return 0;
            }
        }
        throw new InvalidArgumentException($error);
    }

    private static function toNonNegativeInt(mixed $value, string $error): int
    {
        if (is_int($value)) {
            if ($value < 0) {
                throw new InvalidArgumentException($error);
            }
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        throw new InvalidArgumentException($error);
    }
}
