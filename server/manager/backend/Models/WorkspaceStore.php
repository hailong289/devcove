<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\ActivitySanitizer;
use Manager\Support\AtomicFile;
use Manager\Support\Config;
use Manager\Support\ContainerControl;
use Manager\Support\DockerLiveState;
use Manager\Support\JsonFile;

/**
 * Project Workspaces grouping sites, PHP services, databases/infra, and Supervisor workers.
 *
 * - Start runs in dependency order: infra/DB -> PHP -> Supervisor -> Nginx.
 * - Stop runs in reverse order: Nginx -> Supervisor -> PHP -> infra/DB.
 * - Shared services used by another active workspace are skipped on stop instead of disrupted.
 * - Deleting a workspace removes only its group definition; containers and volumes are never touched.
 */
final class WorkspaceStore
{
    public const MAX_WORKSPACES = 50;

    private readonly string $runtimePath;

    private readonly string $projectPath;

    private readonly string $envPath;

    /** @var (callable(string): ?string)|null */
    private mixed $stateResolver;

    /** @var (callable(string, string): ?string)|null */
    private mixed $controlRunner;

    public function __construct(
        ?string $runtimePath = null,
        ?string $projectPath = null,
        ?string $envPath = null,
        ?callable $stateResolver = null,
        ?callable $controlRunner = null,
    ) {
        $this->runtimePath = rtrim($runtimePath ?? Config::runtimePath(), '/');
        $this->projectPath = rtrim($projectPath ?? Config::projectPath(), '/');
        $this->envPath = $envPath ?? Config::envPath();
        $this->stateResolver = $stateResolver;
        $this->controlRunner = $controlRunner;
    }

