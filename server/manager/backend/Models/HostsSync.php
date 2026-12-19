<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\AtomicFile;
use Manager\Support\Config;
use Manager\Support\JsonFile;

final class HostsSync
{
    private readonly string $runtimePath;

    public function __construct(?string $runtimePath = null)
    {
        $this->runtimePath = rtrim($runtimePath ?? Config::runtimePath(), '/');
    }

    public static function writeEnabled(): bool
    {
        return true;
    }

    public function status(): ?array
    {
        $file = $this->runtimePath . '/hosts.status.json';
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        return is_array($decoded) ? $decoded : null;
    }

    public function pendingSync(): bool
    {
        return is_file($this->runtimePath . '/hosts.sync');
    }

    /**
     * Return the latest status written by the optional helper on the host.
     *
     * @param array<string, array<string, mixed>> $servers
     * @return array<string, mixed>
     */
    public function refreshStatus(array $servers): array
    {
        $status = $this->status();

        return [
            'message_key' => $status === null
                ? 'hosts.controller_unavailable'
                : 'hosts.status_refreshed',
            'hosts_status' => $status,
            'pending_sync' => $this->pendingSync(),
            'domains' => $this->listedDomains($servers, $status),
        ];
    }

    /**
     * @return array<string, true> lowercase domain => true
     */
    public function parseHostsDomains(string $content): array
    {
        $present = [];
        foreach (preg_split("/\r\n|\n|\r/", $content) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            // Strip inline comments.
            if (($hash = strpos($trimmed, '#')) !== false) {
                $trimmed = trim(substr($trimmed, 0, $hash));
                if ($trimmed === '') {
                    continue;
                }
            }
            $parts = preg_split('/\s+/', $trimmed) ?: [];
            if (count($parts) < 2) {
                continue;
            }
            $ip = strtolower($parts[0]);
            if ($ip !== '127.0.0.1' && $ip !== '::1') {
                continue;
            }
            for ($i = 1, $n = count($parts); $i < $n; $i++) {
                $host = $this->normalizeDomain($parts[$i]);
                if ($host !== '' && $host !== 'localhost') {
                    $present[$host] = true;
                }
            }
        }

        return $present;
    }

    public static function normalizeWriteToken(string $token): string
    {
        $token = strtolower(trim($token));
        if ($token === '' || preg_match('/^[a-f0-9]{8,64}$/', $token) !== 1) {
            return '';
        }

        return $token;
    }

    public function request(bool $forceAdmin = false, string $focusDomain = '', string $writeToken = ''): void
    {
        if (!is_dir($this->runtimePath) && !mkdir($this->runtimePath, 0775, true) && !is_dir($this->runtimePath)) {
            throw new HttpException('error.runtime_directory', 500);
        }

        $token = self::normalizeWriteToken($writeToken);
        $payload = [
            'requested_at' => date(DATE_ATOM),
            'request_id' => $token !== '' ? $token : bin2hex(random_bytes(8)),
            'force_admin' => $forceAdmin,
        ];
        $focus = $this->normalizeDomain($focusDomain);
        if ($focus !== '') {
            $payload['focus_domain'] = $focus;
        }

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;

        if (file_put_contents($this->runtimePath . '/hosts.sync', $json, LOCK_EX) === false) {
            throw new HttpException('error.hosts_sync_request', 500);
        }
    }

