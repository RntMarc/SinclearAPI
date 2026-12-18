<?php

declare(strict_types=1);

namespace Sinclear\Api\Services\Games\Siege;

use DateTimeImmutable;
use DateTimeZone;
use Sinclear\Api\Services\Games\GameStatsCache;

/**
 * Budget- und Quota-Waechter fuer die stats.cc API.
 *
 * Wertet die `x-quota-*`-Header jeder Antwort aus und kombiniert sie mit einem
 * lokalen UTC-Tageszaehler, damit das strengere Monatslimit des Free-Tiers
 * (5.000/Monat ~= 161/Tag statt 250/Tag) zuverlaessig eingehalten wird.
 *
 * Ein konfigurierbarer Puffer (`reserve`) bleibt fuer interaktive Nutzeraktionen
 * (Account-Verknuepfung und On-Demand-Match-Details) reserviert.
 */
final class SiegeQuotaGuard
{
    private const string CACHE_KEY = 'quota';
    private const int STATE_TTL = 2592000; // 30 Tage

    /** @var callable(): int */
    private $clock;

    /**
     * @param (callable(): int)|null $clock Optionaler Zeitgeber (Unix-Sekunden) fuer Tests
     */
    public function __construct(
        private readonly GameStatsCache $cache,
        private readonly int $dailyBudget = 155,
        private readonly int $reserve = 25,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Prueft, ob der Hintergrund-Cron mindestens `$needed` Requests ausgeben
     * darf, ohne das Tages-/Monatsbudget oder die interaktive Reserve zu
     * unterschreiten.
     *
     * @phpstan-impure
     */
    public function canSpendForCron(int $needed = 1): bool
    {
        return $this->availableForCron() >= max(1, $needed);
    }

    /**
     * Anzahl der Requests, die der Cron im aktuellen UTC-Tag noch sicher
     * verbrauchen darf.
     */
    public function availableForCron(): int
    {
        $now = ($this->clock)();
        $state = $this->loadState($now);

        $dailyCap = $this->effectiveDailyBudget($state, $now);
        $reserve = $this->effectiveReserve($state, $now);

        // Lokal verbleibendes Tagesbudget abzueglich interaktiver Reserve.
        $localRemaining = max(0, $dailyCap - $reserve - $state['localUsedToday']);

        $headerRemaining = $this->activeHeaderRemaining($state, $now);
        if ($headerRemaining === null) {
            return $localRemaining;
        }

        // Wenn das Monatsfenster (z. B. 5.000) das naechste Limit ist, das
        // Restkontingent gleichmaessig auf die verbleibenden Tage verteilen.
        $headerLimit = $state['headerLimit'];
        if ($headerLimit !== null && $headerLimit >= 1000) {
            $daysLeft = $this->remainingUtcDaysInMonth($now);
            $pacedDaily = (int) floor($headerRemaining / $daysLeft);
            $headerForCron = max(0, $pacedDaily - $reserve);

            return min($localRemaining, $headerForCron, max(0, $headerRemaining - $reserve));
        }

        return min($localRemaining, max(0, $headerRemaining - $reserve));
    }

    /**
     * Prueft, ob noch Quota fuer interaktive Aktionen (Verknuepfung,
     * On-Demand-Match-Detail) verfuegbar ist.
     */
    public function canSpendInteractive(): bool
    {
        $now = ($this->clock)();
        $state = $this->loadState($now);
        $headerRemaining = $this->activeHeaderRemaining($state, $now);

        if ($headerRemaining !== null && $headerRemaining <= 0) {
            return false;
        }

        return true;
    }

    /**
     * Zeichnet eine Antwort auf, die gegen die Quota gezaehlt wurde (oder
     * aktualisiert die Header-Standsdaten).
     */
    public function recordResponse(
        bool $countedAgainstQuota,
        ?int $quotaLimit = null,
        ?int $quotaRemaining = null,
        ?int $quotaReset = null,
    ): void {
        $now = ($this->clock)();
        $state = $this->loadState($now);

        if ($countedAgainstQuota) {
            $state['localUsedToday']++;
        }

        if ($quotaLimit !== null && $quotaLimit >= 0) {
            $state['headerLimit'] = $quotaLimit;
        }
        if ($quotaRemaining !== null && $quotaRemaining >= 0) {
            $state['headerRemaining'] = $quotaRemaining;
        }
        if ($quotaReset !== null && $quotaReset > 0) {
            $state['headerReset'] = $quotaReset;
        }

        $state['updatedAt'] = $now;

        $this->cache->writeAux(SiegeIntegration::SLUG, self::CACHE_KEY, $state);
    }

    /**
     * Markiert das aktuelle Fenster als erschoepft (z. B. nach 429 quota_exceeded).
     */
    public function recordQuotaExceeded(?int $retryAfter, ?int $quotaReset = null): void
    {
        $now = ($this->clock)();
        $state = $this->loadState($now);

        $state['headerRemaining'] = 0;
        if ($quotaReset !== null && $quotaReset > $now) {
            $state['headerReset'] = $quotaReset;
        } elseif ($retryAfter !== null && $retryAfter > 0) {
            $state['headerReset'] = $now + $retryAfter;
        } else {
            // Fallback: naechste UTC-Mitternacht.
            $state['headerReset'] = $this->nextUtcMidnight($now);
        }
        $state['updatedAt'] = $now;

        $this->cache->writeAux(SiegeIntegration::SLUG, self::CACHE_KEY, $state);
    }

    /**
     * Gibt den aktuellen Quota-Zustand fuer Logging/Debugging zurueck.
     *
     * @return array{utcDate: string, localUsedToday: int, dailyBudget: int, reserve: int, availableForCron: int, headerLimit: int|null, headerRemaining: int|null, headerReset: int|null}
     */
    public function snapshot(): array
    {
        $now = ($this->clock)();
        $state = $this->loadState($now);

        return [
            'utcDate' => $state['utcDate'],
            'localUsedToday' => $state['localUsedToday'],
            'dailyBudget' => $this->effectiveDailyBudget($state, $now),
            'reserve' => $this->effectiveReserve($state, $now),
            'availableForCron' => $this->availableForCron(),
            'headerLimit' => $state['headerLimit'],
            'headerRemaining' => $this->activeHeaderRemaining($state, $now),
            'headerReset' => $state['headerReset'],
        ];
    }

    /**
     * @return array{utcDate: string, localUsedToday: int, headerLimit: int|null, headerRemaining: int|null, headerReset: int|null, updatedAt: int}
     */
    private function loadState(int $now): array
    {
        $today = gmdate('Y-m-d', $now);
        $raw = $this->cache->readAux(SiegeIntegration::SLUG, self::CACHE_KEY, self::STATE_TTL);

        $state = [
            'utcDate' => $today,
            'localUsedToday' => 0,
            'headerLimit' => null,
            'headerRemaining' => null,
            'headerReset' => null,
            'updatedAt' => $now,
        ];

        if (!is_array($raw)) {
            return $state;
        }

        if (($raw['utcDate'] ?? null) === $today) {
            $state['localUsedToday'] = max(0, (int) ($raw['localUsedToday'] ?? 0));
        }

        $headerReset = isset($raw['headerReset']) ? (int) $raw['headerReset'] : null;
        if ($headerReset !== null && $headerReset > $now) {
            $state['headerLimit'] = isset($raw['headerLimit']) ? max(0, (int) $raw['headerLimit']) : null;
            $state['headerRemaining'] = isset($raw['headerRemaining']) ? max(0, (int) $raw['headerRemaining']) : null;
            $state['headerReset'] = $headerReset;
        }

        return $state;
    }

    /**
     * @param array{headerLimit: int|null, headerRemaining: int|null, headerReset: int|null} $state
     */
    private function activeHeaderRemaining(array $state, int $now): ?int
    {
        if ($state['headerRemaining'] === null) {
            return null;
        }

        if ($state['headerReset'] !== null && $now >= $state['headerReset']) {
            return null;
        }

        return $state['headerRemaining'];
    }

    /**
     * @param array{headerLimit: int|null, headerReset: int|null} $state
     */
    private function effectiveDailyBudget(array $state, int $now): int
    {
        $budget = max(1, $this->dailyBudget);

        // In der Sandbox liegt das Tageslimit (100) unter dem Standard-Free-Budget (155).
        if (
            $state['headerLimit'] !== null
            && $state['headerLimit'] > 0
            && $state['headerLimit'] < 1000
            && ($state['headerReset'] === null || $now < $state['headerReset'])
        ) {
            return min($budget, $state['headerLimit']);
        }

        return $budget;
    }

    /**
     * @param array{headerLimit: int|null, headerReset: int|null} $state
     */
    private function effectiveReserve(array $state, int $now): int
    {
        $budget = $this->effectiveDailyBudget($state, $now);
        $reserve = max(0, $this->reserve);

        // Reserve auf maximal 25 % des effektiven Tagesbudgets deckeln, damit
        // der Cron in kleinen Sandboxes arbeitsfaehig bleibt.
        return min($reserve, (int) floor($budget * 0.25));
    }

    private function remainingUtcDaysInMonth(int $now): int
    {
        $dt = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('UTC'));
        $daysInMonth = (int) $dt->format('t');
        $currentDay = (int) $dt->format('j');

        return max(1, $daysInMonth - $currentDay + 1);
    }

    private function nextUtcMidnight(int $now): int
    {
        $dt = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('UTC'));

        return $dt->modify('tomorrow midnight')->getTimestamp();
    }
}
