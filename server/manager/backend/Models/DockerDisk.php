<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\DockerEndpoint;

/**
 * Docker disk usage and the safe cleanups: dangling images (left by every rebuild) and unused build cache.
 * Volumes are never pruned here: they hold database data.
 */
final class DockerDisk
{
    /**
     * @return array<string, array<string, int>>
     */
    public function usage(): array
    {
        $raw = DockerEndpoint::request('GET', '/system/df', null, null, [200], null, 30.0);
        $df = $raw === null ? null : json_decode($raw, true);
        if (!is_array($df)) {
            throw new HttpException('terminal.docker_unavailable', 503);
        }

        return self::summarize($df);
    }

    /** @return array{reclaimed: int} */
    public function prune(string $target): array
    {
        $path = match ($target) {
            'images' => '/images/prune?filters=' . rawurlencode('{"dangling":["true"]}'),
            'build-cache' => '/build/prune',
            default => throw new HttpException('error.validation', 422),
        };
        $raw = DockerEndpoint::request('POST', $path, null, null, [200], null, 300.0);
        $result = $raw === null ? null : json_decode($raw, true);
        if (!is_array($result)) {
            throw new HttpException('docker_disk.prune_failed', 502);
        }

        return ['reclaimed' => (int) ($result['SpaceReclaimed'] ?? 0)];
    }

    /**
     * @param array<string, mixed> $df
     * @return array<string, array<string, int>>
     */
    public static function summarize(array $df): array
    {
        $images = ['count' => 0, 'size' => (int) ($df['LayersSize'] ?? 0), 'dangling_count' => 0, 'dangling_size' => 0];
        foreach ((array) ($df['Images'] ?? []) as $image) {
            $images['count']++;
            $tags = array_diff((array) ($image['RepoTags'] ?? []), ['<none>:<none>']);
            if ($tags === [] && (int) ($image['Containers'] ?? 0) <= 0) {
                $images['dangling_count']++;
                $images['dangling_size'] += max(0, (int) ($image['Size'] ?? 0) - max(0, (int) ($image['SharedSize'] ?? 0)));
            }
        }
        $containers = ['count' => 0, 'size' => 0];
        foreach ((array) ($df['Containers'] ?? []) as $container) {
            $containers['count']++;
            $containers['size'] += max(0, (int) ($container['SizeRw'] ?? 0));
        }
        $volumes = ['count' => 0, 'size' => 0];
        foreach ((array) ($df['Volumes'] ?? []) as $volume) {
            $volumes['count']++;
            $volumes['size'] += max(0, (int) ($volume['UsageData']['Size'] ?? 0));
        }
        $cache = ['size' => 0, 'reclaimable' => 0];
        foreach ((array) ($df['BuildCache'] ?? []) as $entry) {
            $size = max(0, (int) ($entry['Size'] ?? 0));
            $cache['size'] += $size;
            if (empty($entry['InUse']) && empty($entry['Shared'])) {
                $cache['reclaimable'] += $size;
            }
        }

        return ['images' => $images, 'containers' => $containers, 'volumes' => $volumes, 'build_cache' => $cache];
    }
}
