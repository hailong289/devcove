<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Models\Labs\BaseLab;
use Manager\Models\Labs\LabDriver;
use Manager\Models\Labs\MongoShardingLab;
use Manager\Models\Labs\MysqlReplicationLab;
use Manager\Models\Labs\PostgresReplicationLab;
use Manager\Models\Labs\ReplicationLab;
use Manager\Support\AtomicFile;
use Manager\Support\Config;
use Manager\Support\DockerEndpoint;
use Manager\Support\DockerExec;
use Manager\Support\DockerLiveState;
use Manager\Support\JobLock;
use Manager\Support\JsonFile;

/**
 * Guided database labs: one lab built at a time, state in status/labs.json,
 * cluster created through the compose-file job path (compose/lab-<id>.yml).
 */
final class LabRuntime
{
    private readonly string $basePath;

    private readonly string $projectPath;

    /** @var callable(string, list<string>): array{stdout: string, stderr: string, exit_code: int} */
    private $exec;

    /** @var callable(string, array): mixed */
    private $docker;

    public function __construct(?string $basePath = null, ?string $projectPath = null, ?callable $exec = null, ?callable $docker = null)
    {
        $this->basePath = rtrim($basePath ?? Config::phpControllerPath(), '/');
        $this->projectPath = rtrim($projectPath ?? Config::projectPath(), '/');
        $this->exec = $exec ?? self::dockerExec(...);
        $this->docker = $docker ?? $this->dockerOp(...);
    }

    /** @return array<string, LabDriver> card order */
    public static function drivers(): array
    {
        return [
            MysqlReplicationLab::ID => new MysqlReplicationLab(),
            PostgresReplicationLab::ID => new PostgresReplicationLab(),
            MongoShardingLab::ID => new MongoShardingLab(),
        ];
    }

    /** @return array{active: ?string, labs: list<array<string, mixed>>} */
    public function list(): array
    {
        $state = $this->state();
        $labs = [];
        foreach (array_keys(self::drivers()) as $id) {
            $driver = $this->driver($id);
            $active = ($state['lab'] ?? null) === $id;
            $labs[] = $driver->definition() + [
                'status' => $active ? $this->status($driver, $this->liveStates()) : 'not_built',
                'step' => $active ? (int) $state['step'] : 0,
            ];
        }

        return ['active' => $state['lab'] ?? null, 'labs' => $labs];
    }

    /** @return array{definition: array, status: string, step: int, setup_done: bool, outdated: bool, topology: ?array} */
    public function show(string $id): array
    {
        $driver = $this->driver($id);
        $definition = $driver->definition();
        $state = $this->state();
        if (($state['lab'] ?? null) !== $id) {
            return ['definition' => $definition, 'status' => 'not_built', 'step' => 0, 'setup_done' => false, 'outdated' => false, 'topology' => null];
        }

        $live = $this->liveStates();
        $status = $this->status($driver, $live);
        if (!$state['setup_done'] && in_array($status, ['stopped', 'partial'], true) && $this->allCreated($definition, $live)) {
            // mongos can exit before its config server is initiated; bring stragglers back until setup succeeds.
            $this->startNodes($definition, $live);
            $live = $this->liveStates();
            $status = $this->status($driver, $live);
        }

        $topology = null;
        // Polls only write state while holding the action lock, so they never overwrite a step an action just saved.
        $lock = $this->acquireLock(['lab' => $id, 'action' => 'poll']);
        try {
            if ($lock !== null) {
                $state = $this->state();
            }
            if ($lock !== null && $status === 'running' && !$state['setup_done'] && $driver->setup($this->exec)) {
                $state['setup_done'] = true;
                $this->saveState($state);
            }
            // Stopped/partial clusters still report per-node state so the diagram shows which node is down.
            if (in_array($status, ['running', 'partial', 'stopped'], true)) {
                $topology = $driver->topology($this->exec, $live);
                if ($lock !== null && $state['setup_done']) {
                    $state = $this->advance($driver, $state, (string) ($state['last_action'] ?? ''), (array) ($state['last_result'] ?? []), $topology);
                }
            }
        } finally {
            if ($lock !== null) {
                JobLock::release($lock);
            }
        }

        return [
            'definition' => $definition,
            'status' => $status,
            'step' => (int) $state['step'],
            'setup_done' => (bool) $state['setup_done'],
            'outdated' => (int) $state['version'] !== $definition['version'],
            'topology' => $topology,
        ];
    }

