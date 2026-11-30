<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Support\Config;
use Manager\Support\DockerLiveState;

/**
 * What still stands between a just-saved site and a working URL: web server config applied,
 * PHP container running, domain resolvable on the host, HTTP answer. Each step is
 * ok | warn (answers, but maybe not as intended) | wait (still settling) | error (needs the user) | skip.
 */
final class SiteReadiness
{
    private readonly string $runtimePath;
    private readonly string $envPath;

    public function __construct(?string $runtimePath = null, ?string $envPath = null)
    {
        $this->runtimePath = rtrim($runtimePath ?? Config::runtimePath(), '/');
        $this->envPath = $envPath ?? Config::envPath();
    }

    /** @return list<array{id: string, state: string, message_key: string, parameters: array<string, mixed>}> */
    public function steps(array $server): array
    {
        $domain = strtolower((string) ($server['DOMAIN_NAME'] ?? ''));
        $apache = strtolower((string) ($server['WEB_SERVER'] ?? '')) === 'apache';
        $target = strtolower((string) ($server['TARGET'] ?? ''));
        $remote = $target !== '' && $target !== 'local';
        $phpContainer = (string) ($server['CONTAINER_PHP_VERSION'] ?? '');

        $web = $this->webStep($apache);
        $php = $remote
            ? self::step('php', 'skip', 'readiness.php_remote')
            : (DockerLiveState::stateFor($phpContainer) === 'running'
                ? self::step('php', 'ok', 'readiness.php_ok', ['container' => $phpContainer])
                : self::step('php', 'error', 'readiness.php_down', ['container' => $phpContainer]));
        $hostsState = '';
        foreach ((new HostsSync())->listedDomains([$server]) as $row) {
            $hostsState = (string) $row['hosts_state'];
        }
        $dns = match ($hostsState) {
            'wildcard', 'synced' => self::step('dns', 'ok', 'readiness.dns_ok'),
            'missing' => self::step('dns', 'error', 'readiness.dns_missing', ['domain' => $domain]),
            default => self::step('dns', 'wait', 'readiness.dns_unknown'),
        };

        // Before the config is applied the default server answers 200 for any name, so only probe after.
        $http = $web['state'] === 'ok'
            ? $this->httpStep((new SiteHealth())->probe($domain, $apache ? 'apache_container' : null), $php['state'])
            : self::step('http', 'wait', 'readiness.http_pending');

        return [$web, $php, $dns, $http];
    }

    /** @param array{status: int|null, state: string} $probe */
    public function httpStep(array $probe, string $phpState): array
    {
        $status = $probe['status'];
        if ($probe['state'] === 'up') {
            return self::step('http', 'ok', 'readiness.http_ok', ['status' => $status]);
        }
        if ($status === null) {
            return self::step('http', 'wait', 'readiness.http_unreachable');
        }
        // 502/503/504 while PHP is not up yet is expected to clear once the container runs.
        if (in_array($status, [502, 503, 504], true)) {
            return self::step('http', $phpState === 'ok' ? 'error' : 'wait', 'readiness.http_gateway', ['status' => $status]);
        }

        // 4xx still means the request reached the app (API-only apps often 404 on /), so it does not block.
        return $status >= 500
            ? self::step('http', 'error', 'readiness.http_app_error', ['status' => $status])
            : self::step('http', 'warn', 'readiness.http_client_error', ['status' => $status]);
    }

    private function webStep(bool $apache): array
    {
        $container = $apache ? 'apache_container' : 'nginx_container';
        $label = $apache ? 'Apache' : 'Nginx';
        if (DockerLiveState::stateFor($container) !== 'running') {
            return self::step('web', 'error', 'readiness.web_down', ['server' => $label, 'container' => $container]);
        }
        $saved = is_file($this->envPath) ? (int) filemtime($this->envPath) : 0;
        if (is_file($this->runtimePath . ($apache ? '/apache.reload' : '/nginx.reload'))) {
            return self::step('web', 'wait', 'readiness.web_applying', ['server' => $label]);
        }

        if ($apache) {
            $log = $this->runtimePath . '/apache.reload.log';
            $lines = is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
            $applied = is_file($log) && (int) filemtime($log) >= $saved;
            $ok = str_starts_with((string) end($lines), 'OK');
        } else {
            $status = (new NginxReload($this->runtimePath))->status() ?? [];
            $applied = strtotime((string) ($status['updated_at'] ?? '')) >= $saved;
            $ok = ($status['status'] ?? '') === 'success';
        }
        if (!$applied) {
            return self::step('web', 'wait', 'readiness.web_applying', ['server' => $label]);
        }

        return $ok
            ? self::step('web', 'ok', 'readiness.web_ok', ['server' => $label])
            : self::step('web', 'error', 'readiness.web_failed', ['server' => $label]);
    }

    private static function step(string $id, string $state, string $key, array $parameters = []): array
    {
        return ['id' => $id, 'state' => $state, 'message_key' => $key, 'parameters' => $parameters];
    }
}
