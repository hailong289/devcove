<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\Config;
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
    public const UPSTREAM_LABEL = 'devcove.upstream';

    public static function containerName(array $server): string
    {
        return 'devcove-tunnel-' . strtolower((string) ($server['APP_NAME'] ?? ''));
    }

    /** @return array{state: string, url: string} state: off | starting | on | error */
    public function status(array $server): array
    {
        $name = self::containerName($server);
        $state = DockerLiveState::stateFor($name);
        if ($state === null || $state === 'not_created') {
            return ['state' => 'off', 'url' => ''];
        }
        // bin/ticker.php removes tunnels whose web server stopped; this covers the gap until its next pass.
        $upstream = self::upstreamOf(DockerExec::inspectNamedContainer($name)['Config'] ?? []);
        if (DockerLiveState::stateFor($upstream) !== 'running') {
            DockerExec::removeNamedContainer($name);
            DockerLiveState::resetCache();

            return ['state' => 'off', 'url' => ''];
        }
        if ($state !== 'running') {
            return ['state' => 'error', 'url' => ''];
        }
        $url = self::urlFromLogs((string) DockerExec::containerLogs($name, 200));
        if ($url === '' || !self::resolves($url)) {
            return ['state' => 'starting', 'url' => ''];
        }

        return ['state' => 'on', 'url' => $url];
    }

    /**
     * Cloudflare publishes the random hostname a few seconds after cloudflared prints it; opening it earlier
     * makes the user's machine cache "not found". Asks 1.1.1.1 directly so this check cannot poison that cache.
     */
    private static function resolves(string $url): bool
    {
        $marker = Config::runtimePath() . '/tunnel-dns-' . md5($url);
        if (is_file($marker)) {
            return true;
        }
        $query = 'https://1.1.1.1/dns-query?type=A&name=' . rawurlencode((string) parse_url($url, PHP_URL_HOST));
        $body = @file_get_contents($query, false, stream_context_create(['http' => ['header' => "Accept: application/dns-json\r\n", 'timeout' => 3]]));
        if (!self::dnsPublished($body)) {
            return false;
        }
        @touch($marker);

        return true;
    }

    /** DNS-over-HTTPS JSON body, or false when the query itself failed (then the link is not held back). */
    public static function dnsPublished(string|false $body): bool
    {
        return $body === false || !empty(json_decode($body, true)['Answer'] ?? null);
    }

    /** Removes every tunnel whose nginx/Apache container is not running; returns how many. */
    public static function stopOrphaned(): int
    {
        $filters = rawurlencode((string) json_encode(['label' => ['devcove.tunnel']]));
        $rows = json_decode((string) DockerEndpoint::request('GET', '/containers/json?all=1&filters=' . $filters, timeout: 5.0), true);
        $stopped = 0;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = ltrim((string) ($row['Names'][0] ?? ''), '/');
            if (str_starts_with($name, 'devcove-tunnel-') && DockerLiveState::stateFor(self::upstreamOf($row)) !== 'running') {
                $stopped += DockerExec::removeNamedContainer($name) ? 1 : 0;
            }
        }

        return $stopped;
    }

    /** Web server a tunnel points at, from its label (list row or inspect Config); older tunnels only have it in the command. */
    public static function upstreamOf(array $container): string
    {
        $label = (string) ($container['Labels'][self::UPSTREAM_LABEL] ?? '');
        if ($label !== '') {
            return $label;
        }
        $command = is_array($container['Cmd'] ?? null) ? implode(' ', $container['Cmd']) : (string) ($container['Command'] ?? '');

        return str_contains($command, 'apache_container') ? 'apache_container' : 'nginx_container';
    }

    /** @return array{state: string, url: string} */
    public function start(array $server): array
    {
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
        $config = [
            'Image' => self::IMAGE . ':' . self::TAG,
            // argv, no shell; the Host header makes nginx/Apache pick this site's server block.
            'Cmd' => ['tunnel', '--no-autoupdate', '--url', 'http://' . $upstream . ':80', '--http-host-header', $domain],
            'Labels' => ['devcove.tunnel' => $domain, self::UPSTREAM_LABEL => $upstream],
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

        return ['state' => 'starting', 'url' => ''];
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
