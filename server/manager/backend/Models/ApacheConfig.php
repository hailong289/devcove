<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\Config;
use Manager\Support\ConfigHistory;
use Manager\Support\DockerExec;
use Manager\Support\DockerLiveState;
use Manager\Support\HostPorts;

/**
 * The vhosts in apache/sites (editable; httpd.conf stays a file in the repo, like nginx.conf).
 * generate-vhosts.sh keeps an edited vhost until the site's host/path/PHP/SSL (its first line) changes.
 * Reloads go through runtime/apache.reload, which scripts/apache/entrypoint.sh checks with `httpd -t` first.
 */
final class ApacheConfig
{
    private const MAX_BYTES = 524288;

    private readonly string $projectPath;
    private readonly string $runtimePath;

    public function __construct(?string $projectPath = null, ?string $runtimePath = null)
    {
        $this->projectPath = rtrim($projectPath ?? Config::projectPath(), '/');
        $this->runtimePath = rtrim($runtimePath ?? Config::runtimePath(), '/');
    }

    public function details(): array
    {
        $vhosts = [];
        foreach (glob($this->projectPath . '/apache/sites/*.conf') ?: [] as $file) {
            $vhosts[] = [
                'name' => basename($file),
                'content' => (string) file_get_contents($file),
                'size' => (int) filesize($file),
                'updated_at' => date(DATE_ATOM, (int) filemtime($file)),
            ];
        }
        $log = $this->runtimePath . '/apache.reload.log';

        $ports = HostPorts::read('apache');

        return [
            'http_port' => $ports['http'],
            'https_port' => $ports['https'],
            'ip' => DockerLiveState::ipFor('apache_container'),
            'vhosts' => $vhosts,
            'reload_log' => is_file($log) ? (string) file_get_contents($log) : '',
            'reload_log_updated_at' => is_file($log) ? date(DATE_ATOM, (int) filemtime($log)) : null,
        ];
    }

    /**
     * Overwrites one existing vhost and asks Apache to reload. While Apache runs, `httpd -t` checks the
     * new file first and the old content is put back on error, so a broken vhost never stays on disk.
     *
     * @return bool whether the syntax was checked (false when Apache is not running)
     */
    public function saveVhost(string $name, string $content): bool
    {
        $path = $this->vhostPath($name);
        if (strlen($content) > self::MAX_BYTES) {
            throw new HttpException('apache.config_too_large', 422);
        }
        if (!preg_match('//u', $content)) {
            throw new HttpException('apache.config_invalid_utf8', 422);
        }
        $old = (string) file_get_contents($path);
        if (!is_writable($path) || file_put_contents($path, $content, LOCK_EX) === false) {
            throw new HttpException('apache.config_not_writable', 500);
        }
        $error = $this->syntaxError();
        if ($error !== null && $error !== '') {
            file_put_contents($path, $old, LOCK_EX);
            throw new HttpException('apache.vhost_syntax', 422, [], ['output' => $error]);
        }
        ConfigHistory::snapshotSafe('apache', 'apache/sites/' . basename($path), $old, $content, 'save', $this->runtimePath, $this->projectPath);
        $this->requestReload();

        return $error === '';
    }

    /** Deletes an edited vhost; the reload regenerates it from env.json. */
    public function resetVhost(string $name): void
    {
        $path = $this->vhostPath($name);
        if (!unlink($path)) {
            throw new HttpException('apache.config_not_writable', 500);
        }
        $this->requestReload();
    }

    private function vhostPath(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.conf$/', $name)) {
            throw new HttpException('apache.vhost_invalid_name', 400);
        }
        $path = $this->projectPath . '/apache/sites/' . $name;
        if (!is_file($path)) {
            throw new HttpException('apache.vhost_missing', 404);
        }

        return $path;
    }

    /** @return string|null null when Apache is not running (not checked), '' when valid, else httpd -t output */
    private function syntaxError(): ?string
    {
        if (DockerLiveState::stateFor('apache_container') !== 'running') {
            return null;
        }
        $id = DockerExec::containerIdByName('apache_container');
        if ($id === null) {
            return null;
        }
        $result = DockerExec::run($id, ['httpd', '-t'], timeoutSeconds: 15);
        if ($result['exit_code'] === 0) {
            return '';
        }
        $output = trim($result['stderr'] . "\n" . $result['stdout']);

        return mb_substr($output !== '' ? $output : 'httpd -t failed', -600);
    }

    /** Per-domain logs in apache/logs, read with the Nginx helpers (same <domain>_access/_error.log naming). */
    public function domainLogs(): NginxManagement
    {
        return new NginxManagement(logsPath: $this->projectPath . '/apache/logs');
    }

    /**
     * Saves host ports to .env; recreates Apache when it exists so the new mapping applies.
     *
     * @return string request id of the recreate job, '' when the container is not created
     */
    public function updatePorts(mixed $http, mixed $https): string
    {
        HostPorts::save('apache', ['http' => $http, 'https' => $https]);
        if (!in_array(DockerLiveState::stateFor('apache_container'), ['running', 'stopped'], true)) {
            return '';
        }

        return (new ComposeFileRuntime(projectPath: $this->projectPath))->request('apache.yml', 'recreate');
    }

    public function requestReload(): void
    {
        if (!is_dir($this->runtimePath) && !mkdir($this->runtimePath, 0775, true) && !is_dir($this->runtimePath)) {
            throw new HttpException('error.runtime_directory', 500);
        }
        if (file_put_contents($this->runtimePath . '/apache.reload', date(DATE_ATOM), LOCK_EX) === false) {
            throw new HttpException('error.reload_request', 500);
        }
    }
}
