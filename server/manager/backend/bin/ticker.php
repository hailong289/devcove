#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Background loop started next to nginx + php-fpm (see CMD in docker_files/manager.Dockerfile):
 * stops public tunnels whose nginx/Apache container stopped and samples CPU/RAM history of the stack's containers (Dashboard).
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Manager\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use Manager\Models\ContainerStats;
use Manager\Models\SiteTunnel;
use Manager\Support\DockerLiveState;

while (true) {
    DockerLiveState::resetCache();
    try {
        SiteTunnel::stopOrphaned();
    } catch (Throwable $e) {
        fwrite(STDERR, 'ticker tunnels: ' . $e->getMessage() . "\n");
    }
    try {
        $stats = new ContainerStats();
        $stats->forNames($stats->stackNames());
    } catch (Throwable $e) {
        fwrite(STDERR, 'ticker stats: ' . $e->getMessage() . "\n");
    }
    sleep(ContainerStats::HISTORY_STEP);
}
