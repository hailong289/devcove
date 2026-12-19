<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Support\ActivitySanitizer;
use Manager\Support\Config;
use Manager\Support\DockerEndpoint;
use Manager\Support\DockerLiveState;

/**
 * Aggregated root-cause diagnostics ("Doctor") built on top of SiteHealth, SiteReadiness,
 * DockerConnection, HostsSync, NginxReload, and container live state.
 *
 * Each check carries a bounded timeout and an explicit execution scope:
 * - docker_daemon: queried against Docker Engine / endpoint
 * - container: checked inside Manager / Docker network
 * - host_check: relies on host-side helper or requires host verification
 */
final class DoctorReport
{
    public const TCP_TIMEOUT_SECONDS = 1.5;

    /** @var array<string, array{container: string, port: int, label: string}> */
    private const INFRA_PROBES = [
        'mysql' => ['container' => 'mysql_container', 'port' => 3306, 'label' => 'MySQL'],
        'postgres' => ['container' => 'postgres_container', 'port' => 5432, 'label' => 'PostgreSQL'],
        'redis' => ['container' => 'redis_container', 'port' => 6379, 'label' => 'Redis'],
        'rabbitmq' => ['container' => 'rabbitmq_container', 'port' => 5672, 'label' => 'RabbitMQ'],
        'kafka' => ['container' => 'kafka_container', 'port' => 9092, 'label' => 'Kafka'],
        'mailpit' => ['container' => 'mailpit_container', 'port' => 1025, 'label' => 'Mailpit'],
        'minio' => ['container' => 'minio_container', 'port' => 9000, 'label' => 'MinIO'],
    ];

    /** @var (callable(string, int, float): array{ok: bool, ms: ?int, error: ?string})|null */
    private mixed $tcpProbe;

    /** @var (callable(string, ?string): array{status: ?int, ms: ?int, state: string})|null */
    private mixed $httpProbe;

    /** @var (callable(string): ?string)|null */
    private mixed $stateResolver;

    private readonly string $projectPath;

    private readonly string $runtimePath;

    private readonly string $envPath;

    public function __construct(
        ?string $projectPath = null,
        ?string $runtimePath = null,
        ?string $envPath = null,
        ?callable $tcpProbe = null,
        ?callable $httpProbe = null,
        ?callable $stateResolver = null,
    ) {
        $this->projectPath = rtrim($projectPath ?? Config::projectPath(), '/');
        $this->runtimePath = rtrim($runtimePath ?? Config::runtimePath(), '/');
        $this->envPath = $envPath ?? Config::envPath();
        $this->tcpProbe = $tcpProbe;
        $this->httpProbe = $httpProbe;
        $this->stateResolver = $stateResolver;
    }

    /**
     * Run a full diagnostic snapshot (optionally scoped to one site key).
     *
     * @return array<string, mixed>
     */
    public function run(string $siteKeyFilter = ''): array
    {
        $started = microtime(true);
        if ($this->stateResolver === null) {
            DockerLiveState::resetCache();
        }

        $checks = [];
        $dockerCheck = $this->checkDocker();
        $checks[] = $dockerCheck;

        $nginxCheck = $this->checkWebServer('nginx');
        $checks[] = $nginxCheck;

        $apacheState = $this->containerState('apache_container');
        if ($apacheState !== null && $apacheState !== 'not_created') {
            $checks[] = $this->checkWebServer('apache');
        }

        $portsCheck = $this->checkPortConflicts();
        $checks[] = $portsCheck;

        $serviceChecks = $this->checkInfraServices();
        foreach ($serviceChecks as $svcCheck) {
            $checks[] = $svcCheck;
        }

        $sites = $this->checkSites($siteKeyFilter);

        $summary = ['ok' => 0, 'warn' => 0, 'error' => 0];
        foreach ($checks as $c) {
            $st = (string) ($c['status'] ?? 'ok');
            if (isset($summary[$st])) {
                $summary[$st]++;
            }
        }
        foreach ($sites as $site) {
            $st = (string) ($site['status'] ?? 'ok');
            if (isset($summary[$st])) {
                $summary[$st]++;
            }
        }

        return [
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'overall' => $summary['error'] > 0 ? 'error' : ($summary['warn'] > 0 ? 'warn' : 'ok'),
            'summary' => $summary,
            'checks' => $checks,
            'sites' => $sites,
        ];
    }

