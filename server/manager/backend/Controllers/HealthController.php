<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\ContainerStats;
use Manager\Models\EnvConfig;
use Manager\Models\PhpVersionCatalog;
use Manager\Models\SiteHealth;
use Manager\Support\DockerEndpoint;
use Manager\Support\DockerLiveState;

final class HealthController extends Controller
{
    public function sites(Request $request, array $params = []): Response
    {
        $health = new SiteHealth();
        $sites = [];
        foreach ((new EnvConfig())->allOrEmpty() as $key => $server) {
            if (!is_array($server) || !EnvConfig::isEnabled($server)) {
                continue;
            }
            if (count($sites) >= 50) {
                break;
            }
            $domain = (string) ($server['DOMAIN_NAME'] ?? '');
            $probe = $health->probe($domain);
            $sites[] = [
                'key' => (string) $key,
                'domain' => $domain,
                'status' => $probe['status'],
                'ms' => $probe['ms'],
                'state' => $probe['state'],
                'web_ip' => DockerLiveState::ipFor(strtolower((string) ($server['WEB_SERVER'] ?? '')) === 'apache' ? 'apache_container' : 'nginx_container'),
                'php_ip' => DockerLiveState::ipFor((string) ($server['CONTAINER_PHP_VERSION'] ?? '')),
            ];
        }

        return Response::json([
            'sites' => $sites,
            // Without dns_container, PHP containers resolve nothing; Home warns on this.
            'dns_state' => DockerLiveState::stateFor('dns_container'),
            'containers' => self::stackContainers(),
        ]);
    }

    /** DNS, both web servers and every PHP version: state and stack IP for Home's container strip. */
    private static function stackContainers(): array
    {
        $names = ['dns_container', 'nginx_container', 'apache_container'];
        foreach (PhpVersionCatalog::versions() as $config) {
            $names[] = (string) ($config['container'] ?? '');
        }
        $containers = [];
        foreach (array_unique(array_filter($names)) as $name) {
            $containers[] = ['name' => $name, 'state' => DockerLiveState::stateFor($name) ?? 'unknown', 'ip' => DockerLiveState::ipFor($name)];
        }

        return $containers;
    }

    public function ports(Request $request, array $params = []): Response
    {
        $service = (string) $request->queryParam('service', '');
        $health = new SiteHealth();
        $raw = DockerEndpoint::request('GET', '/containers/json?all=true');
        $list = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $list = is_array($decoded) ? $decoded : [];
        }
        $conflicts = $health->conflicts(
            $health->containersFromEngine($list),
            $health->serviceContainer($service),
            $health->servicePorts($service),
        );

        return Response::json(['conflicts' => $conflicts]);
    }

    public function containers(Request $request, array $params = []): Response
    {
        $names = array_values(array_filter(
            explode(',', (string) $request->queryParam('names', '')),
            static fn (string $name): bool => preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}$/', $name) === 1,
        ));

        return Response::json(['containers' => (new ContainerStats())->forNames($names)]);
    }

    /** CPU/RAM over the last hour for the Dashboard (sampled by bin/ticker.php). */
    public function history(Request $request, array $params = []): Response
    {
        return Response::json([
            'history' => (new ContainerStats())->history(),
            'step' => ContainerStats::HISTORY_STEP,
            'window' => ContainerStats::HISTORY_WINDOW,
            'now' => time(),
        ]);
    }
}
