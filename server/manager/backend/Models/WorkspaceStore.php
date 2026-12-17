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
 * - A service is "shared" only while another active workspace uses it; stop skips it instead of disrupting that workspace.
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

    /** @var array<string, array<string, mixed>>|null */
    private ?array $serversCache = null;

    /** @var array<string, string>|null */
    private ?array $containerToPhpCache = null;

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

            $ranAt = gmdate('Y-m-d\TH:i:s\Z');

            foreach ($plan as $step) {
                // Progress for pollers of list(): what is done so far and which service is in flight.
                $all[$idx]['last_run'] = [
                    'action' => $action,
                    'ran_at' => $ranAt,
                    'status' => 'running',
                    'current' => $step['service'],
                    'total' => count($plan),
                    'changed' => $changed,
                    'skipped' => $skipped,
                    'failed' => $failed,
                    'steps' => $steps,
                ];
                $this->writeRaw($all);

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
                'ran_at' => $ranAt,
                'status' => $failed > 0 ? 'partial_error' : 'success',
                'total' => count($plan),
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
     * Start or stop one member service from the workspace card, outside the group order.
     *
     * @return array<string, mixed> hydrated workspace
     */
    public function controlService(string $id, string $service, string $action): array
    {
        if (!in_array($action, ['start', 'stop'], true)) {
            throw new HttpException('workspaces.invalid_action', 400);
        }
        $all = $this->readRaw();
        $ws = null;
        foreach ($all as $item) {
            if (($item['id'] ?? '') === $id) {
                $ws = $item;
                break;
            }
        }
        if ($ws === null) {
            throw new HttpException('workspaces.not_found', 404);
        }
        $step = null;
        foreach ($this->memberSteps($ws) as $candidate) {
            if ($candidate['service'] === $service) {
                $step = $candidate;
                break;
            }
        }
        if ($step === null) {
            throw new HttpException('workspaces.not_member', 404);
        }
        if (($this->containerState($step['container']) ?? 'not_created') === 'not_created') {
            throw new HttpException('workspaces.service_not_created', 409);
        }
        if ($this->applyControl($step['container'], $action) === null) {
            throw new HttpException('workspaces.service_failed', 500);
        }

        return $this->hydrate($ws, $all);
    }

    /**
     * Members a site most likely needs: its PHP, that PHP's Supervisor, and infra named in the site's env file.
     *
     * @return array{php_services: list<string>, supervisor_services: list<string>, infra_services: list<string>, env_found: bool}
     */
    public function suggestForSite(string $siteKey): array
    {
        $server = $this->servers()[$siteKey] ?? null;
        if (!is_array($server)) {
            throw new HttpException('workspaces.not_found', 404);
        }
        $php = $this->containerToPhp()[(string) ($server['CONTAINER_PHP_VERSION'] ?? '')] ?? '';
        $env = ['infra' => [], 'queue' => false];
        $envFound = false;
        try {
            $file = (new SiteTools())->readEnvFile($siteKey, (string) ($server['ENV_FILE'] ?? '') ?: '.env');
            $env = self::servicesFromEnv($file['content']);
            $envFound = true;
        } catch (\Throwable) {
            // No readable env file: suggest only the PHP side.
        }

        return [
            'php_services' => $php !== '' ? [$php] : [],
            'supervisor_services' => $php !== '' && $env['queue'] ? [PhpVersionId::supervisorService($php)] : [],
            'infra_services' => $env['infra'],
            'env_found' => $envFound,
        ];
    }

    /**
     * @return array{infra: list<string>, queue: bool} infra services the env points at; queue = needs a worker
     */
    public static function servicesFromEnv(string $content): array
    {
        $vars = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
                $vars[$m[1]] = strtolower(trim(trim($m[2]), '"\''));
            }
        }
        // Only hosts/URLs count: DB_CONNECTION=mysql with a remote DB_HOST must not pull in the local container.
        $targets = implode("\n", array_filter($vars, static fn (string $key): bool => preg_match('/(HOST|URL|ENDPOINT|SERVER|BROKERS?|DSN)$/', $key) === 1, ARRAY_FILTER_USE_KEY));
        $infra = [];
        foreach (['mysql', 'postgres', 'redis', 'rabbitmq', 'kafka', 'mailpit', 'minio'] as $svc) {
            if (str_contains($targets, $svc) || ($svc === 'mysql' && str_contains($targets, 'mariadb'))) {
                $infra[] = $svc;
            }
        }
        $queue = $vars['QUEUE_CONNECTION'] ?? '';

        return ['infra' => $infra, 'queue' => $queue !== '' && $queue !== 'sync' && $queue !== 'null'];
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
        $activeUseMap = $this->activeServiceUsage($allWorkspaces, $workspace);
        $ordered = $this->memberSteps($workspace);
        if ($action === 'stop') {
            $ordered = array_reverse($ordered);
        }

        $planned = [];
        foreach ($ordered as $step) {
            $usedBy = $activeUseMap[$step['service']] ?? [];
            $planned[] = $step + [
                'shared' => $usedBy !== [],
                // Never stop a service currently used by another active workspace.
                'skip_reason' => $action === 'stop' && $usedBy !== [] ? 'shared_in_use' : '',
                'used_by' => $usedBy,
            ];
        }

        return $planned;
    }

    /**
     * Member services in start order (infra -> PHP -> Supervisor -> Nginx), PHP of attached sites included.
     *
     * @param array<string, mixed> $workspace
     * @return list<array{kind: string, service: string, container: string, via_sites: list<string>}>
     */
    private function memberSteps(array $workspace): array
    {
        $list = static fn (string $field): array => is_array($workspace[$field] ?? null) ? $workspace[$field] : [];

        $phpServices = array_fill_keys(array_map('strval', $list('php_services')), []);
        $servers = $this->servers();
        $containerToPhp = $this->containerToPhp();
        foreach ($list('sites') as $siteKey) {
            $phpSvc = $containerToPhp[(string) ($servers[$siteKey]['CONTAINER_PHP_VERSION'] ?? '')] ?? '';
            // via_sites stays empty when the PHP service was also picked explicitly.
            if ($phpSvc !== '' && ($phpServices[$phpSvc] ?? null) !== []) {
                $phpServices[$phpSvc][] = (string) $siteKey;
            }
        }

        $groups = [
            ['infra', array_fill_keys(array_map('strval', $list('infra_services')), [])],
            ['php', $phpServices],
            ['supervisor', array_fill_keys(array_map('strval', $list('supervisor_services')), [])],
            ['nginx', !empty($workspace['include_nginx']) ? ['nginx' => []] : []],
        ];
        $steps = [];
        foreach ($groups as [$kind, $services]) {
            foreach ($services as $svc => $viaSites) {
                $container = $this->containerFor($kind, (string) $svc);
                if ($container !== '') {
                    $steps[] = ['kind' => $kind, 'service' => (string) $svc, 'container' => $container, 'via_sites' => $viaSites];
                }
            }
        }

        return $steps;
    }

    /** @return array<string, array<string, mixed>> */
    private function servers(): array
    {
        return $this->serversCache ??= (new EnvConfig($this->envPath))->allOrEmpty();
    }

    /** @return array<string, string> container => PHP service */
    private function containerToPhp(): array
    {
        if ($this->containerToPhpCache === null) {
            $this->containerToPhpCache = [];
            foreach (PhpVersionCatalog::versions($this->projectPath) as $phpSvc => $cfg) {
                $this->containerToPhpCache[(string) ($cfg['container'] ?? '')] = (string) $phpSvc;
            }
        }

        return $this->containerToPhpCache;
    }

    /**
     * Build a map of service => [workspace names] for all OTHER active workspaces.
     *
     * @param list<array<string, mixed>> $allWorkspaces
     * @param array<string, mixed> $workspace the one being planned
     * @return array<string, list<string>>
     */
    private function activeServiceUsage(array $allWorkspaces, array $workspace): array
    {
        $usage = [];
        $own = array_column($this->memberSteps($workspace), 'container');
        foreach ($allWorkspaces as $other) {
            if (($other['id'] ?? '') === ($workspace['id'] ?? '')) {
                continue;
            }
            $steps = $this->memberSteps($other);
            // Members both share prove nothing: the planned workspace may be what keeps them running.
            $exclusive = array_values(array_filter($steps, static fn (array $step): bool => !in_array($step['container'], $own, true)));
            if (!$this->isLive($other, $exclusive !== [] ? $exclusive : $steps)) {
                continue;
            }
            $name = (string) ($other['name'] ?? $other['id'] ?? 'workspace');
            foreach ($steps as $step) {
                $svc = $step['service'];
                $usage[$svc] ??= [];
                if (!in_array($name, $usage[$svc], true)) {
                    $usage[$svc][] = $name;
                }
            }
        }

        return $usage;
    }

    /**
     * Started from here and not stopped since, with at least one of $steps still running:
     * containers stopped elsewhere no longer pin services of other workspaces.
     *
     * @param array<string, mixed> $ws
     * @param list<array{container: string}> $steps
     */
    private function isLive(array $ws, array $steps): bool
    {
        if (empty($ws['active'])) {
            return false;
        }
        foreach ($steps as $step) {
            if ($this->containerState($step['container']) === 'running') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $ws
     * @param list<array<string, mixed>> $all
     * @return array<string, mixed>
     */
    private function hydrate(array $ws, array $all): array
    {
        // A run whose request died never writes its final result.
        if (($ws['last_run']['status'] ?? '') === 'running' && strtotime((string) $ws['last_run']['ran_at']) < time() - 600) {
            $ws['last_run']['status'] = 'partial_error';
        }
        $steps = $this->planSteps($ws, $all, 'start');
        $components = [];
        $runningCount = 0;
        $totalCount = count($steps);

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
                'used_by' => $step['used_by'],
                'via_sites' => $step['via_sites'],
                'state' => $state,
            ];
        }

        return [
            'active' => !empty($ws['active']) && $runningCount > 0,
            'status' => $totalCount > 0 && $runningCount === $totalCount ? 'running' : ($runningCount > 0 ? 'partial' : 'stopped'),
            'components' => $components,
            'running_count' => $runningCount,
            'total_count' => $totalCount,
        ] + $ws;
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