    /**
     * Produce a redacted diagnostic bundle safe to attach to bug reports / GitHub issues.
     *
     * @return array<string, mixed>
     */
    public function exportRedacted(string $siteKeyFilter = ''): array
    {
        $report = $this->run($siteKeyFilter);
        $conn = $this->safeDockerConnectionSummary();
        $bundle = [
            'format' => 'devcove-doctor-report',
            'version' => 1,
            'redacted' => true,
            'generated_at' => $report['generated_at'],
            'environment' => [
                'php_version' => PHP_VERSION,
                'os' => PHP_OS_FAMILY,
                'docker_connection' => $conn,
            ],
            'overall' => $report['overall'],
            'summary' => $report['summary'],
            'checks' => $report['checks'],
            'sites' => $report['sites'],
        ];

        $json = json_encode($bundle, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $redactedJson = ActivitySanitizer::redactString($json);
        $decoded = json_decode($redactedJson, true);

        return is_array($decoded) ? $decoded : $bundle;
    }

    /**
     * Pure root-cause classifier shared by run() and unit checks.
     *
     * @param array{
     *     source_exists: bool,
     *     docroot_exists: bool,
     *     web_running: bool,
     *     web_config_ok: bool,
     *     php_running: bool,
     *     php_fpm_reachable: ?bool,
     *     dns_state: string,
     *     http_status: ?int,
     *     http_state: string,
     *     web_server: string,
     *     php_service: string,
     *     domain: string
     * } $facts
     * @return array{status: string, diagnosis_key: string, diagnosis_params: array<string, mixed>, remedy: ?array<string, mixed>}
     */
    public static function diagnoseSite(array $facts): array
    {
        $webLabel = $facts['web_server'] === 'apache' ? 'Apache' : 'Nginx';

        if (!$facts['web_running']) {
            return [
                'status' => 'error',
                'diagnosis_key' => 'doctor.cause_web_down',
                'diagnosis_params' => ['server' => $webLabel],
                'remedy' => $facts['web_server'] === 'nginx'
                    ? ['type' => 'start_nginx', 'label_key' => 'doctor.remedy_start_nginx']
                    : ['type' => 'open_route', 'route' => '/apache', 'label_key' => 'doctor.remedy_open_apache'],
            ];
        }

        if (!$facts['web_config_ok']) {
            return [
                'status' => 'error',
                'diagnosis_key' => 'doctor.cause_web_config_error',
                'diagnosis_params' => ['server' => $webLabel],
                'remedy' => [
                    'type' => 'open_route',
                    'route' => $facts['web_server'] === 'apache' ? '/apache' : '/nginx',
                    'label_key' => 'doctor.remedy_inspect_web_config',
                ],
            ];
        }

        if (!$facts['php_running']) {
            $statusCode = $facts['http_status'];
            return [
                'status' => 'error',
                'diagnosis_key' => $statusCode !== null && in_array($statusCode, [502, 503, 504], true)
                    ? 'doctor.cause_502_php_stopped'
                    : 'doctor.cause_php_stopped',
                'diagnosis_params' => [
                    'status' => $statusCode ?? 502,
                    'service' => $facts['php_service'] ?: 'PHP',
                ],
                'remedy' => $facts['php_service'] !== ''
                    ? ['type' => 'start_php', 'service' => $facts['php_service'], 'label_key' => 'doctor.remedy_start_php']
                    : ['type' => 'open_route', 'route' => '/php-versions', 'label_key' => 'doctor.remedy_open_php'],
            ];
        }

        if ($facts['php_fpm_reachable'] === false) {
            return [
                'status' => 'error',
                'diagnosis_key' => 'doctor.cause_php_fpm_unreachable',
                'diagnosis_params' => ['service' => $facts['php_service'] ?: 'PHP'],
                'remedy' => $facts['php_service'] !== ''
                    ? ['type' => 'restart_php', 'service' => $facts['php_service'], 'label_key' => 'doctor.remedy_restart_php']
                    : null,
            ];
        }

        if (!$facts['source_exists'] || !$facts['docroot_exists']) {
            return [
                'status' => 'error',
                'diagnosis_key' => !$facts['source_exists']
                    ? 'doctor.cause_source_missing'
                    : 'doctor.cause_docroot_missing',
                'diagnosis_params' => ['domain' => $facts['domain']],
                'remedy' => ['type' => 'open_route', 'route' => '/', 'label_key' => 'doctor.remedy_check_site'],
            ];
        }

        if ($facts['dns_state'] === 'missing') {
            return [
                'status' => 'warn',
                'diagnosis_key' => 'doctor.cause_hosts_missing',
                'diagnosis_params' => ['domain' => $facts['domain']],
                'remedy' => ['type' => 'write_hosts', 'domain' => $facts['domain'], 'label_key' => 'readiness.write_hosts'],
            ];
        }

        if ($facts['http_state'] === 'error' || ($facts['http_status'] !== null && $facts['http_status'] >= 500)) {
            return [
                'status' => 'error',
                'diagnosis_key' => 'doctor.cause_http_5xx',
                'diagnosis_params' => ['status' => $facts['http_status'] ?? 500],
                'remedy' => ['type' => 'open_route', 'route' => '/logs', 'label_key' => 'doctor.remedy_open_logs'],
            ];
        }

        if ($facts['http_status'] !== null && $facts['http_status'] >= 400) {
            return [
                'status' => 'warn',
                'diagnosis_key' => 'doctor.cause_http_4xx',
                'diagnosis_params' => ['status' => $facts['http_status']],
                'remedy' => null,
            ];
        }

        return [
            'status' => 'ok',
            'diagnosis_key' => 'doctor.cause_healthy',
            'diagnosis_params' => ['status' => $facts['http_status'] ?? 200],
            'remedy' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkDocker(): array
    {
        $conn = $this->safeDockerConnectionSummary();
        $reachable = $this->stateResolver !== null
            ? true
            : (DockerEndpoint::request('GET', '/_ping', null, null, [200], timeout: 3.0) !== null);

        return [
            'id' => 'docker_endpoint',
            'scope' => 'docker_daemon',
            'status' => $reachable ? 'ok' : 'error',
            'title_key' => 'doctor.check_docker',
            'message_key' => $reachable ? 'doctor.docker_ok' : 'doctor.docker_unreachable',
            'parameters' => ['mode' => $conn['mode'], 'endpoint' => $conn['endpoint']],
            'remedy' => $reachable
                ? null
                : ['type' => 'open_route', 'route' => '/php-controller', 'label_key' => 'doctor.remedy_docker_settings'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkWebServer(string $server): array
    {
        $container = $server === 'apache' ? 'apache_container' : 'nginx_container';
        $label = $server === 'apache' ? 'Apache' : 'Nginx';
        $state = $this->containerState($container) ?? 'not_created';

        if ($state !== 'running') {
            return [
                'id' => 'web_' . $server,
                'scope' => 'docker_daemon',
                'status' => $server === 'nginx' ? 'error' : 'warn',
                'title_key' => 'doctor.check_web',
                'title_params' => ['server' => $label],
                'message_key' => 'doctor.container_not_running',
                'parameters' => ['container' => $container, 'state' => $state],
                'remedy' => $server === 'nginx'
                    ? ['type' => 'start_nginx', 'label_key' => 'doctor.remedy_start_nginx']
                    : ['type' => 'open_route', 'route' => '/apache', 'label_key' => 'doctor.remedy_open_apache'],
            ];
        }

        $configOk = $this->isWebConfigOk($server);
        if (!$configOk) {
            return [
                'id' => 'web_' . $server,
                'scope' => 'container',
                'status' => 'error',
                'title_key' => 'doctor.check_web',
                'title_params' => ['server' => $label],
                'message_key' => 'doctor.web_reload_failed',
                'parameters' => ['server' => $label],
                'remedy' => [
                    'type' => 'open_route',
                    'route' => $server === 'apache' ? '/apache' : '/nginx',
                    'label_key' => 'doctor.remedy_inspect_web_config',
                ],
            ];
        }

        return [
            'id' => 'web_' . $server,
            'scope' => 'container',
            'status' => 'ok',
            'title_key' => 'doctor.check_web',
            'title_params' => ['server' => $label],
            'message_key' => 'doctor.web_ok',
            'parameters' => ['server' => $label],
            'remedy' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkPortConflicts(): array
    {
        $conflicts = [];
        if ($this->stateResolver === null) {
            try {
                $health = new SiteHealth();
                $all = $health->portConflicts();
                foreach ($all as $service => $items) {
                    foreach ($items as $conflict) {
                        $conflicts[] = $service . ':' . $conflict['port'] . ' (' . $conflict['holder'] . ')';
                    }
                }
            } catch (\Throwable) {
                // Ignore if Docker engine is unreachable (already reported by docker_endpoint).
            }
        }

        return [
            'id' => 'port_conflicts',
            'scope' => 'docker_daemon',
            'status' => $conflicts === [] ? 'ok' : 'warn',
            'title_key' => 'doctor.check_ports',
            'message_key' => $conflicts === [] ? 'doctor.ports_ok' : 'doctor.ports_conflict',
            'parameters' => ['list' => implode(', ', $conflicts)],
            'remedy' => $conflicts === []
                ? null
                : ['type' => 'open_route', 'route' => '/services', 'label_key' => 'doctor.remedy_open_services'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function checkInfraServices(): array
    {
        $results = [];
        foreach (self::INFRA_PROBES as $service => $info) {
            $state = $this->containerState($info['container']) ?? 'not_created';
            if ($state === 'not_created') {
                continue;
            }
            if ($state !== 'running') {
                $results[] = [
                    'id' => 'service_' . $service,
                    'scope' => 'docker_daemon',
                    'status' => 'warn',
                    'title_key' => 'doctor.check_service',
                    'title_params' => ['service' => $info['label']],
                    'message_key' => 'doctor.service_stopped',
                    'parameters' => ['service' => $info['label'], 'state' => $state],
                    'remedy' => [
                        'type' => 'start_infra',
                        'service' => $service,
                        'label_key' => 'doctor.remedy_start_service',
                        'label_params' => ['service' => $info['label']],
                    ],
                ];
                continue;
            }

            $probe = $this->probeTcp($info['container'], $info['port']);
            $results[] = [
                'id' => 'service_' . $service,
                'scope' => 'container',
                'status' => $probe['ok'] ? 'ok' : 'error',
                'title_key' => 'doctor.check_service',
                'title_params' => ['service' => $info['label']],
                'message_key' => $probe['ok'] ? 'doctor.service_reachable' : 'doctor.service_unreachable',
                'parameters' => [
                    'service' => $info['label'],
                    'host' => $info['container'] . ':' . $info['port'],
                    'ms' => $probe['ms'] ?? 0,
                    'error' => ActivitySanitizer::redactString((string) ($probe['error'] ?? '')),
                ],
                'remedy' => $probe['ok']
                    ? null
                    : ['type' => 'open_route', 'route' => '/services/' . $service . '/logs', 'label_key' => 'doctor.remedy_view_logs'],
            ];
        }

        return $results;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function checkSites(string $siteKeyFilter): array
    {
        $servers = (new EnvConfig($this->envPath))->allOrEmpty();
        if ($servers === []) {
            return [];
        }

        $hostsMap = [];
        try {
            foreach ((new HostsSync($this->runtimePath))->listedDomains($servers) as $row) {
                $hostsMap[strtolower((string) ($row['domain'] ?? ''))] = (string) ($row['hosts_state'] ?? 'unknown');
            }
        } catch (\Throwable) {
            // Host helper status optional.
        }

        $phpContainerToService = [];
        foreach (PhpVersionCatalog::versions($this->projectPath) as $svc => $cfg) {
            $phpContainerToService[(string) ($cfg['container'] ?? '')] = (string) $svc;
        }

        $out = [];
        foreach ($servers as $key => $server) {
            if (!is_array($server)) {
                continue;
            }
            if ($siteKeyFilter !== '' && $key !== $siteKeyFilter) {
                continue;
            }
            if (($server['ENABLED'] ?? true) === false) {
                continue;
            }

            $domain = strtolower(trim((string) ($server['DOMAIN_NAME'] ?? '')));
            $appName = (string) ($server['APP_NAME'] ?? $key);
            $serverPath = (string) ($server['SERVER_PATH'] ?? '');
            $phpContainer = (string) ($server['CONTAINER_PHP_VERSION'] ?? '');
            $phpService = $phpContainerToService[$phpContainer] ?? '';
            $webServer = strtolower((string) ($server['WEB_SERVER'] ?? 'nginx')) === 'apache' ? 'apache' : 'nginx';
            $webContainer = $webServer === 'apache' ? 'apache_container' : 'nginx_container';

            $webRunning = $this->containerState($webContainer) === 'running';
            $webConfigOk = $this->isWebConfigOk($webServer);
            $phpRunning = $phpContainer !== '' && $this->containerState($phpContainer) === 'running';
            $fpmProbe = $phpRunning ? $this->probeTcp($phpContainer, 9000) : null;

            [$sourceExists, $docrootExists, $hostDocroot] = $this->checkMountPaths($serverPath, $phpService);
            $dnsState = $domain !== '' ? ($hostsMap[$domain] ?? 'unknown') : 'unknown';

            $httpProbe = ['status' => null, 'ms' => null, 'state' => 'error'];
            if ($webRunning && $domain !== '') {
                $httpProbe = $this->probeHttp($domain, $webServer === 'apache' ? 'apache_container' : null);
            }

            $diagnosis = self::diagnoseSite([
                'source_exists' => $sourceExists,
                'docroot_exists' => $docrootExists,
                'web_running' => $webRunning,
                'web_config_ok' => $webConfigOk,
                'php_running' => $phpRunning,
                'php_fpm_reachable' => $fpmProbe !== null ? $fpmProbe['ok'] : null,
                'dns_state' => $dnsState,
                'http_status' => $httpProbe['status'],
                'http_state' => $httpProbe['state'],
                'web_server' => $webServer,
                'php_service' => $phpService,
                'domain' => $domain !== '' ? $domain : $appName,
            ]);

            $chain = [
                [
                    'id' => 'http',
                    'scope' => 'container',
                    'status' => $httpProbe['state'] === 'up' ? 'ok' : ($webRunning ? 'error' : 'warn'),
                    'detail' => $httpProbe['status'] !== null
                        ? ('HTTP ' . $httpProbe['status'] . ($httpProbe['ms'] !== null ? ' (' . $httpProbe['ms'] . ' ms)' : ''))
                        : 'unreachable',
                ],
                [
                    'id' => 'web',
                    'scope' => 'container',
                    'status' => ($webRunning && $webConfigOk) ? 'ok' : 'error',
                    'detail' => ($webServer === 'apache' ? 'Apache' : 'Nginx') . ': ' . ($webRunning ? ($webConfigOk ? 'running' : 'config error') : 'stopped'),
                ],
                [
                    'id' => 'php',
                    'scope' => 'docker_daemon',
                    'status' => $phpRunning && ($fpmProbe === null || $fpmProbe['ok']) ? 'ok' : 'error',
                    'detail' => ($phpService ?: $phpContainer) . ': ' . ($phpRunning ? ($fpmProbe && $fpmProbe['ok'] ? 'PHP-FPM :9000 ok' : 'PHP-FPM unreachable') : 'stopped'),
                ],
                [
                    'id' => 'source',
                    'scope' => 'container',
                    'status' => ($sourceExists && $docrootExists) ? 'ok' : 'error',
                    'detail' => $hostDocroot !== '' ? $hostDocroot : $serverPath,
                ],
                [
                    'id' => 'dns',
                    'scope' => 'host_check',
                    'status' => in_array($dnsState, ['synced', 'wildcard'], true) ? 'ok' : ($dnsState === 'missing' ? 'warn' : 'warn'),
                    'detail' => $dnsState,
                ],
            ];

            $out[] = [
                'key' => $key,
                'app_name' => $appName,
                'domain' => $domain,
                'web_server' => $webServer,
                'php_service' => $phpService,
                'status' => $diagnosis['status'],
                'diagnosis_key' => $diagnosis['diagnosis_key'],
                'diagnosis_params' => $diagnosis['diagnosis_params'],
                'remedy' => $diagnosis['remedy'],
                'chain' => $chain,
            ];
        }

        return $out;
    }

    /**
     * Map container SERVER_PATH (/var/www/source/...) back to host-mounted project path.
     *
     * @return array{0: bool, 1: bool, 2: string} [sourceRootExists, docrootExists, relativePath]
     */
    private function checkMountPaths(string $serverPath, string $phpService): array
    {
        $serverPath = trim($serverPath);
        if ($serverPath === '') {
            return [false, false, ''];
        }
        $prefix = $phpService !== '' ? PhpVersionId::sourcePrefix($phpService) : '/var/www/source';
        $hostRootRel = $phpService !== '' ? ('server/' . PhpVersionId::sourceDirName($phpService)) : 'server/source';
        $hostRootAbs = $this->projectPath . '/' . ltrim($hostRootRel, '/');
        $sourceRootExists = is_dir($hostRootAbs);

        if (!str_starts_with($serverPath, $prefix)) {
            return [$sourceRootExists, false, $serverPath];
        }

        $sub = ltrim(substr($serverPath, strlen($prefix)), '/');
        $fullDocroot = $sub === '' ? $hostRootAbs : ($hostRootAbs . '/' . $sub);
        $relDisplay = $sub === '' ? $hostRootRel : ($hostRootRel . '/' . $sub);

        return [$sourceRootExists, is_dir($fullDocroot), $relDisplay];
    }

    private function isWebConfigOk(string $server): bool
    {
        if ($server === 'apache') {
            $log = $this->runtimePath . '/apache.reload.log';
            if (!is_file($log)) {
                return true;
            }
            $lines = file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $last = (string) end($lines);

            return $last === '' || str_starts_with($last, 'OK');
        }

        $status = (new NginxReload($this->runtimePath))->status();
        if (!is_array($status)) {
            return true;
        }

        return ($status['status'] ?? 'success') === 'success';
    }

    private function containerState(string $container): ?string
    {
        if ($this->stateResolver !== null) {
            return ($this->stateResolver)($container);
        }

        return DockerLiveState::stateFor($container);
    }

    /**
     * @return array{ok: bool, ms: ?int, error: ?string}
     */
    private function probeTcp(string $host, int $port): array
    {
        if ($this->tcpProbe !== null) {
            return ($this->tcpProbe)($host, $port, self::TCP_TIMEOUT_SECONDS);
        }

        $start = microtime(true);
        $errno = 0;
        $errstr = '';
        $sock = @fsockopen($host, $port, $errno, $errstr, self::TCP_TIMEOUT_SECONDS);
        $ms = (int) round((microtime(true) - $start) * 1000);
        if ($sock === false) {
            return [
                'ok' => false,
                'ms' => $ms,
                'error' => $errstr !== '' ? $errstr : ('TCP error ' . $errno),
            ];
        }
        fclose($sock);

        return ['ok' => true, 'ms' => $ms, 'error' => null];
    }

    /**
     * @return array{status: ?int, ms: ?int, state: string}
     */
    private function probeHttp(string $domain, ?string $upstream): array
    {
        if ($this->httpProbe !== null) {
            return ($this->httpProbe)($domain, $upstream);
        }

        return (new SiteHealth())->probe($domain, $upstream);
    }

    /**
     * @return array{mode: string, endpoint: string}
     */
    private function safeDockerConnectionSummary(): array
    {
        try {
            $cfg = (new DockerConnection($this->runtimePath))->load();
            $mode = (string) ($cfg['mode'] ?? 'local');
            $endpoint = match ($mode) {
                'tcp' => ActivitySanitizer::redactString((string) ($cfg['host'] ?? '')),
                'ssh' => ActivitySanitizer::redactString((string) ($cfg['ssh_host'] ?? '')),
                default => 'local socket',
            };

            return ['mode' => $mode, 'endpoint' => $endpoint];
        } catch (\Throwable) {
            return ['mode' => 'local', 'endpoint' => 'local socket'];
        }
    }
}
