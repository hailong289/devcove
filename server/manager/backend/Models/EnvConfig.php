<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\Config;
use Manager\Support\ConfigHistory;

final class EnvConfig
{
    private const MAX_REMOTES = 10;

    private readonly string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? Config::envPath();
    }

    public function all(): array
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            throw new HttpException('error.env_missing', 500);
        }

        $contents = file_get_contents($this->path);
        if ($contents === false) {
            throw new HttpException('error.env_read', 500);
        }

        try {
            $servers = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException('error.env_object', 500);
        }

        if (!is_array($servers)) {
            throw new HttpException('error.env_object', 500);
        }

        return $servers;
    }

    /**
     * Soft read for hosts-only flows: missing/unreadable env → empty servers.
     * Corrupt/non-object content still raises like all().
     *
     * @return array<string, array<string, mixed>>
     */
    public function allOrEmpty(): array
    {
        if (!is_file($this->path) || !is_readable($this->path)) {
            return [];
        }

        return $this->all();
    }

    public function save(array $servers): void
    {
        uksort($servers, static function (string $left, string $right): int {
            return self::keyNumber($left) <=> self::keyNumber($right);
        });

        $json = json_encode(
            $servers,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ) . PHP_EOL;

        $previous = is_file($this->path) && is_readable($this->path)
            ? (string) @file_get_contents($this->path)
            : null;

        $handle = fopen($this->path, 'c+');
        if ($handle === false) {
            throw new HttpException('error.env_open', 500);
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new HttpException('error.env_lock', 500);
            }
            if (!ftruncate($handle, 0) || rewind($handle) === false) {
                throw new HttpException('error.env_prepare', 500);
            }
            if (fwrite($handle, $json) !== strlen($json)) {
                throw new HttpException('error.env_write', 500);
            }
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        if ($previous !== null && $this->path === Config::envPath()) {
            ConfigHistory::snapshotSafe('sites', 'env.json', $previous, $json, 'save');
        }
    }

    /**
     * Drop DOMAIN_NAME only. The server key, app, path, PHP, and SSL stay.
     *
     * @return array<string, mixed>
     */
    public function clearDomain(string $key): array
    {
        $servers = $this->all();
        if (!isset($servers[$key]) || !is_array($servers[$key])) {
            throw new HttpException('error.server_missing', 404);
        }

        $domain = strtolower(trim((string) ($servers[$key]['DOMAIN_NAME'] ?? '')));
        if ($domain === '') {
            throw new HttpException('error.domain_missing', 404);
        }

        $servers[$key]['DOMAIN_NAME'] = '';
        $this->save($servers);

        return $servers[$key];
    }

    /**
     * Put DOMAIN_NAME back after a cancelled hosts write. Does not touch hosts.
     *
     * @return array<string, mixed>
     */
    public function assignDomain(string $key, string $domain): array
    {
        $servers = $this->all();
        if (!isset($servers[$key]) || !is_array($servers[$key])) {
            throw new HttpException('error.server_missing', 404);
        }

        $domain = strtolower(trim($domain));
        $current = strtolower(trim((string) ($servers[$key]['DOMAIN_NAME'] ?? '')));
        if ($current !== '' && $current !== $domain) {
            return $servers[$key];
        }

        $servers[$key]['DOMAIN_NAME'] = $domain;
        $this->save($servers);

        return $servers[$key];
    }

    public function nextKey(array $servers): string
    {
        $highest = 0;
        foreach (array_keys($servers) as $key) {
            if (preg_match('/^SERVER_NAME(\d+)$/', (string) $key, $matches)) {
                $highest = max($highest, (int) $matches[1]);
            }
        }

        return 'SERVER_NAME' . ($highest + 1);
    }

    public function validate(array $input, array $servers, ?string $currentKey = null): array
    {
        $versions = PhpVersionCatalog::versions();
        $appName = trim((string) ($input['app_name'] ?? ''));
        $domainName = strtolower(trim((string) ($input['domain_name'] ?? '')));
        $serverPath = rtrim(trim((string) ($input['server_path'] ?? '')), '/');
        $phpVersion = (string) ($input['php_version'] ?? '');
        $enabled = self::normalizeEnabled($input['enabled'] ?? $input['ENABLED'] ?? true);
        $previous = $currentKey !== null ? ($servers[$currentKey] ?? []) : [];
        $sslEnabledInput = $input['ssl_enabled'] ?? $input['SSL_ENABLED'] ?? null;
        if ($sslEnabledInput === null && $previous !== []) {
            $sslEnabled = SslCertificates::isEnabled($previous);
        } else {
            $sslEnabled = self::normalizeEnabled($sslEnabledInput ?? false);
        }
        $certificatePem = trim((string) ($input['ssl_certificate'] ?? ''));
        $privateKeyPem = trim((string) ($input['ssl_private_key'] ?? ''));
        $errors = [];

        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/', $appName)) {
            $errors['app_name'] = ['key' => 'validation.app_name'];
        }

        if ($domainName === '' || filter_var($domainName, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            $errors['domain_name'] = ['key' => 'validation.domain'];
        }

        if (!isset($versions[$phpVersion])) {
            $errors['php_version'] = ['key' => 'validation.php_version'];
        } else {
            $prefix = $versions[$phpVersion]['source_prefix'];
            if (
                ($serverPath !== $prefix && !str_starts_with($serverPath, $prefix . '/'))
                || str_contains($serverPath, '..')
                || !preg_match('#^/var/www/[a-zA-Z0-9._/-]+$#', $serverPath)
                || preg_match('/[\x00-\x1F\x7F]/', $serverPath)
            ) {
                $errors['server_path'] = [
                    'key' => 'validation.safe_path',
                    'parameters' => ['prefix' => $prefix],
                ];
            }
        }

        foreach ($servers as $key => $server) {
            if ($key === $currentKey) {
                continue;
            }
            if (strcasecmp((string) ($server['APP_NAME'] ?? ''), $appName) === 0) {
                $errors['app_name'] = ['key' => 'validation.duplicate_app'];
            }
            if (strcasecmp((string) ($server['DOMAIN_NAME'] ?? ''), $domainName) === 0) {
                $errors['domain_name'] = ['key' => 'validation.duplicate_domain'];
            }
        }

        $hasCert = $certificatePem !== '';
        $hasKey = $privateKeyPem !== '';
        if ($sslEnabled && ($hasCert xor $hasKey)) {
            $errors[$hasCert ? 'ssl_private_key' : 'ssl_certificate'] = [
                'key' => $hasCert ? 'validation.ssl_private_key' : 'validation.ssl_certificate',
            ];
        }

        $sslMode = null;
        if ($sslEnabled) {
            if ($hasCert && $hasKey) {
                $sslMode = SslCertificates::MODE_UPLOADED;
            } elseif ($previous !== [] && SslCertificates::mode($previous) === SslCertificates::MODE_UPLOADED) {
                $sslMode = SslCertificates::MODE_UPLOADED;
            } else {
                $sslMode = SslCertificates::MODE_GENERATED;
            }
        }

        $frameworkProvided = array_key_exists('framework', $input) || array_key_exists('FRAMEWORK', $input);
        if ($frameworkProvided) {
            $framework = strtolower(trim((string) ($input['framework'] ?? $input['FRAMEWORK'] ?? '')));
        } else {
            $framework = (string) ($previous['FRAMEWORK'] ?? '');
        }
        if ($framework !== '' && !SourceLogs::isFramework($framework)) {
            $errors['framework'] = ['key' => 'validation.framework'];
        }

        $logPathProvided = array_key_exists('log_path', $input) || array_key_exists('LOG_PATH', $input);
        if ($logPathProvided) {
            $rawLogPath = (string) ($input['log_path'] ?? $input['LOG_PATH'] ?? '');
        } else {
            $rawLogPath = (string) ($previous['LOG_PATH'] ?? '');
        }
        // nginx or apache (apache_container, its own ports). Omitted input keeps the previous value.
        $webServerProvided = array_key_exists('web_server', $input) || array_key_exists('WEB_SERVER', $input);
        $webServer = strtolower(trim((string) ($webServerProvided
            ? ($input['web_server'] ?? $input['WEB_SERVER'] ?? '')
            : ($previous['WEB_SERVER'] ?? ''))));
        if ($webServer === '') {
            $webServer = 'nginx';
        }
        if (!in_array($webServer, ['nginx', 'apache'], true)) {
            $errors['web_server'] = ['key' => 'validation.web_server'];
        }

        // Env file of a shared source (.env.<name>), loaded by scripts/php/env-prepend.php. Omitted input keeps the previous value.
        $envFile = trim((string) (array_key_exists('env_file', $input) || array_key_exists('ENV_FILE', $input)
            ? ($input['env_file'] ?? $input['ENV_FILE'] ?? '')
            : ($previous['ENV_FILE'] ?? '')));
        if ($envFile !== '' && !SiteTools::isEnvName($envFile)) {
            $errors['env_file'] = ['key' => 'validation.env_file'];
            $envFile = '';
        } elseif ($envFile !== '' && $envFile !== '.env' && TerminalSession::projectDirFromServerPath($serverPath) === '') {
            // nginx/apache/prepend only handle sources under /var/www/source.
            $errors['env_file'] = ['key' => 'validation.env_file_outside_source'];
            $envFile = '';
        }

        // Request limit (Nginx only; Apache uses access.json) and blocked IPs. Omitted input keeps the previous value.
        $rateLimit = AccessConfig::normalizeRate(array_key_exists('rate_limit', $input) || array_key_exists('RATE_LIMIT', $input)
            ? ($input['rate_limit'] ?? $input['RATE_LIMIT'] ?? 0)
            : ($previous['RATE_LIMIT'] ?? 0));
        if ($rateLimit === null) {
            $errors['rate_limit'] = ['key' => 'validation.rate_limit', 'parameters' => ['max' => AccessConfig::MAX_RATE]];
            $rateLimit = 0;
        }
        [$blockedIps, $invalidIps] = AccessConfig::normalizeIps(array_key_exists('blocked_ips', $input) || array_key_exists('BLOCKED_IPS', $input)
            ? ($input['blocked_ips'] ?? $input['BLOCKED_IPS'] ?? [])
            : ($previous['BLOCKED_IPS'] ?? []));
        if ($invalidIps !== []) {
            $errors['blocked_ips'] = ['key' => 'validation.blocked_ips', 'parameters' => ['ips' => implode(', ', array_slice($invalidIps, 0, 5))]];
        } elseif (count($blockedIps) > AccessConfig::MAX_IPS) {
            $errors['blocked_ips'] = ['key' => 'validation.blocked_ips_too_many', 'parameters' => ['max' => AccessConfig::MAX_IPS]];
        }

        $logPath = SourceLogs::normalizeRelative($rawLogPath);
        if ($logPath === null) {
            $errors['log_path'] = ['key' => 'validation.log_path'];
            $logPath = '';
        }

        // Proxy the whole site to a remote server (dev, staging, ...) instead of local PHP (auto-add-template.sh).
        // REMOTES is {name: url}; names are user-defined. Omitted input keeps the previous values.
        $remotes = [];
        $remotesProvided = array_key_exists('remotes', $input) || array_key_exists('REMOTES', $input);
        $rawRemotes = $remotesProvided ? ($input['remotes'] ?? $input['REMOTES'] ?? []) : ($previous['REMOTES'] ?? []);
        if (!is_array($rawRemotes) || count($rawRemotes) > self::MAX_REMOTES) {
            $errors['remotes'] = ['key' => 'validation.remotes_count', 'parameters' => ['max' => self::MAX_REMOTES]];
            $rawRemotes = [];
        }
        foreach ($rawRemotes as $name => $url) {
            // Accept both [{name, url}] (form) and {name: url} (env.json).
            if (is_array($url)) {
                $name = $url['name'] ?? '';
                $url = $url['url'] ?? '';
            }
            $name = strtolower(trim((string) $name));
            $url = strtolower(rtrim(trim((string) $url), '/'));
            if ($name === '' && $url === '') {
                continue;
            }
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,19}$/', $name) !== 1 || $name === 'local') {
                $errors['remotes'] = ['key' => 'validation.remote_name', 'parameters' => ['name' => $name]];
                continue;
            }
            if (isset($remotes[$name])) {
                $errors['remotes'] = ['key' => 'validation.remote_duplicate', 'parameters' => ['name' => $name]];
                continue;
            }
            if (!self::isProxyUrl($url)) {
                $errors['remotes'] = ['key' => 'validation.remote_url', 'parameters' => ['name' => $name]];
                continue;
            }
            $remotes[$name] = $url;
        }
        $target = array_key_exists('target', $input) || array_key_exists('TARGET', $input)
            ? strtolower(trim((string) ($input['target'] ?? $input['TARGET'] ?? '')))
            : (string) ($previous['TARGET'] ?? '');
        if ($target === 'local') {
            $target = '';
        }
        if ($target !== '' && !isset($remotes[$target])) {
            // The active environment was removed or renamed: fall back to local rather than fail the save.
            $target = '';
        }

        $server = [
            'APP_NAME' => $appName,
            'DOMAIN_NAME' => $domainName,
            'SERVER_PATH' => $serverPath,
            'CONTAINER_PHP_VERSION' => $versions[$phpVersion]['container'] ?? '',
            'ENABLED' => $enabled,
            'SSL_ENABLED' => $sslEnabled,
        ];
        if ($sslMode !== null) {
            $server['SSL_MODE'] = $sslMode;
        }
        if ($framework !== '' && !isset($errors['framework'])) {
            $server['FRAMEWORK'] = $framework;
        }
        if ($logPath !== '' && !isset($errors['log_path'])) {
            $server['LOG_PATH'] = $logPath;
        }
        if ($remotes !== [] && !isset($errors['remotes'])) {
            $server['REMOTES'] = $remotes;
        }
        if ($target !== '') {
            $server['TARGET'] = $target;
        }
        if ($webServer === 'apache') {
            $server['WEB_SERVER'] = 'apache';
        }
        if ($envFile !== '' && $envFile !== '.env') {
            $server['ENV_FILE'] = $envFile;
        }
        if ($rateLimit > 0) {
            $server['RATE_LIMIT'] = $rateLimit;
        }
        if ($blockedIps !== [] && !isset($errors['blocked_ips'])) {
            $server['BLOCKED_IPS'] = $blockedIps;
        }

        return [
            'errors' => $errors,
            'server' => $server,
            'php_version' => $phpVersion,
            'ssl_certificate' => $certificatePem,
            'ssl_private_key' => $privateKeyPem,
        ];
    }

    /** Container path of the site's ENV_FILE; '' when it uses the default `.env`. */
    /** Scheme + host[:port] only: written verbatim into nginx, and proxy_pass with a variable keeps the request URI. */
    public static function isProxyUrl(string $url): bool
    {
        return preg_match('#^https?://[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?$#', $url) === 1;
    }

    public static function envFilePath(array $server): string
    {
        $name = (string) ($server['ENV_FILE'] ?? '');
        $dir = TerminalSession::projectDirFromServerPath((string) ($server['SERVER_PATH'] ?? ''));
        if ($name === '' || $name === '.env' || !SiteTools::isEnvName($name) || $dir === '') {
            return '';
        }

        return $dir . '/' . $name;
    }

    public static function isEnabled(array $server): bool
    {
        return self::normalizeEnabled($server['ENABLED'] ?? true);
    }

    public function requiredProfiles(array $servers): array
    {
        $profiles = [];
        foreach ($servers as $server) {
            if (!self::isEnabled($server)) {
                continue;
            }
            $version = PhpVersionCatalog::versionFromContainer((string) ($server['CONTAINER_PHP_VERSION'] ?? ''));
            $profile = PhpVersionCatalog::versions()[$version]['profile'] ?? null;
            if ($profile !== null) {
                $profiles[$profile] = true;
            }
            if (($server['WEB_SERVER'] ?? '') === 'apache') {
                $profiles['apache'] = true;
            }
        }
        $result = array_keys($profiles);
        sort($result);
        return $result;
    }

    public function applyCommand(array $servers): string
    {
        $profiles = $this->requiredProfiles($servers);
        $profiles[] = 'nginx';
        $profiles = array_values(array_unique($profiles));
        sort($profiles);
        $profileFlags = implode(' ', array_map(
            static fn (string $profile): string => '--profile ' . $profile,
            $profiles
        ));

        return 'docker compose' . ($profileFlags !== '' ? ' ' . $profileFlags : '') . ' up -d' . "\n"
            . 'docker compose restart nginx';
    }

    private static function normalizeEnabled(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
        }

        return (bool) filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private static function keyNumber(string $key): int
    {
        return preg_match('/^SERVER_NAME(\d+)$/', $key, $matches) ? (int) $matches[1] : PHP_INT_MAX;
    }
}
