<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\HttpException;
use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\DnsConfig;
use Manager\Models\EnvConfig;
use Manager\Models\HostsSync;
use Manager\Models\NginxReload;
use Manager\Models\PhpVersionCatalog;
use Manager\Models\SslCertificates;
use Manager\Support\Config;
use Manager\Support\LocalCertTrust;

final class DomainController extends Controller
{
    public function index(Request $request, array $params = []): Response
    {
        $env = new EnvConfig();
        $hosts = new HostsSync();
        $servers = $env->allOrEmpty();
        $hostsStatus = $hosts->status();

        return Response::json([
            'domains' => $hosts->listedDomains($servers, $hostsStatus),
            'hosts_status' => $hostsStatus,
        ]);
    }

    public function store(Request $request, array $params = []): Response
    {
        $hosts = new HostsSync();
        $body = $request->json();
        $domain = $hosts->normalizeDomain((string) ($body['domain_name'] ?? ''));
        $error = $hosts->validateDomain($domain);
        if ($error !== null) {
            throw new HttpException('validation.failed', 422, ['domain_name' => $error]);
        }
        $proxyUrl = self::proxyUrl($body);

        $env = new EnvConfig();
        $servers = $env->allOrEmpty();
        foreach ($servers as $server) {
            if (strcasecmp((string) ($server['DOMAIN_NAME'] ?? ''), $domain) === 0) {
                throw new HttpException('validation.failed', 422, [
                    'domain_name' => ['key' => 'validation.duplicate_domain'],
                ]);
            }
        }

        $extras = $hosts->extras();
        if (in_array($domain, $extras, true)) {
            throw new HttpException('validation.failed', 422, [
                'domain_name' => ['key' => 'validation.duplicate_domain'],
            ]);
        }

        $extras[] = $domain;
        $hosts->saveExtras($extras);
        if ($proxyUrl !== '') {
            $hosts->saveProxy($domain, $proxyUrl);
            self::reloadNginx();
        }
        DnsConfig::sync();
        // Force admin write so watch mode elevates immediately (Manager cannot write hosts itself).
        if (!$hosts->coveredByWildcard($domain)) {
            $hosts->request(true, $domain, (string) ($body['hosts_write_token'] ?? ''));
        }

        return Response::json([
            'domain_name' => $domain,
            'message_key' => 'hosts.domain_added',
            'domains' => $hosts->listedDomains($servers, $hosts->status()),
            'hosts_status' => $hosts->status(),
            'pending_sync' => $hosts->pendingSync(),
            'manual' => $hosts->manualHint($hosts->desiredDomains($servers)),
            'bootstrap' => $this->bootstrapPayload(),
        ], 201);
    }

