<?php

declare(strict_types=1);

namespace Sinclear\Api\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Sinclear\Api\Repository\OnFireRepository;
use Sinclear\Api\Services\Centrifugo\CentrifugoClientInterface;
use Sinclear\Api\Support\DateTimeValue;

/**
 * Tracks user interactions, maintains On Fire levels (1–10), serves bulk
 * status queries, and exposes admin configuration management.
 */
final class OnFireService
{
    public const int MAX_BULK_IDS = 100;

    /** @var array<string, mixed>|null */
    private ?array $configCache = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $rulesCache = null;

    public function __construct(
        private readonly OnFireRepository $repo,
        private readonly ?CentrifugoClientInterface $centrifugo = null,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Best-effort interaction recording. Never throws so calling features
     * (chat, stories, forum, etc.) can never break because of On Fire.
     *
     * @return bool True if points were recorded for this action.
     */
    public function record(string $userId, string $actionKey, string $scopeKey = ''): bool
    {
        if ($userId === '' || $actionKey === '') {
            return false;
        }

        try {
            return $this->doRecord($userId, $actionKey, $scopeKey);
        } catch (\Throwable $e) {
            $this->logger?->warning('on_fire_record_failed', [
                'userId' => $userId,
                'actionKey' => $actionKey,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Best-effort recording for chat actions: uses the peer user ID in 1:1
     * chats and the conversation ID in group chats.
     */
    public function recordChatInteraction(
        string $userId,
        string $conversationId,
        string $actionKey,
    ): bool {
        if ($userId === '' || $conversationId === '') {
            return false;
        }

        try {
            $otherUserId = $this->repo->findOtherParticipant($conversationId, $userId);
            $scopeKey = $otherUserId ?? ('group:' . $conversationId);
            return $this->doRecord($userId, $actionKey, $scopeKey);
        } catch (\Throwable $e) {
            $this->logger?->warning('on_fire_chat_record_failed', [
                'userId' => $userId,
                'conversationId' => $conversationId,
                'actionKey' => $actionKey,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Best-effort recording for BeyondMC events identified by Minecraft UUID.
     */
    public function recordForMinecraftUuid(string $minecraftUuid, string $actionKey, string $scopeKey = ''): bool
    {
        try {
            $userId = $this->repo->findUserIdByMinecraftUuid($minecraftUuid);
            if ($userId === null) {
                return false;
            }
            return $this->doRecord($userId, $actionKey, $scopeKey);
        } catch (\Throwable $e) {
            $this->logger?->warning('on_fire_minecraft_record_failed', [
                'uuid' => $minecraftUuid,
                'actionKey' => $actionKey,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Record an explicit foreground app visit and return the compact own status.
     *
     * @return array<string, mixed>
     */
    public function recordVisit(string $userId): array
    {
        $recorded = $this->record($userId, 'app_visit');
        $me = $this->getMe($userId);
        $me['recorded'] = $recorded;
        return $me;
    }

    /**
     * Bulk status lookup for visible avatars. Returns only active users.
     *
     * @param list<mixed> $userIds
     * @return array<string, array{level: int, expiresAt: string}>
     */
    public function getStatusBulk(array $userIds): array
    {
        $config = $this->getConfig();
        if (!$config['enabled']) {
            return [];
        }

        $cleanIds = [];
        foreach ($userIds as $id) {
            if (is_string($id) && trim($id) !== '') {
                $cleanIds[] = trim($id);
            }
        }
        $cleanIds = array_values(array_unique(array_slice($cleanIds, 0, self::MAX_BULK_IDS)));
        if ($cleanIds === []) {
            return [];
        }

        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $rows = $this->repo->getActiveStatusesBulk($cleanIds, $nowUtc);
        $result = [];
        foreach ($rows as $uid => $row) {
            $result[$uid] = [
                'level' => $row['level'],
                'expiresAt' => self::formatUtc($row['expiresAt']),
            ];
        }

        return $result;
    }

    /**
     * Detailed own progress for profile card, dashboard widget, and rule list.
     *
     * @return array<string, mixed>
     */
    public function getMe(string $userId): array
    {
        $config = $this->getConfig();
        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $timezone = $this->resolveUserTimezone($userId, $config['defaultTimezone']);
        $dayDate = OnFireCalculator::dayDateForInstant($nowUtc, $timezone);
        $summary = $this->repo->getDailySummary($userId, $dayDate);
        $thresholds = $config['levelThresholds'];
        $todayLevel = OnFireCalculator::computeLevel($summary['points'], $thresholds);
        $next = OnFireCalculator::computeNextTarget($todayLevel, $thresholds);

        $statusRow = $this->repo->getStatus($userId);
        $activeLevel = 0;
        $expiresAt = null;
        if ($statusRow !== null && $config['enabled']) {
            $expiresInstant = DateTimeValue::fromDatabase($statusRow['expiresAt']);
            if ($expiresInstant !== null && $expiresInstant > $nowUtc) {
                $activeLevel = $statusRow['activeLevel'];
                $expiresAt = DateTimeValue::formatInstant($expiresInstant, new DateTimeZone('UTC'));
            }
        }

        $breakdownMap = $this->repo->getDailyBreakdownByAction($userId, $dayDate);
        $rulesBreakdown = [];
        foreach ($this->getRules() as $rule) {
            $key = $rule['actionKey'];
            $entry = $breakdownMap[$key] ?? ['count' => 0, 'points' => 0];
            $rulesBreakdown[] = [
                'actionKey' => $key,
                'label' => $rule['label'],
                'category' => $rule['category'],
                'description' => $rule['description'],
                'enabled' => $rule['enabled'],
                'pointsPerAction' => $rule['points'],
                'dailyMaxCount' => $rule['dailyMaxCount'],
                'scope' => $rule['scope'],
                'cooldownSeconds' => $rule['cooldownSeconds'],
                'todayCount' => $entry['count'],
                'todayPoints' => $entry['points'],
            ];
        }

        return [
            'enabled' => $config['enabled'],
            'activeLevel' => $activeLevel,
            'todayPoints' => $summary['points'],
            'todayLevel' => $todayLevel,
            'nextLevel' => $next['nextLevel'],
            'nextThreshold' => $next['nextThreshold'],
            'currentThreshold' => $todayLevel > 0 ? ($thresholds[$todayLevel - 1] ?? 0) : 0,
            'levelThresholds' => $thresholds,
            'expiresAt' => $expiresAt,
            'dayDate' => $dayDate,
            'timezone' => $timezone,
            'minActiveMode' => $config['minActiveMode'],
            'rules' => $rulesBreakdown,
        ];
    }

    /**
     * Full admin overview: global config, all rules, and active users snapshot.
     *
     * @return array<string, mixed>
     */
    public function getAdminOverview(): array
    {
        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $config = $this->repo->getConfig();
        $config['updatedAt'] = $config['updatedAt'] !== null ? self::formatUtc($config['updatedAt']) : null;

        $activeUsers = array_map(static fn (array $u): array => [
            'userId' => $u['userId'],
            'name' => $u['name'],
            'image' => $u['image'],
            'activeLevel' => $u['activeLevel'],
            'activeFromDay' => $u['activeFromDay'],
            'expiresAt' => self::formatUtc($u['expiresAt']),
            'todayPoints' => $u['todayPoints'],
        ], $this->repo->listActiveUsersForAdmin($nowUtc));

        $rules = array_map(static function (array $r): array {
            $r['updatedAt'] = self::formatUtc($r['updatedAt']);
            return $r;
        }, $this->repo->listRules());

        return [
            'config' => $config,
            'rules' => $rules,
            'activeUsers' => $activeUsers,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateConfig(array $input, ?string $updatedBy): array
    {
        $fields = OnFireCalculator::validateConfigUpdate($input);
        $this->repo->updateConfig($fields, $updatedBy);
        $this->configCache = null;

        $config = $this->repo->getConfig();
        $config['updatedAt'] = $config['updatedAt'] !== null ? self::formatUtc($config['updatedAt']) : null;
        return $config;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateRule(string $actionKey, array $input): array
    {
        $existing = $this->repo->findRule($actionKey);
        if ($existing === null) {
            throw new InvalidArgumentException('rule_not_found');
        }

        $fields = OnFireCalculator::validateRuleUpdate($input);
        $this->repo->updateRule($actionKey, $fields);
        $this->rulesCache = null;

        $updated = $this->repo->findRule($actionKey);
        if ($updated === null) {
            throw new InvalidArgumentException('rule_not_found');
        }
        $updated['updatedAt'] = self::formatUtc($updated['updatedAt']);
        return $updated;
    }

    private function doRecord(string $userId, string $actionKey, string $scopeKey): bool
    {
        $config = $this->getConfig();
        if (!$config['enabled']) {
            return false;
        }

        $rules = $this->getRules();
        $rule = $rules[$actionKey] ?? null;
        if ($rule === null || !$rule['enabled'] || $rule['points'] <= 0) {
            return false;
        }

        $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $timezone = $this->resolveUserTimezone($userId, $config['defaultTimezone']);
        $dayDate = OnFireCalculator::dayDateForInstant($nowUtc, $timezone);

        $cooldownSeconds = (int) $rule['cooldownSeconds'];
        if ($cooldownSeconds > 0) {
            $since = $nowUtc->modify("-{$cooldownSeconds} seconds");
            if ($this->repo->hasEventWithinCooldown($userId, $actionKey, $since)) {
                return false;
            }
        }

        $effectiveScope = $rule['scope'] === 'global' ? '' : trim($scopeKey);
        $dailyMax = (int) $rule['dailyMaxCount'];
        if ($dailyMax > 0) {
            $filterScope = $rule['scope'] === 'global' ? null : $effectiveScope;
            $count = $this->repo->countEventsForDay($userId, $actionKey, $dayDate, $filterScope);
            if ($count >= $dailyMax) {
                return false;
            }
        }

        $eventId = bin2hex(random_bytes(16));
        $points = (int) $rule['points'];
        $this->repo->insertEvent($eventId, $userId, $actionKey, $effectiveScope, $points, $dayDate, $nowUtc);

        $todayPoints = $this->repo->incrementDailySummary($userId, $dayDate, $points);
        $newLevel = OnFireCalculator::computeLevel($todayPoints, $config['levelThresholds']);
        $this->repo->updateDailySummaryLevel($userId, $dayDate, $newLevel);

        $currentRaw = $this->repo->getStatus($userId);
        $current = null;
        if ($currentRaw !== null) {
            $exp = DateTimeValue::fromDatabase($currentRaw['expiresAt']);
            $reached = DateTimeValue::fromDatabase($currentRaw['levelReachedAt']);
            if ($exp !== null && $reached !== null) {
                $current = [
                    'activeLevel' => $currentRaw['activeLevel'],
                    'activeFromDay' => $currentRaw['activeFromDay'],
                    'expiresAt' => $exp,
                    'levelReachedAt' => $reached,
                ];
            }
        }

        $update = OnFireCalculator::resolveStatusUpdate(
            $current,
            $newLevel,
            $dayDate,
            $nowUtc,
            $timezone,
            $config['minActiveMode'],
        );

        if ($update !== null) {
            $this->repo->upsertStatus(
                $userId,
                $update['activeLevel'],
                $update['activeFromDay'],
                $update['expiresAt'],
                $update['levelReachedAt'],
            );

            if ($update['levelChanged']) {
                $this->publishStatusUpdate(
                    $userId,
                    $update['activeLevel'],
                    DateTimeValue::formatInstant($update['expiresAt'], new DateTimeZone('UTC')),
                    $todayPoints,
                );
            }
        }

        return true;
    }

    private function publishStatusUpdate(
        string $userId,
        int $level,
        string $expiresAt,
        int $todayPoints,
    ): void {
        if ($this->centrifugo === null) {
            return;
        }

        try {
            $this->centrifugo->publish('user:' . $userId, [
                'type' => 'on_fire_updated',
                'userId' => $userId,
                'level' => $level,
                'expiresAt' => $expiresAt,
                'todayPoints' => $todayPoints,
            ]);
        } catch (\Throwable $e) {
            $this->logger?->warning('on_fire_publish_failed', [
                'userId' => $userId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @return array{enabled: bool, minActiveMode: string, defaultTimezone: string, eventRetentionDays: int, levelThresholds: list<int>, updatedAt: string|null, updatedBy: string|null} */
    private function getConfig(): array
    {
        if ($this->configCache === null) {
            $this->configCache = $this->repo->getConfig();
        }
        return $this->configCache;
    }

    /** @return array<string, array<string, mixed>> */
    private function getRules(): array
    {
        if ($this->rulesCache === null) {
            $map = [];
            foreach ($this->repo->listRules() as $rule) {
                $map[$rule['actionKey']] = $rule;
            }
            $this->rulesCache = $map;
        }
        return $this->rulesCache;
    }

    private function resolveUserTimezone(string $userId, string $fallback): string
    {
        $raw = $this->repo->getUserTimezone($userId, $fallback);
        try {
            return DateTimeValue::assertTimeZone($raw)->getName();
        } catch (InvalidArgumentException) {
            try {
                return DateTimeValue::assertTimeZone($fallback)->getName();
            } catch (InvalidArgumentException) {
                return DateTimeValue::DEFAULT_TIMEZONE;
            }
        }
    }

    private static function formatUtc(string $dbValue): string
    {
        $instant = DateTimeValue::fromDatabase($dbValue);
        if ($instant === null) {
            return $dbValue;
        }
        return DateTimeValue::formatInstant($instant, new DateTimeZone('UTC'));
    }
}
