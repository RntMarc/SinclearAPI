<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sinclear\Api\Services\Games\GameStatsCache;
use Sinclear\Api\Services\Games\Siege\SiegeQuotaGuard;

final class SiegeQuotaGuardTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/sinclear-siege-quota-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    public function testDailyBudgetRespectsReserveAndLocalCounter(): void
    {
        $now = strtotime('2026-12-10T12:00:00Z');
        $cache = new GameStatsCache($this->tmpDir, 3600);
        $guard = new SiegeQuotaGuard($cache, dailyBudget: 155, reserve: 25, clock: static fn (): int => $now);

        self::assertSame(130, $guard->availableForCron());
        self::assertTrue($guard->canSpendForCron(5));

        $guard->recordResponse(countedAgainstQuota: true, quotaLimit: 250, quotaRemaining: 249, quotaReset: $now + 43200);
        self::assertSame(129, $guard->availableForCron());
    }

    public function testSandboxHeaderLimitCapsBudgetAndReserve(): void
    {
        $now = strtotime('2026-12-10T12:00:00Z');
        $cache = new GameStatsCache($this->tmpDir, 3600);
        $guard = new SiegeQuotaGuard($cache, dailyBudget: 155, reserve: 25, clock: static fn (): int => $now);

        // Sandbox hat 100/Tag: effektives Budget = 100, Reserve gedeckelt auf 25% = 25 -> 75 max, nach 1 Call 74.
        $guard->recordResponse(countedAgainstQuota: true, quotaLimit: 100, quotaRemaining: 99, quotaReset: $now + 43200);

        self::assertSame(74, $guard->availableForCron());
    }

    public function testMonthlyHeaderPacesAcrossRemainingDays(): void
    {
        // 22. Dezember -> 10 verbleibende Tage (22..31). 600 Rest / 10 Tage = 60/Tag - 25 Reserve = 35.
        $now = strtotime('2026-12-22T10:00:00Z');
        $cache = new GameStatsCache($this->tmpDir, 3600);
        $guard = new SiegeQuotaGuard($cache, dailyBudget: 155, reserve: 25, clock: static fn (): int => $now);

        $guard->recordResponse(
            countedAgainstQuota: true,
            quotaLimit: 5000,
            quotaRemaining: 600,
            quotaReset: strtotime('2027-01-01T00:00:00Z'),
        );

        self::assertSame(35, $guard->availableForCron());
    }

    public function testQuotaExceededBlocksCronAndInteractiveUntilReset(): void
    {
        $now = strtotime('2026-12-10T12:00:00Z');
        $clock = static function () use (&$now): int {
            return $now;
        };

        $cache = new GameStatsCache($this->tmpDir, 3600);
        $guard = new SiegeQuotaGuard($cache, dailyBudget: 155, reserve: 25, clock: $clock);

        $guard->recordQuotaExceeded(retryAfter: 3600, quotaReset: $now + 3600);

        self::assertFalse($guard->canSpendForCron(1));
        self::assertFalse($guard->canSpendInteractive());

        // Nach dem Reset wieder frei.
        $now += 3601;
        self::assertTrue($guard->canSpendForCron(1));
        self::assertTrue($guard->canSpendInteractive());
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
