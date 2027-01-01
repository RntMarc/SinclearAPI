#!/usr/bin/env php
<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Sinclear\Api\Services\Doomlings\DoomlingsPackService;

require_once __DIR__ . '/../vendor/autoload.php';

$rootDir = dirname(__DIR__);
date_default_timezone_set('UTC');

$dotenv = Dotenv\Dotenv::createImmutable($rootDir);
$dotenv->safeLoad();

$containerBuilder = new ContainerBuilder();
$containerBuilder->addDefinitions($rootDir . '/config/dependencies.php');

$container = $containerBuilder->build();
$packService = $container->get(DoomlingsPackService::class);

$forceBump = in_array('--bump-cache', $argv, true);
$packDir = $packService->packDir();

if (!is_file($packDir . '/cards.json')) {
    echo "[SKIP] Kein Doomlings-Kartenpaket unter {$packDir}/cards.json gefunden.\n";
    exit(0);
}

try {
    $meta = $packService->syncFromDisk(null, $forceBump);
    echo sprintf(
        "[OK] Doomlings-Paket synchronisiert: %d Karten (%s), cacheGeneration=%d, packHash=%s\n",
        (int) ($meta['cardCount'] ?? 0),
        (string) ($meta['edition'] ?? 'unknown'),
        (int) ($meta['cacheGeneration'] ?? 1),
        substr((string) ($meta['packHash'] ?? ''), 0, 12),
    );
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[ERROR] Doomlings-Pack-Sync fehlgeschlagen: ' . $e->getMessage() . "\n");
    exit(1);
}