    /**
     * Containers, image and compose file behind a lab, plus the by-hand recipe for real servers.
     *
     * @return array{compose: string, image: array{ref: string, size: ?int}, containers: list<array<string, mixed>>, recipe: list<array<string, mixed>>}
     */
    public function infra(string $id): array
    {
        $driver = $this->driver($id);
        $built = ($this->state()['lab'] ?? null) === $id;
        $live = $built ? $this->liveStates() : [];
        $nodes = $driver->definition()['nodes'];
        $running = array_values(array_filter(array_column($nodes, 'container'), static fn (string $c): bool => ($live[$c] ?? null) === 'running'));
        $mem = $running === [] ? [] : (array) ($this->docker)('container_mem', [$running]);
        $size = $built ? ($this->docker)('image_size', [$driver->image()]) : null;
        $file = $this->projectPath . '/compose/' . $this->composeFile($id);

        return [
            'compose' => $built && is_file($file) ? (string) file_get_contents($file) : $driver->composeYaml(),
            'image' => ['ref' => $driver->image(), 'size' => is_int($size) ? $size : null],
            'containers' => array_map(static fn (array $node): array => [
                'node' => $node['key'],
                'container' => $node['container'],
                'image' => $driver->image(),
                'state' => $live[$node['container']] ?? 'missing',
                'host_port' => $node['host_port'],
                'internal_port' => $node['internal_port'],
                'volume' => $node['container'] . '-data',
                'mem_bytes' => isset($mem[$node['container']]) ? (int) $mem[$node['container']] : null,
            ], $nodes),
            'recipe' => $driver->recipe(),
        ];
    }

    /** @param array<string, mixed> $options e.g. ['replicas' => 1..3] for replication labs */
    public function build(string $id, array $options = []): string
    {
        $state = $this->state();
        $active = $state['lab'] ?? null;
        if ($active !== null && $active !== $id) {
            throw new HttpException('labs.other_lab_active', 409, [], ['lab' => $active]);
        }
        $driver = self::make($id, $active === $id && $options === [] ? $this->storedOptions($state) : $options);
        $chosen = $driver instanceof ReplicationLab ? $driver->options() : [];
        // Changing the node count would orphan the extra containers; the user deletes the lab first.
        if ($active === $id && $chosen !== $this->storedOptions($state)) {
            throw new HttpException('labs.options_locked', 409);
        }
        $definition = $driver->definition();
        if (($this->docker)('compose_busy', [$this->composeFile($id)])) {
            throw new HttpException('labs.busy', 409);
        }
        $taken = ($this->docker)('published_ports', [BaseLab::PREFIX . $id]);
        foreach ($definition['nodes'] as $node) {
            if (in_array($node['host_port'], $taken, true)) {
                throw new HttpException('labs.port_in_use', 409, [], ['port' => $node['host_port']]);
            }
        }

        $file = $this->composeFile($id);
        if (!AtomicFile::write($this->projectPath . '/compose/' . $file, $driver->composeYaml())) {
            throw new HttpException('labs.write_failed', 500);
        }
        (new ComposeInclude($this->projectPath))->ensureIncluded($file);
        $this->saveState(['lab' => $id, 'version' => $definition['version'], 'options' => $chosen, 'step' => 0, 'setup_done' => false]);

        try {
            return (string) ($this->docker)('request_compose', [$file]);
        } catch (HttpException $e) {
            throw $e->errorKey() === 'php_controller.busy' ? new HttpException('labs.busy', 409) : $e;
        }
    }

