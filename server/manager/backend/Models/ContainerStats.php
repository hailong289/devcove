<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Support\AtomicFile;
use Manager\Support\Config;
use Manager\Support\DockerEndpoint;
use Manager\Support\DockerLiveState;
use Manager\Support\JsonFile;

final class ContainerStats
{
    public const MAX_NAMES = 40;
    /** History: one point per container every STEP seconds, kept for WINDOW seconds (sampled by bin/ticker.php). */
    public const HISTORY_STEP = 15;
    public const HISTORY_WINDOW = 3600;

    /**
     * CPU/RAM for the named running containers. CPU is the delta against the previous
     * poll (one-shot stats have no precpu sample), so it is null on the first call.
     *
     * @param list<string> $names
     * @return array<string, array{cpu_percent: float|null, mem_bytes: int, mem_limit: int}>
     */
    public function forNames(array $names): array
    {
        $states = DockerLiveState::statesByName();
        $previous = JsonFile::readObject($this->samplesPath()) ?? [];
        $samples = [];
        $result = [];
        foreach (array_slice(array_unique($names), 0, self::MAX_NAMES) as $name) {
            if (($states[$name] ?? null) !== 'running') {
                continue;
            }
            $raw = DockerEndpoint::request('GET', '/containers/' . rawurlencode($name) . '/stats?stream=false&one-shot=true', timeout: 3.0);
            $stats = $raw === null ? null : json_decode($raw, true);
            if (!is_array($stats)) {
                continue;
            }
            $row = self::compute($stats, is_array($previous[$name] ?? null) ? $previous[$name] : null);
            $samples[$name] = $row['sample'];
            $result[$name] = $row['stats'];
        }
        AtomicFile::write($this->samplesPath(), (string) json_encode($samples + $previous));
        $this->record($result, time());

        return $result;
    }

    /**
     * Last hour per container as [unix time, cpu percent, mem bytes] points, oldest first (Dashboard).
     *
     * @return array<string, list<array{0: int, 1: float, 2: int}>>
     */
    public function history(): array
    {
        $history = $this->readHistory();
        ksort($history);

        return $history;
    }

    /** @return list<string> Running containers on the stack network (sites, PHP, infra, tunnels), not the rest of the host. */
    public function stackNames(): array
    {
        $network = SiteTunnel::stackNetwork();
        if ($network === '') {
            return [];
        }
        $filters = rawurlencode((string) json_encode(['network' => [$network], 'status' => ['running']]));
        $rows = json_decode((string) DockerEndpoint::request('GET', '/containers/json?filters=' . $filters, timeout: 5.0), true);
        $names = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = ltrim((string) ($row['Names'][0] ?? ''), '/');
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** @param list<string> $names containers that were removed for good (e.g. a deleted lab) */
    public function forget(array $names): void
    {
        $drop = array_flip($names);
        AtomicFile::write($this->historyPath(), (string) json_encode(array_diff_key($this->readHistory(), $drop)));
        AtomicFile::write($this->samplesPath(), (string) json_encode(array_diff_key(JsonFile::readObject($this->samplesPath()) ?? [], $drop)));
    }

    /** @param array<string, array{cpu_percent: float|null, mem_bytes: int, mem_limit: int}> $result */
    public function record(array $result, int $now): void
    {
        $history = self::appendHistory($this->readHistory(), $result, $now);
        AtomicFile::write($this->historyPath(), (string) json_encode($history));
    }

    /**
     * @param array<string, list<array{0: int, 1: float, 2: int}>> $history
     * @param array<string, array{cpu_percent: float|null, mem_bytes: int, mem_limit: int}> $result
     * @return array<string, list<array{0: int, 1: float, 2: int}>>
     */
    public static function appendHistory(array $history, array $result, int $now): array
    {
        foreach ($result as $name => $row) {
            $points = $history[$name] ?? [];
            $last = end($points);
            if ($row['cpu_percent'] !== null && (!is_array($last) || $now - (int) $last[0] >= self::HISTORY_STEP - 1)) {
                $points[] = [$now, $row['cpu_percent'], $row['mem_bytes']];
            }
            $history[$name] = $points;
        }
        // Old points expire; a name with none left (container gone for an hour) stops being watched.
        foreach ($history as $name => $points) {
            $points = array_values(array_filter($points, static fn ($p): bool => is_array($p) && $now - (int) $p[0] <= self::HISTORY_WINDOW));
            if ($points === [] && !isset($result[$name])) {
                unset($history[$name]);
            } else {
                $history[$name] = $points;
            }
        }

        return $history;
    }

    /** @return array<string, list<array{0: int, 1: float, 2: int}>> */
    private function readHistory(): array
    {
        return JsonFile::readObject($this->historyPath()) ?? [];
    }

    private function historyPath(): string
    {
        return Config::runtimePath() . '/container-history.json';
    }

    /**
     * @param array<string, mixed> $stats Docker /stats body
     * @param array{cpu?: int|float, system?: int|float}|null $previous
     * @return array{sample: array{cpu: int|float, system: int|float}, stats: array{cpu_percent: float|null, mem_bytes: int, mem_limit: int}}
     */
    public static function compute(array $stats, ?array $previous): array
    {
        $cpu = $stats['cpu_stats']['cpu_usage']['total_usage'] ?? 0;
        $system = $stats['cpu_stats']['system_cpu_usage'] ?? 0;
        $online = (int) ($stats['cpu_stats']['online_cpus'] ?? 0)
            ?: count($stats['cpu_stats']['cpu_usage']['percpu_usage'] ?? []) ?: 1;
        $percent = null;
        if ($previous !== null) {
            $cpuDelta = $cpu - ($previous['cpu'] ?? 0);
            $systemDelta = $system - ($previous['system'] ?? 0);
            if ($cpuDelta >= 0 && $systemDelta > 0) {
                $percent = round($cpuDelta / $systemDelta * $online * 100, 1);
            }
        }
        // Same as `docker stats`: page cache does not count (inactive_file on cgroup v2, cache on v1).
        $memory = $stats['memory_stats'] ?? [];
        $cache = $memory['stats']['inactive_file'] ?? $memory['stats']['cache'] ?? 0;

        return [
            'sample' => ['cpu' => $cpu, 'system' => $system],
            'stats' => [
                'cpu_percent' => $percent,
                'mem_bytes' => max(0, (int) ($memory['usage'] ?? 0) - (int) $cache),
                'mem_limit' => (int) ($memory['limit'] ?? 0),
            ],
        ];
    }

    private function samplesPath(): string
    {
        return Config::runtimePath() . '/container-stats.json';
    }
}
