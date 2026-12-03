<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\DockerEndpoint;
use Manager\Support\DockerExec;
use Manager\Support\DockerLiveState;

/**
 * Public link for one site through a Cloudflare Quick Tunnel (no account, random *.trycloudflare.com URL
 * that changes on every start). One cloudflared container per site on the stack network, sending
 * requests to nginx_container or apache_container with the site's Host header.
 */
final class SiteTunnel
{
    public const IMAGE = 'cloudflare/cloudflared';
    public const TAG = '2025.11.1';
    public const EXPIRES_LABEL = 'multi-php.expires';
    /** Auto-stop choices in minutes (0 = until stopped by hand). */
    public const DURATIONS = [0, 30, 60, 120, 240, 480];

    public static function containerName(array $server): string
    {
        return 'multi-php-tunnel-' . strtolower((string) ($server['APP_NAME'] ?? ''));
    }

    /** @return array{state: string, url: string, expires_at: int} state: off | starting | on | error */
    public function status(array $server): array
    {
        $name = self::containerName($server);
        $state = DockerLiveState::stateFor($name);
        if ($state === null || $state === 'not_created') {
            return ['state' => 'off', 'url' => '', 'expires_at' => 0];
        }
        $expiresAt = (int) (DockerExec::inspectNamedContainer($name)['Config']['Labels'][self::EXPIRES_LABEL] ?? 0);
        // bin/ticker.php stops expired tunnels; this covers the gap until its next pass.
        if (self::isExpired($expiresAt, time())) {
            DockerExec::removeNamedContainer($name);
            DockerLiveState::resetCache();

            return ['state' => 'off', 'url' => '', 'expires_at' => 0];
        }
        if ($state !== 'running') {
            return ['state' => 'error', 'url' => '', 'expires_at' => $expiresAt];
        }
        $url = self::urlFromLogs((string) DockerExec::containerLogs($name, 200));

        return ['state' => $url === '' ? 'starting' : 'on', 'url' => $url, 'expires_at' => $expiresAt];
    }

    /** Removes every tunnel container whose auto-stop time has passed; returns how many. */
    public static function stopExpired(int $now): int
    {
        $filters = rawurlencode((string) json_encode(['label' => [self::EXPIRES_LABEL]]));
        $rows = json_decode((string) DockerEndpoint::request('GET', '/containers/json?all=1&filters=' . $filters, timeout: 5.0), true);
        $stopped = 0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = ltrim((string) ($row['Names'][0] ?? ''), '/');
            if (str_starts_with($name, 'multi-php-tunnel-') && self::isExpired((int) ($row['Labels'][self::EXPIRES_LABEL] ?? 0), $now)) {
                $stopped += DockerExec::removeNamedContainer($name) ? 1 : 0;
            }
        }

        return $stopped;
    }

    public static function isExpired(int $expiresAt, int $now): bool
    {
        return $expiresAt > 0 && $expiresAt <= $now;
    }

    /** @return array{state: string, url: string, expires_at: int} */
    public function start(array $server, int $minutes = 0): array
    {
        if (!in_array($minutes, self::DURATIONS, true)) {
            throw new HttpException('tunnel.invalid_duration', 422);
        }
        $domain = (string) ($server['DOMAIN_NAME'] ?? '');
        if ($domain === '' || ($server['APP_NAME'] ?? '') === '') {
            throw new HttpException('tunnel.no_domain', 422);
        }
        $upstream = strtolower((string) ($server['WEB_SERVER'] ?? '')) === 'apache' ? 'apache_container' : 'nginx_container';
        if (DockerLiveState::stateFor($upstream) !== 'running') {
            throw new HttpException('tunnel.web_down', 409, [], ['container' => $upstream]);
        }
        $network = self::stackNetwork();
        if ($network === '') {
            throw new HttpException('tunnel.start_failed', 500);
        }
        if (!DockerExec::imageExists(self::IMAGE . ':' . self::TAG)) {
            $pulled = DockerEndpoint::request('POST', '/images/create?fromImage=' . rawurlencode(self::IMAGE) . '&tag=' . self::TAG, null, null, [200], null, 180.0);
            if ($pulled === null || str_contains($pulled, '"error"')) {
                throw new HttpException('tunnel.pull_failed', 502);
            }
        }

        $name = self::containerName($server);
        DockerExec::removeNamedContainer($name);
        $expiresAt = $minutes > 0 ? time() + $minutes * 60 : 0;
        $config = [
            'Image' => self::IMAGE . ':' . self::TAG,
            // argv, no shell; the Host header makes nginx/Apache pick this site's server block.
            'Cmd' => ['tunnel', '--no-autoupdate', '--url', 'http://' . $upstream . ':80', '--http-host-header', $domain],
            'Labels' => ['multi-php.tunnel' => $domain] + ($expiresAt > 0 ? [self::EXPIRES_LABEL => (string) $expiresAt] : []),
            // No restart: a tunnel that comes back after a reboot would be public without anyone noticing.
            'HostConfig' => ['NetworkMode' => $network, 'RestartPolicy' => ['Name' => 'no']],
        ];
        $created = DockerEndpoint::request('POST', '/containers/create?name=' . rawurlencode($name), (string) json_encode($config), 'application/json', [201]);
        $id = is_string($created) ? (string) (json_decode($created, true)['Id'] ?? '') : '';
        $started = $id === '' ? 0 : DockerEndpoint::requestStatus('POST', '/containers/' . rawurlencode($id) . '/start');
        if ($started !== 204 && $started !== 304) {
            DockerExec::removeNamedContainer($name);
            throw new HttpException('tunnel.start_failed', 500);
        }
        DockerLiveState::resetCache();

        return ['state' => 'starting', 'url' => '', 'expires_at' => $expiresAt];
    }

    public function stop(array $server): void
    {
        if (!DockerExec::removeNamedContainer(self::containerName($server))) {
            throw new HttpException('tunnel.stop_failed', 500);
        }
        DockerLiveState::resetCache();
    }

    public static function urlFromLogs(string $logs): string
    {
        return preg_match_all('#https://(?!api\.)[a-z0-9-]+\.trycloudflare\.com#', $logs, $m) ? (string) end($m[0]) : '';
    }

    /** The compose network the Manager itself is on (app-network with the project prefix). */
    public static function stackNetwork(): string
    {
        $networks = array_keys(DockerExec::inspectNamedContainer('manager_container')['NetworkSettings']['Networks'] ?? []);
        foreach ($networks as $network) {
            if (str_ends_with((string) $network, 'app-network')) {
                return (string) $network;
            }
        }

        return (string) ($networks[0] ?? '');
    }
}