    public function start(string $id): void
    {
        $definition = $this->activeDriver($id)->definition();
        $this->startNodes($definition, $this->liveStates());
    }

    /** @return array{result: array, topology: array, step: int} */
    public function action(string $id, string $action, array $params): array
    {
        $driver = $this->activeDriver($id);
        $lock = $this->acquireLock(['lab' => $id, 'action' => $action]);
        if ($lock === null) {
            throw new HttpException('labs.busy', 409);
        }

        try {
            $result = $driver->runAction($action, $params, $this->exec);
            if ($result['ok'] && ($action === 'stop_node' || $action === 'start_node')) {
                $container = $driver->node($result['params']['node'])['container'];
                if (!($this->docker)($action === 'stop_node' ? 'stop' : 'start', [$container])) {
                    $result = ['ok' => false, 'key' => 'labs.result.command_failed', 'params' => ['node' => $result['params']['node'], 'error' => '']];
                }
            }
            $topology = $driver->topology($this->exec, $this->liveStates());
            $state = $this->state();
            if ($state['setup_done']) {
                $state = $this->advance($driver, $state, $action, $result, $topology);
            }

            return ['result' => $result, 'topology' => $topology, 'step' => (int) $state['step']];
        } finally {
            JobLock::release($lock);
        }
    }

    public function resetGuide(string $id): void
    {
        $this->activeDriver($id);
        $state = $this->state();
        $state['step'] = $state['setup_done'] ? 1 : 0;
        unset($state['last_action'], $state['last_result']);
        $this->saveState($state);
    }

    public function delete(string $id): void
    {
        $driver = $this->driver($id);
        if (($this->state()['lab'] ?? null) !== $id) {
            return;
        }
        $file = $this->composeFile($id);
        if (($this->docker)('compose_busy', [$file])) {
            throw new HttpException('labs.busy', 409);
        }
        foreach ($driver->definition()['nodes'] as $node) {
            // Keep state and compose file when Docker refuses, so the user can retry instead of orphaning containers.
            if (!($this->docker)('remove_container', [$node['container']]) || !($this->docker)('remove_volume', [$node['container'] . '-data'])) {
                throw new HttpException('labs.delete_failed', 502, [], ['node' => $node['key']]);
            }
        }
        // Deleted containers would otherwise linger on the Dashboard as "stopped" for an hour.
        ($this->docker)('forget_stats', array_column($driver->definition()['nodes'], 'container'));
        // Best effort: Docker refuses (409) while any other container still uses the image, which keeps it for them.
        ($this->docker)('remove_image', [$driver->image()]);
        (new ComposeInclude($this->projectPath))->removeIncluded($file);
        @unlink($this->projectPath . '/compose/' . $file);
        @unlink($this->basePath . '/status/' . ComposeFileRuntime::queueKey($file) . '.json');
        @unlink($this->statePath());
    }

    /**
     * Steps complete on the action itself or on a later poll (e.g. replicas catching up after a restart).
     *
     * @return array<string, mixed>
     */
    private function advance(LabDriver $driver, array $state, string $action, array $result, array $topology): array
    {
        $step = (int) $state['step'];
        if ($step >= count($driver->definition()['steps'])) {
            return $state;
        }
        if ($driver->completesStep($step, $action, $result, $topology)) {
            $state['step'] = $step + 1;
            unset($state['last_action'], $state['last_result']);
            $this->saveState($state);
        } elseif ($action !== '' && ($result['ok'] ?? false) && (($state['last_action'] ?? null) !== $action || ($state['last_result'] ?? null) !== $result)) {
            $state['last_action'] = $action;
            $state['last_result'] = $result;
            $this->saveState($state);
        }

        return $state;
    }

