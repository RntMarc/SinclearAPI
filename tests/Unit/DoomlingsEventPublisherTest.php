<?php

declare(strict_types=1);

namespace Sinclear\Api\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sinclear\Api\Controllers\CentrifugoProxyController;
use Sinclear\Api\Repository\DoomlingsMatchRepository;
use Sinclear\Api\Services\Centrifugo\DoomlingsEventPublisher;
use Sinclear\Api\Services\Doomlings\DoomlingsMatchService;
use Sinclear\Api\Services\OnFireService;

final class DoomlingsEventPublisherTest extends TestCase
{
    public function testPublishMatchUpdatedTargetsDoomlingsChannel(): void
    {
        $client = new FakeCentrifugoClient();
        $publisher = new DoomlingsEventPublisher($client, new NullLogger());

        $publisher->publishMatchUpdated('match-1', 4, 'action_applied', ['seat' => 1]);

        self::assertSame('doomlings:match-1', $client->publishedChannel);
        self::assertFalse($client->publishedSkipHistory);
        self::assertSame([
            'type' => 'doomlings_match_updated',
            'matchId' => 'match-1',
            'stateVersion' => 4,
            'eventType' => 'action_applied',
            'meta' => ['seat' => 1],
        ], $client->publishedData);
    }

    public function testPresentUserIdsReturnsActiveSubscribers(): void
    {
        $client = new FakeCentrifugoClient();
        $client->presenceResult = [
            'user-1' => ['client' => 'c-1', 'user' => 'user-1'],
            'user-2' => ['client' => 'c-2', 'user' => 'user-2'],
        ];
        $publisher = new DoomlingsEventPublisher($client, new NullLogger());

        self::assertSame(['user-1', 'user-2'], $publisher->presentUserIds('match-1'));
    }

    public function testDependenciesWireOptionalDoomlingsDependencies(): void
    {
        $definitions = require __DIR__ . '/../../config/dependencies.php';

        self::assertArrayHasKey(CentrifugoProxyController::class, $definitions);
        self::assertArrayHasKey(DoomlingsMatchService::class, $definitions);

        $proxyDef = $definitions[CentrifugoProxyController::class]->getDefinition(CentrifugoProxyController::class);
        $proxyParams = $proxyDef->getConstructorInjection()?->getParameters() ?? [];
        self::assertArrayHasKey(4, $proxyParams);
        self::assertSame(DoomlingsMatchRepository::class, $proxyParams[4]->getTargetEntryName());

        $matchDef = $definitions[DoomlingsMatchService::class]->getDefinition(DoomlingsMatchService::class);
        $matchParams = $matchDef->getConstructorInjection()?->getParameters() ?? [];
        self::assertArrayHasKey(10, $matchParams);
        self::assertSame(OnFireService::class, $matchParams[10]->getTargetEntryName());
    }
}