    /**
     * @param list<string> $domains
     * @return array{hosts_path_windows: string, hosts_path_unix: string, lines: list<string>}
     */
    public function manualHint(array $domains): array
    {
        $normalized = [];
        foreach ($domains as $domain) {
            $value = $this->normalizeDomain((string) $domain);
            if ($value !== '') {
                $normalized[$value] = true;
            }
        }
        $list = array_keys($normalized);
        sort($list);

        return [
            'hosts_path_windows' => 'C:\\Windows\\System32\\drivers\\etc\\hosts',
            'hosts_path_unix' => '/etc/hosts',
            'lines' => array_map(static fn (string $domain): string => '127.0.0.1 ' . $domain, $list),
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $servers
     * @return list<string>
     */
    public function desiredDomains(array $servers): array
    {
        $set = [];
        foreach ($servers as $server) {
            $domain = $this->normalizeDomain((string) ($server['DOMAIN_NAME'] ?? ''));
            if ($domain !== '') {
                $set[$domain] = true;
            }
        }
        foreach ($this->extras() as $domain) {
            $set[$domain] = true;
        }
        $list = array_keys($set);
        sort($list);

        return $list;
    }

    /**
     * TLDs the host resolves through the dns container (scripts/hosts/wildcard_dns.sh writes the marker);
     * their domains need no hosts-file line.
     *
     * @return list<string>
     */
    public function wildcardTlds(): array
    {
        $marker = JsonFile::readObject($this->runtimePath . '/hosts.wildcard.json');
        $tlds = is_array($marker['tlds'] ?? null) ? $marker['tlds'] : [];

        return array_values(array_filter($tlds, static fn (mixed $tld): bool => is_string($tld) && $tld !== ''));
    }

    public function coveredByWildcard(string $domain): bool
    {
        $domain = $this->normalizeDomain($domain);

        return str_contains($domain, '.') && in_array(substr($domain, strrpos($domain, '.') + 1), $this->wildcardTlds(), true);
    }

    /** Hosts-only domains that nginx proxies to a URL (rendered by scripts/nginx/auto-add-template.sh). */
    public function proxyPath(): string
    {
        return $this->runtimePath . '/hosts.proxy.json';
    }

    /** @return array<string, string> domain => URL */
    public function proxies(): array
    {
        $proxies = [];
        foreach (JsonFile::readObject($this->proxyPath()) ?? [] as $domain => $url) {
            if (is_string($domain) && is_string($url) && EnvConfig::isProxyUrl($url)) {
                $proxies[strtolower($domain)] = $url;
            }
        }
        ksort($proxies);

        return $proxies;
    }

    /** Point $domain at $url; '' stops proxying it. */
    public function saveProxy(string $domain, string $url): void
    {
        $proxies = $this->proxies();
        unset($proxies[$domain]);
        if ($url !== '') {
            $proxies[$domain] = $url;
        }
        ksort($proxies);
        $json = json_encode((object) $proxies, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!AtomicFile::write($this->proxyPath(), $json . PHP_EOL)) {
            throw new HttpException('error.hosts_extra_write', 500);
        }
    }

    /** Lower-cased, trailing slash dropped; null when it is not a plain http(s)://host[:port]. */
    public static function normalizeProxyUrl(string $url): ?string
    {
        $url = strtolower(rtrim(trim($url), '/'));

        return $url === '' || EnvConfig::isProxyUrl($url) ? $url : null;
    }

    public function extraPath(): string
    {
        return $this->runtimePath . '/hosts.extra.json';
    }

    /**
     * @return list<string>
     */
    public function extras(): array
    {
        $file = $this->extraPath();
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        try {
            $decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($decoded)) {
            return [];
        }

        $domains = [];
        foreach ($decoded as $item) {
            $domain = strtolower(trim((string) $item));
            if ($domain !== '') {
                $domains[$domain] = true;
            }
        }
        $list = array_keys($domains);
        sort($list);

        return $list;
    }

    /**
     * @param list<string> $domains
     */
    public function saveExtras(array $domains): void
    {
        if (!is_dir($this->runtimePath) && !mkdir($this->runtimePath, 0775, true) && !is_dir($this->runtimePath)) {
            throw new HttpException('error.runtime_directory', 500);
        }

        $normalized = [];
        foreach ($domains as $item) {
            $domain = strtolower(trim((string) $item));
            if ($domain !== '') {
                $normalized[$domain] = true;
            }
        }
        $list = array_keys($normalized);
        sort($list);

        $json = json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        if (file_put_contents($this->extraPath(), $json, LOCK_EX) === false) {
            throw new HttpException('error.hosts_extra_write', 500);
        }
    }

    /**
     * Drop one hosts-only extra. No-op when it is not listed.
     */
    public function removeExtra(string $domain): void
    {
        $domain = $this->normalizeDomain($domain);
        if ($domain === '') {
            return;
        }

        $extras = $this->extras();
        $next = array_values(array_filter(
            $extras,
            static fn (string $item): bool => $item !== $domain,
        ));
        if (count($next) === count($extras)) {
            return;
        }

        $this->saveExtras($next);
    }

    /**
     * Put a hosts-only name back. No hosts-file write.
     */
    public function ensureExtra(string $domain): void
    {
        $domain = $this->normalizeDomain($domain);
        if ($domain === '') {
            return;
        }

        $extras = $this->extras();
        if (in_array($domain, $extras, true)) {
            return;
        }

        $extras[] = $domain;
        $this->saveExtras($extras);
    }

    public function normalizeDomain(string $domain): string
    {
        return strtolower(trim($domain));
    }

    public function validateDomain(string $domain): ?array
    {
        $domain = $this->normalizeDomain($domain);
        if ($domain === '' || !str_contains($domain, '.') || str_starts_with($domain, '.') || str_ends_with($domain, '.')) {
            return ['key' => 'validation.local_domain'];
        }
        if (filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return ['key' => 'validation.local_domain'];
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $servers
     * @return list<array{key: string, source: string, app_name: string, domain_name: string, hosts_state: string}>
     */
    public function listedDomains(array $servers, ?array $hostsStatus = null): array
    {
        $hostsStatus ??= $this->status();
        $states = is_array($hostsStatus['domains'] ?? null) ? $hostsStatus['domains'] : [];
        $hasStatus = $hostsStatus !== null;
        $wildcard = $this->wildcardTlds();
        $domains = [];
        $seen = [];

        foreach ($servers as $key => $server) {
            $domainName = $this->normalizeDomain((string) ($server['DOMAIN_NAME'] ?? ''));
            if ($domainName === '') {
                continue;
            }
            $seen[$domainName] = true;
            $domains[] = [
                'key' => (string) $key,
                'source' => 'server',
                'app_name' => (string) ($server['APP_NAME'] ?? ''),
                'domain_name' => $domainName,
                'hosts_state' => self::resolveHostsState($domainName, $states, $hasStatus, $wildcard),
            ];
        }

        $proxies = $this->proxies();
        foreach ($this->extras() as $domainName) {
            if (isset($seen[$domainName])) {
                continue;
            }
            $domains[] = [
                'proxy_url' => $proxies[$domainName] ?? '',
                'key' => 'hosts:' . $domainName,
                'source' => 'hosts',
                'app_name' => '',
                'domain_name' => $domainName,
                'hosts_state' => self::resolveHostsState($domainName, $states, $hasStatus, $wildcard),
            ];
        }

        return $domains;
    }

    /**
     * @param array<string, mixed> $states
     * @param list<string> $wildcardTlds
     */
    private static function resolveHostsState(string $domainName, array $states, bool $hasStatus, array $wildcardTlds = []): string
    {
        if (in_array(substr($domainName, (int) strrpos($domainName, '.') + 1), $wildcardTlds, true)) {
            return 'wildcard';
        }
        if (!$hasStatus) {
            return 'unknown';
        }

        return (($states[$domainName] ?? null) === 'synced') ? 'synced' : 'missing';
    }

    /**
     * @deprecated use listedDomains()
     * @param array<string, array<string, mixed>> $servers
     * @return list<array{key: string, app_name: string, domain_name: string, hosts_state: string}>
     */
    public static function domainsFromServers(array $servers, ?array $hostsStatus): array
    {
        return (new self())->listedDomains($servers, $hostsStatus);
    }
}