    /** @param array<string, ?string> $live */
    private function status(LabDriver $driver, array $live): string
    {
        $id = $driver->definition()['id'];
        if (($this->docker)('compose_busy', [$this->composeFile($id)])) {
            return 'building';
        }
        $states = array_map(static fn (array $n): ?string => $live[$n['container']] ?? null, $driver->definition()['nodes']);
        $running = count(array_filter($states, static fn (?string $s): bool => $s === 'running'));
        if ($running === count($states)) {
            return 'running';
        }
        $job = JsonFile::readObject($this->basePath . '/status/' . ComposeFileRuntime::queueKey($this->composeFile($id)) . '.json');
        if (($job['state'] ?? null) === 'error') {
            return 'error';
        }
        if ($running === 0 && $this->allCreated($driver->definition(), $live)) {
            return 'stopped';
        }

        return 'partial';
    }

    /** @param array<string, ?string> $live */
    private function allCreated(array $definition, array $live): bool
    {
        foreach ($definition['nodes'] as $node) {
            if (!in_array($live[$node['container']] ?? null, ['running', 'stopped', 'exited'], true)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, ?string> $live */
    private function startNodes(array $definition, array $live): void
    {
        foreach ($definition['nodes'] as $node) {
            if (($live[$node['container']] ?? null) !== 'running') {
                ($this->docker)('start', [$node['container']]);
            }
        }
    }

    /** Action/poll lock; a lock older than 120s belongs to a killed request and is reclaimed. */
    private function acquireLock(array $payload): ?string
    {
        $path = JobLock::path($this->basePath, 'lab-action.json');
        $payload['started_at'] = gmdate('Y-m-d\\TH:i:s\\Z');
        if (JobLock::exclusiveCreate($path, $payload)) {
            return $path;
        }
        $held = JobLock::read($path);
        if ($held !== null && JobLock::ageSeconds($held) > 120) {
            JobLock::release($path);

            return JobLock::exclusiveCreate($path, $payload) ? $path : null;
        }

        return null;
    }

    /** compose/lab-<id>.yml for a known lab (user files that merely start with lab- are not ours). */
    public static function isLabComposeFile(string $name): bool
    {
        return (bool) preg_match('/^lab-(.+)\\.ya?ml$/i', basename($name), $m) && isset(self::drivers()[strtolower($m[1])]);
    }

    /** Driver for a lab, sized by the options it was built with when it is the active lab. */
    private function driver(string $id): LabDriver
    {
        $state = $this->state();

        return self::make($id, ($state['lab'] ?? null) === $id ? $this->storedOptions($state) : []);
    }

    /** @param array<string, mixed> $options */
    private static function make(string $id, array $options): LabDriver
    {
        return match ($id) {
            MysqlReplicationLab::ID => new MysqlReplicationLab($options['replicas'] ?? ReplicationLab::DEFAULT_REPLICAS, $options['version'] ?? null),
            PostgresReplicationLab::ID => new PostgresReplicationLab($options['replicas'] ?? ReplicationLab::DEFAULT_REPLICAS, $options['version'] ?? null),
            MongoShardingLab::ID => new MongoShardingLab(),
            default => throw new HttpException('labs.not_found', 404),
        };
    }

    /** Labs built before the replica/version options existed ran the defaults. */
    private function storedOptions(array $state): array
    {
        $id = (string) ($state['lab'] ?? '');
        $driver = self::drivers()[$id] ?? null;

        return $driver instanceof ReplicationLab ? self::make($id, (array) ($state['options'] ?? []))->options() : [];
    }

    private function activeDriver(string $id): LabDriver
    {
        $driver = $this->driver($id);
        if (($this->state()['lab'] ?? null) !== $id) {
            throw new HttpException('labs.not_built', 409);
        }

        return $driver;
    }

    private function composeFile(string $id): string
    {
        return BaseLab::PREFIX . $id . '.yml';
    }

    /** @return array<string, ?string> */
    private function liveStates(): array
    {
        return (array) ($this->docker)('live_states', []);
    }

    /** @return array{lab?: string, version: int, options?: array, step: int, setup_done: bool, last_action?: string, last_result?: array} */
    private function state(): array
    {
        $state = JsonFile::readObject($this->statePath()) ?? [];

        return $state + ['version' => 0, 'step' => 0, 'setup_done' => false];
    }

    private function saveState(array $state): void
    {
        if (!AtomicFile::write($this->statePath(), (string) json_encode($state, JSON_UNESCAPED_SLASHES))) {
            throw new HttpException('labs.write_failed', 500);
        }
    }

    private function statePath(): string
    {
        return $this->basePath . '/status/labs.json';
    }

    /** @return array{stdout: string, stderr: string, exit_code: int} */
    private static function dockerExec(string $container, array $cmd): array
    {
        $id = DockerExec::containerIdByName($container);
        // Docker answers exec on a stopped container with 409, which DockerExec turns into a 502.
        if ($id === null || DockerLiveState::stateFor($container) !== 'running') {
            return ['stdout' => '', 'stderr' => 'container not running', 'exit_code' => 125];
        }
        $res = DockerExec::run($id, $cmd, '', 30);

        return ['stdout' => $res['stdout'], 'stderr' => $res['stderr'], 'exit_code' => $res['timed_out'] ? 124 : $res['exit_code']];
    }

    private function dockerOp(string $op, array $args): mixed
    {
        switch ($op) {
            case 'live_states':
                return DockerLiveState::statesByName();
            case 'compose_busy':
                return (new ComposeFileRuntime($this->basePath, $this->projectPath))->hasBlockingRequests($args[0]);
            case 'request_compose':
                return (new ComposeFileRuntime($this->basePath, $this->projectPath))->request($args[0], 'recreate');
            case 'published_ports':
                // Ports published by anything except this lab's own containers.
                $ports = [];
                foreach ((array) json_decode((string) DockerLiveState::engineGet('/containers/json?all=1'), true) as $container) {
                    $name = ltrim((string) ($container['Names'][0] ?? ''), '/');
                    if (str_starts_with($name, $args[0] . '-')) {
                        continue;
                    }
                    foreach ((array) ($container['Ports'] ?? []) as $port) {
                        if (isset($port['PublicPort'])) {
                            $ports[] = (int) $port['PublicPort'];
                        }
                    }
                }

                return $ports;
            case 'start':
                return in_array(DockerExec::startNamedContainer($args[0]), [204, 304], true);
            case 'stop':
                if (DockerExec::stopNamedContainer($args[0])) {
                    return true;
                }
                // Databases can take longer than the stop request's HTTP timeout; wait for the real state.
                for ($i = 0; $i < 30; $i++) {
                    usleep(500_000);
                    DockerLiveState::resetCache();
                    if (DockerLiveState::stateFor($args[0]) === 'stopped') {
                        return true;
                    }
                }

                return false;
            case 'remove_container':
                return DockerExec::removeNamedContainer($args[0]);
            case 'remove_volume':
                return DockerEndpoint::request('DELETE', '/volumes/' . rawurlencode($args[0]), null, null, [204, 404]) !== null;
            case 'image_size':
                $image = json_decode((string) DockerEndpoint::request('GET', '/images/' . rawurlencode($args[0]) . '/json'), true);

                return is_array($image) && isset($image['Size']) ? (int) $image['Size'] : null;
            case 'container_mem':
                return array_map(static fn (array $s): int => $s['mem_bytes'], (new ContainerStats())->forNames($args[0]));
            case 'forget_stats':
                (new ContainerStats())->forget($args);

                return true;
            case 'remove_image':
                return DockerEndpoint::request('DELETE', '/images/' . rawurlencode($args[0]), null, null, [200, 404, 409], null, 60.0) !== null;
        }

        throw new \LogicException('unknown docker op ' . $op);
    }
}