    public function update(Request $request, array $params = []): Response
    {
        $key = (string) ($params['key'] ?? '');
        $body = $request->json();
        $hosts = new HostsSync();
        $env = new EnvConfig();
        $servers = $env->all();

        if (!isset($servers[$key])) {
            throw new HttpException('error.server_missing', 404);
        }

        $server = $servers[$key];
        $validation = $env->validate([
            'app_name' => (string) ($server['APP_NAME'] ?? ''),
            'domain_name' => (string) ($body['domain_name'] ?? ''),
            'server_path' => (string) ($server['SERVER_PATH'] ?? ''),
            'php_version' => PhpVersionCatalog::versionFromContainer(
                (string) ($server['CONTAINER_PHP_VERSION'] ?? '')
            ),
            'enabled' => EnvConfig::isEnabled($server),
        ], $servers, $key);

        if ($validation['errors'] !== []) {
            throw new HttpException('validation.failed', 422, $validation['errors']);
        }

        $ssl = new SslCertificates(Config::projectPath());
        $ssl->persist(
            $server,
            $validation['server'],
            (string) ($validation['ssl_certificate'] ?? ''),
            (string) ($validation['ssl_private_key'] ?? '')
        );
        LocalCertTrust::refresh();

        $servers[$key] = $validation['server'];
        $env->save($servers);
        DnsConfig::sync();
        if (!$hosts->coveredByWildcard((string) ($validation['server']['DOMAIN_NAME'] ?? ''))) {
            $hosts->request(true, (string) ($validation['server']['DOMAIN_NAME'] ?? ''), (string) ($body['hosts_write_token'] ?? ''));
        }

        return Response::json([
            'key' => $key,
            'server' => $validation['server'],
            'message_key' => 'flash.domain_updated',
            'pending_sync' => $hosts->pendingSync(),
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    public function updateExtra(Request $request, array $params = []): Response
    {
        $hosts = new HostsSync();
        $current = $hosts->normalizeDomain((string) ($params['domain'] ?? ''));
        $next = $hosts->normalizeDomain((string) ($request->json()['domain_name'] ?? ''));
        $error = $hosts->validateDomain($next);
        if ($error !== null) {
            throw new HttpException('validation.failed', 422, ['domain_name' => $error]);
        }
        $proxyUrl = self::proxyUrl($request->json());

        $extras = $hosts->extras();
        if (!in_array($current, $extras, true)) {
            throw new HttpException('error.domain_missing', 404);
        }

        $env = new EnvConfig();
        $servers = $env->allOrEmpty();
        foreach ($servers as $server) {
            if (strcasecmp((string) ($server['DOMAIN_NAME'] ?? ''), $next) === 0) {
                throw new HttpException('validation.failed', 422, [
                    'domain_name' => ['key' => 'validation.duplicate_domain'],
                ]);
            }
        }
        foreach ($extras as $extra) {
            if ($extra !== $current && strcasecmp($extra, $next) === 0) {
                throw new HttpException('validation.failed', 422, [
                    'domain_name' => ['key' => 'validation.duplicate_domain'],
                ]);
            }
        }

        $extras = array_values(array_map(
            static fn (string $item): string => $item === $current ? $next : $item,
            $extras,
        ));
        $hosts->saveExtras($extras);
        $previousUrl = $hosts->proxies()[$current] ?? '';
        if ($previousUrl !== $proxyUrl || $current !== $next) {
            $hosts->saveProxy($current, '');
            $hosts->saveProxy($next, $proxyUrl);
            self::reloadNginx();
        }
        DnsConfig::sync();
        if (!$hosts->coveredByWildcard($next)) {
            $hosts->request(true, $next, (string) ($request->json()['hosts_write_token'] ?? ''));
        }

        return Response::json([
            'key' => 'hosts:' . $next,
            'domain_name' => $next,
            'message_key' => 'hosts.domain_updated',
            'domains' => $hosts->listedDomains($servers, $hosts->status()),
            'hosts_status' => $hosts->status(),
            'pending_sync' => $hosts->pendingSync(),
            'manual' => $hosts->manualHint($hosts->desiredDomains($servers)),
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    /** Change or drop where a hosts-only domain forwards; the hosts file is untouched. */
    public function updateProxy(Request $request, array $params = []): Response
    {
        $hosts = new HostsSync();
        $domain = $hosts->normalizeDomain((string) ($params['domain'] ?? ''));
        if (!in_array($domain, $hosts->extras(), true)) {
            throw new HttpException('error.domain_missing', 404);
        }
        $proxyUrl = self::proxyUrl($request->json());
        $hosts->saveProxy($domain, $proxyUrl);
        self::reloadNginx();

        return Response::json([
            'domain_name' => $domain,
            'proxy_url' => $proxyUrl,
            'message_key' => $proxyUrl === '' ? 'domains.proxy_removed' : 'domains.proxy_saved',
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    public function destroy(Request $request, array $params = []): Response
    {
        $key = (string) ($params['key'] ?? '');
        $env = new EnvConfig();
        $hosts = new HostsSync();
        $existing = $env->all();
        $domain = $hosts->normalizeDomain((string) ($existing[$key]['DOMAIN_NAME'] ?? ''));
        $server = $env->clearDomain($key);
        // The domains page shows one row per name. A server domain that was also
        // stored as a hosts extra would stay on screen after DOMAIN_NAME is cleared.
        if ($domain !== '') {
            $hosts->removeExtra($domain);
        }
        DnsConfig::sync();

        if (!$hosts->coveredByWildcard($domain)) {
            $hosts->request(true, '', (string) ($request->json()['hosts_write_token'] ?? ''));
        }
        $servers = $env->allOrEmpty();

        return Response::json([
            'key' => $key,
            'server' => $server,
            'message_key' => 'hosts.domain_removed_keep_server',
            'domains' => $hosts->listedDomains($servers, $hosts->status()),
            'hosts_status' => $hosts->status(),
            'pending_sync' => $hosts->pendingSync(),
            'manual' => $hosts->manualHint($hosts->desiredDomains($servers)),
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    public function destroyExtra(Request $request, array $params = []): Response
    {
        $hosts = new HostsSync();
        $domain = $hosts->normalizeDomain((string) ($params['domain'] ?? ''));
        $extras = $hosts->extras();
        if (!in_array($domain, $extras, true)) {
            throw new HttpException('error.domain_missing', 404);
        }

        $extras = array_values(array_filter(
            $extras,
            static fn (string $item): bool => $item !== $domain,
        ));
        $hosts->saveExtras($extras);
        if (isset($hosts->proxies()[$domain])) {
            $hosts->saveProxy($domain, '');
            self::reloadNginx();
        }
        DnsConfig::sync();
        if (!$hosts->coveredByWildcard($domain)) {
            $hosts->request(true, '', (string) ($request->json()['hosts_write_token'] ?? ''));
        }

        $env = new EnvConfig();
        $servers = $env->allOrEmpty();

        return Response::json([
            'message_key' => 'hosts.domain_removed',
            'domains' => $hosts->listedDomains($servers, $hosts->status()),
            'hosts_status' => $hosts->status(),
            'pending_sync' => $hosts->pendingSync(),
            'manual' => $hosts->manualHint($hosts->desiredDomains($servers)),
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    /**
     * Put a domain back after the admin password prompt was cancelled.
     * Does not request another hosts write.
     */
    public function restore(Request $request, array $params = []): Response
    {
        $hosts = new HostsSync();
        $body = $request->json();
        $domain = $hosts->normalizeDomain((string) ($body['domain_name'] ?? ''));
        $error = $hosts->validateDomain($domain);
        if ($error !== null) {
            throw new HttpException('validation.failed', 422, ['domain_name' => $error]);
        }

        $key = (string) ($body['server_key'] ?? '');
        $env = new EnvConfig();
        if ($key !== '') {
            $env->assignDomain($key, $domain);
        } else {
            $hosts->ensureExtra($domain);
        }

        return Response::json([
            'domain_name' => $domain,
            'message_key' => 'hosts.domain_delete_cancelled',
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    /** @param array<string, mixed> $body */
    private static function proxyUrl(array $body): string
    {
        $url = HostsSync::normalizeProxyUrl((string) ($body['proxy_url'] ?? ''));
        if ($url === null) {
            throw new HttpException('validation.failed', 422, ['proxy_url' => ['key' => 'validation.proxy_url']]);
        }

        return $url;
    }

    /** Nginx renders the proxy on its next template pass; failing to queue it must not fail the save. */
    private static function reloadNginx(): void
    {
        try {
            (new NginxReload())->request();
        } catch (HttpException) {
        }
    }
}