    public function filePath(): string
    {
        return $this->runtimePath . '/workspaces.json';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $all = $this->readRaw();
        $out = [];
        foreach ($all as $ws) {
            $out[] = $this->hydrate($ws, $all);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        return $this->withLock(function () use ($input): array {
            $all = $this->readRaw();
            if (count($all) >= self::MAX_WORKSPACES) {
                throw new HttpException('workspaces.limit_reached', 422);
            }
            $ws = $this->validateInput($input, null);
            $all[] = $ws;
            $this->writeRaw($all);

            return $this->hydrate($ws, $all);
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        return $this->withLock(function () use ($id, $input): array {
            $all = $this->readRaw();
            $foundIdx = null;
            foreach ($all as $i => $item) {
                if (($item['id'] ?? '') === $id) {
                    $foundIdx = $i;
                    break;
                }
            }
            if ($foundIdx === null) {
                throw new HttpException('workspaces.not_found', 404);
            }
            $ws = $this->validateInput($input, $all[$foundIdx]);
            $all[$foundIdx] = $ws;
            $this->writeRaw($all);

            return $this->hydrate($ws, $all);
        });
    }

    public function delete(string $id): void
    {
        $this->withLock(function () use ($id): void {
            $all = $this->readRaw();
            $next = array_values(array_filter(
                $all,
                static fn (array $item): bool => ($item['id'] ?? '') !== $id,
            ));
            if (count($next) === count($all)) {
                throw new HttpException('workspaces.not_found', 404);
            }
            $this->writeRaw($next);
        });
    }

    /**
     * Execute dependency-ordered start or stop for a workspace and persist step-by-step results.
     *
     * @return array{workspace: array<string, mixed>, run: array<string, mixed>}
     */
    public function runAction(string $id, string $action): array
    {
        if (!in_array($action, ['start', 'stop'], true)) {
            throw new HttpException('workspaces.invalid_action', 400);
        }

        return $this->withLock(function () use ($id, $action): array {
            $all = $this->readRaw();
            $idx = null;
            foreach ($all as $i => $item) {
                if (($item['id'] ?? '') === $id) {
                    $idx = $i;
                    break;
                }
            }
            if ($idx === null) {
                throw new HttpException('workspaces.not_found', 404);
            }

            $ws = $all[$idx];
            $plan = $this->planSteps($ws, $all, $action);
            $steps = [];
            $failed = 0;
            $changed = 0;
            $skipped = 0;

            foreach ($plan as $step) {
                if ($step['skip_reason'] !== '') {
                    $skipped++;
                    $steps[] = [
                        'kind' => $step['kind'],
                        'service' => $step['service'],
                        'container' => $step['container'],
                        'shared' => $step['shared'],
                        'status' => 'skipped',
                        'reason' => $step['skip_reason'],
                        'used_by' => $step['used_by'],
                        'detail' => '',
                    ];
                    continue;
                }

                $currentState = $this->containerState($step['container']) ?? 'not_created';
                if ($action === 'start' && $currentState === 'running') {
                    $steps[] = [
                        'kind' => $step['kind'],
                        'service' => $step['service'],
                        'container' => $step['container'],
                        'shared' => $step['shared'],
                        'status' => 'already_ok',
                        'reason' => 'already_running',
                        'used_by' => [],
                        'detail' => '',
                    ];
                    continue;
                }
                if ($action === 'stop' && $currentState !== 'running') {
                    $steps[] = [
                        'kind' => $step['kind'],
                        'service' => $step['service'],
                        'container' => $step['container'],
                        'shared' => $step['shared'],
                        'status' => 'already_ok',
                        'reason' => 'already_stopped',
                        'used_by' => [],
                        'detail' => '',
                    ];
                    continue;
                }
                if ($action === 'start' && $currentState === 'not_created') {
                    $failed++;
                    $steps[] = [
                        'kind' => $step['kind'],
                        'service' => $step['service'],
                        'container' => $step['container'],
                        'shared' => $step['shared'],
                        'status' => 'failed',
                        'reason' => 'not_created',
                        'used_by' => [],
                        'detail' => 'Container is not created yet.',
                    ];
                    continue;
                }

                $resultState = $this->applyControl($step['container'], $action);
                if ($resultState === null) {
                    $failed++;
                    $steps[] = [
                        'kind' => $step['kind'],
                        'service' => $step['service'],
                        'container' => $step['container'],
                        'shared' => $step['shared'],
                        'status' => 'failed',
                        'reason' => 'control_failed',
                        'used_by' => [],
                        'detail' => ActivitySanitizer::redactString(ContainerControl::lastDetail()),
                    ];
                    continue;
                }

                $changed++;
                $steps[] = [
                    'kind' => $step['kind'],
                    'service' => $step['service'],
                    'container' => $step['container'],
                    'shared' => $step['shared'],
                    'status' => 'ok',
                    'reason' => $action === 'start' ? 'started' : 'stopped',
                    'used_by' => [],
                    'detail' => '',
                ];
            }

            $run = [
                'action' => $action,
                'ran_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'status' => $failed > 0 ? 'partial_error' : 'success',
                'changed' => $changed,
                'skipped' => $skipped,
                'failed' => $failed,
                'steps' => $steps,
            ];

            $all[$idx]['active'] = $action === 'start' ? ($failed === 0 || $changed > 0) : false;
            $all[$idx]['last_run'] = $run;
            $all[$idx]['updated_at'] = $run['ran_at'];
            $this->writeRaw($all);

            return [
                'workspace' => $this->hydrate($all[$idx], $all),
                'run' => $run,
            ];
        });
    }

    /**
     * Pure dependency-order planner shared by runAction() and unit checks.
     *
     * @param array<string, mixed> $workspace
     * @param list<array<string, mixed>> $allWorkspaces
     * @return list<array{kind: string, service: string, container: string, shared: bool, skip_reason: string, used_by: list<string>}>
     */
    public function planSteps(array $workspace, array $allWorkspaces, string $action): array
    {
        $sharedSet = array_flip(is_array($workspace['shared_services'] ?? null) ? $workspace['shared_services'] : []);
        $activeUseMap = $this->activeServiceUsage($allWorkspaces, (string) ($workspace['id'] ?? ''));

        $infraSteps = [];
        foreach (is_array($workspace['infra_services'] ?? null) ? $workspace['infra_services'] : [] as $svc) {
            $container = $this->containerFor('infra', (string) $svc);
            if ($container !== '') {
                $infraSteps[] = ['kind' => 'infra', 'service' => (string) $svc, 'container' => $container];
            }
        }

        $phpServices = is_array($workspace['php_services'] ?? null) ? $workspace['php_services'] : [];
        // Also include PHP services referenced by sites attached to this workspace.
        $servers = (new EnvConfig($this->envPath))->allOrEmpty();
        $containerToPhp = [];
        foreach (PhpVersionCatalog::versions($this->projectPath) as $phpSvc => $cfg) {
            $containerToPhp[(string) ($cfg['container'] ?? '')] = (string) $phpSvc;
        }
        foreach (is_array($workspace['sites'] ?? null) ? $workspace['sites'] : [] as $siteKey) {
            $container = (string) ($servers[$siteKey]['CONTAINER_PHP_VERSION'] ?? '');
            $phpSvc = $containerToPhp[$container] ?? '';
            if ($phpSvc !== '' && !in_array($phpSvc, $phpServices, true)) {
                $phpServices[] = $phpSvc;
            }
        }

        $phpSteps = [];
        foreach ($phpServices as $svc) {
            $container = $this->containerFor('php', (string) $svc);
            if ($container !== '') {
                $phpSteps[] = ['kind' => 'php', 'service' => (string) $svc, 'container' => $container];
            }
        }

        $supSteps = [];
        foreach (is_array($workspace['supervisor_services'] ?? null) ? $workspace['supervisor_services'] : [] as $svc) {
            $container = $this->containerFor('supervisor', (string) $svc);
            if ($container !== '') {
                $supSteps[] = ['kind' => 'supervisor', 'service' => (string) $svc, 'container' => $container];
            }
        }

        $webSteps = [];
        if (!empty($workspace['include_nginx'])) {
            $webSteps[] = ['kind' => 'nginx', 'service' => 'nginx', 'container' => 'nginx_container'];
        }

        $ordered = $action === 'start'
            ? array_merge($infraSteps, $phpSteps, $supSteps, $webSteps)
            : array_merge($webSteps, $supSteps, $phpSteps, $infraSteps);

        $planned = [];
        foreach ($ordered as $step) {
            $svcKey = $step['service'];
            $isShared = isset($sharedSet[$svcKey]);
            $usedBy = $activeUseMap[$svcKey] ?? [];
            $skipReason = '';

            if ($action === 'stop' && $usedBy !== []) {
                // Never stop a service currently used by another active workspace.
                $skipReason = 'shared_in_use';
            }

            $planned[] = [
                'kind' => $step['kind'],
                'service' => $svcKey,
                'container' => $step['container'],
                'shared' => $isShared || $usedBy !== [],
                'skip_reason' => $skipReason,
                'used_by' => $usedBy,
            ];
        }

        return $planned;
    }

    /**
     * Build a map of service => [workspace names] for all OTHER active workspaces.
     *
     * @param list<array<string, mixed>> $allWorkspaces
     * @return array<string, list<string>>
     */
    private function activeServiceUsage(array $allWorkspaces, string $excludeId): array
    {
        $usage = [];
        foreach ($allWorkspaces as $other) {
            if (($other['id'] ?? '') === $excludeId) {
                continue;
            }
            if (empty($other['active'])) {
                continue;
            }
            $name = (string) ($other['name'] ?? $other['id'] ?? 'workspace');
            $services = array_merge(
                is_array($other['infra_services'] ?? null) ? $other['infra_services'] : [],
                is_array($other['php_services'] ?? null) ? $other['php_services'] : [],
                is_array($other['supervisor_services'] ?? null) ? $other['supervisor_services'] : [],
                !empty($other['include_nginx']) ? ['nginx'] : [],
            );
            foreach ($services as $svc) {
                $svc = (string) $svc;
                if ($svc === '') {
                    continue;
                }
                $usage[$svc] ??= [];
                if (!in_array($name, $usage[$svc], true)) {
                    $usage[$svc][] = $name;
                }
            }
        }

        return $usage;
    }

    /**
     * @param array<string, mixed> $ws
     * @param list<array<string, mixed>> $all
     * @return array<string, mixed>
     */
    private function hydrate(array $ws, array $all): array
    {
        $steps = $this->planSteps($ws, $all, 'start');
        $components = [];
        $runningCount = 0;
        $totalCount = count($steps);
        $usage = $this->activeServiceUsage($all, (string) ($ws['id'] ?? ''));

        foreach ($steps as $step) {
            $state = $this->containerState($step['container']) ?? 'not_created';
            if ($state === 'running') {
                $runningCount++;
            }
            $components[] = [
                'kind' => $step['kind'],
                'service' => $step['service'],
                'container' => $step['container'],
                'shared' => $step['shared'],
                'used_by' => $usage[$step['service']] ?? [],
                'state' => $state,
            ];
        }

        return $ws + [
            'components' => $components,
            'running_count' => $runningCount,
            'total_count' => $totalCount,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    private function validateInput(array $input, ?array $existing): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || strlen($name) > 80) {
            throw new HttpException('workspaces.invalid_name', 422);
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (strlen($description) > 240) {
            $description = substr($description, 0, 240);
        }

        $sites = $this->filterList($input['sites'] ?? [], static fn (string $v): bool => preg_match('/^SERVER_NAME\d+$/', $v) === 1);
        $php = $this->filterList($input['php_services'] ?? [], static fn (string $v): bool => PhpVersionId::isValidService($v));
        $infra = $this->filterList(
            $input['infra_services'] ?? [],
            static fn (string $v): bool => in_array($v, ['mysql', 'postgres', 'redis', 'rabbitmq', 'kafka', 'mailpit', 'minio'], true),
        );
        $supervisor = $this->filterList($input['supervisor_services'] ?? [], static fn (string $v): bool => PhpVersionId::isValidSupervisorService($v));
        $includeNginx = array_key_exists('include_nginx', $input) ? (bool) $input['include_nginx'] : true;
        $shared = $this->filterList($input['shared_services'] ?? ['nginx'], static fn (string $v): bool => preg_match('/^[a-z0-9._-]+$/', $v) === 1);

        if ($sites === [] && $php === [] && $infra === [] && $supervisor === [] && !$includeNginx) {
            throw new HttpException('workspaces.empty_members', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');

        return [
            'id' => $existing['id'] ?? ('ws_' . bin2hex(random_bytes(6))),
            'name' => ActivitySanitizer::sanitizeTarget($name),
            'description' => ActivitySanitizer::sanitizeTarget($description),
            'sites' => $sites,
            'php_services' => $php,
            'infra_services' => $infra,
            'supervisor_services' => $supervisor,
            'include_nginx' => $includeNginx,
            'shared_services' => $shared,
            'active' => (bool) ($existing['active'] ?? false),
            'last_run' => $existing['last_run'] ?? null,
            'created_at' => (string) ($existing['created_at'] ?? $now),
            'updated_at' => $now,
        ];
    }

    /**
     * @param mixed $raw
     * @param callable(string): bool $predicate
     * @return list<string>
     */
    private function filterList(mixed $raw, callable $predicate): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }
            $val = trim($item);
            if ($val !== '' && $predicate($val) && !in_array($val, $out, true)) {
                $out[] = $val;
            }
        }

        return $out;
    }

    private function containerFor(string $kind, string $service): string
    {
        return match ($kind) {
            'nginx' => 'nginx_container',
            'infra' => match ($service) {
                'mysql' => 'mysql_container',
                'postgres' => 'postgres_container',
                'redis' => 'redis_container',
                'rabbitmq' => 'rabbitmq_container',
                'kafka' => 'kafka_container',
                'mailpit' => 'mailpit_container',
                'minio' => 'minio_container',
                default => '',
            },
            'php' => PhpVersionId::isValidService($service) ? PhpVersionId::container($service) : '',
            'supervisor' => $service === 'supervisor'
                ? 'supervisor_container'
                : (PhpVersionId::isValidSupervisorService($service)
                    ? PhpVersionId::supervisorContainer(PhpVersionId::phpServiceFromSupervisor($service))
                    : ''),
            default => '',
        };
    }

    private function containerState(string $container): ?string
    {
        if ($this->stateResolver !== null) {
            return ($this->stateResolver)($container);
        }

        return DockerLiveState::stateFor($container);
    }

    private function applyControl(string $container, string $action): ?string
    {
        if ($this->controlRunner !== null) {
            return ($this->controlRunner)($container, $action);
        }

        return ContainerControl::apply($container, $action);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readRaw(): array
    {
        $decoded = JsonFile::readObject($this->filePath());
        if (!is_array($decoded) || !is_array($decoded['workspaces'] ?? null)) {
            return [];
        }

        return array_values(array_filter($decoded['workspaces'], 'is_array'));
    }

    /**
     * @param list<array<string, mixed>> $workspaces
     */
    private function writeRaw(array $workspaces): void
    {
        $json = json_encode(
            ['version' => 1, 'workspaces' => array_values($workspaces)],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n";
        AtomicFile::write($this->filePath(), $json);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        if (!is_dir($this->runtimePath)) {
            @mkdir($this->runtimePath, 0775, true);
        }
        $fh = @fopen($this->runtimePath . '/workspaces.lock', 'c+');
        if ($fh === false) {
            return $callback();
        }
        try {
            @flock($fh, LOCK_EX);

            return $callback();
        } finally {
            @flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
