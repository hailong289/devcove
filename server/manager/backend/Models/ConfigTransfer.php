<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\Config;

/**
 * Moves the Manager setup to another machine as one JSON file: sites (env.json), access rules (access.json)
 * and Supervisor programs, crons included. Import only adds: existing sites and files are never overwritten.
 * Not included: source code, databases, uploaded SSL certificates (imported SSL sites get a local certificate).
 */
final class ConfigTransfer
{
    public const FORMAT = 'multi-php-config';
    public const VERSION = 1;
    private const MAX_SERVERS = 500;

    public function export(): array
    {
        $supervisor = [];
        $configs = new SupervisorConfigs();
        foreach (array_keys(SupervisorRuntime::targets()) as $service) {
            try {
                foreach ($configs->list($service) as $file) {
                    $supervisor[$service][$file['name']] = $configs->read($service, $file['name'])['content'];
                }
            } catch (HttpException) {
                // A version without a conf.d directory has nothing to export.
            }
        }

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'exported_at' => date(DATE_ATOM),
            'servers' => array_values((new EnvConfig())->allOrEmpty()),
            'access' => (new AccessConfig())->load(),
            'supervisor' => $supervisor,
        ];
    }

    /**
     * Adds the sites that do not exist yet (same name or domain = skipped) and validates each like the site form.
     *
     * @param array<string, mixed> $servers current env.json
     * @return array{servers: array<string, mixed>, added: list<array<string, mixed>>, skipped: list<array{name: string, reason: string}>}
     */
    public static function mergeServers(array $data, array $servers, EnvConfig $env, array $phpVersions): array
    {
        if (($data['format'] ?? '') !== self::FORMAT || !is_array($data['servers'] ?? null)) {
            throw new HttpException('transfer.invalid_file', 422);
        }
        if (count($data['servers']) > self::MAX_SERVERS) {
            throw new HttpException('transfer.invalid_file', 422);
        }
        $idByContainer = [];
        foreach ($phpVersions as $id => $config) {
            $idByContainer[(string) ($config['container'] ?? '')] = (string) $id;
        }
        $added = [];
        $skipped = [];
        foreach ($data['servers'] as $server) {
            if (!is_array($server)) {
                continue;
            }
            $name = (string) ($server['APP_NAME'] ?? '');
            // validate() reads the uppercase env.json keys except these four.
            $input = [
                'app_name' => $name,
                'domain_name' => (string) ($server['DOMAIN_NAME'] ?? ''),
                'server_path' => (string) ($server['SERVER_PATH'] ?? ''),
                'php_version' => $idByContainer[(string) ($server['CONTAINER_PHP_VERSION'] ?? '')] ?? '',
            ] + array_diff_key($server, array_flip(['SSL_MODE']));
            $validation = $env->validate($input, $servers, null);
            if ($validation['errors'] !== []) {
                $first = reset($validation['errors']);
                $skipped[] = ['name' => $name, 'reason' => (string) ($first['key'] ?? 'validation.failed')];
                continue;
            }
            $servers[$env->nextKey($servers)] = $validation['server'];
            $added[] = $validation['server'];
        }

        return ['servers' => $servers, 'added' => $added, 'skipped' => $skipped];
    }

    /**
     * @return array{added: list<string>, skipped: list<array{name: string, reason: string}>, supervisor: int}
     */
    public function import(array $data): array
    {
        $env = new EnvConfig();
        $merged = self::mergeServers($data, $env->allOrEmpty(), $env, PhpVersionCatalog::versions());
        if ($merged['added'] !== []) {
            $env->save($merged['servers']);
            $ssl = new SslCertificates(Config::projectPath());
            foreach ($merged['added'] as $server) {
                $ssl->persist([], $server, '', '');
            }
        }

        // Blocked IPs are merged (invalid ones dropped); the Apache limit is only taken when this machine has none.
        $access = is_array($data['access'] ?? null) ? $data['access'] : [];
        if ($access !== []) {
            $config = new AccessConfig();
            $current = $config->load();
            [$ips] = AccessConfig::normalizeIps(array_merge($current['blocked_ips'], (array) ($access['blocked_ips'] ?? [])));
            $config->save(
                array_slice($ips, 0, AccessConfig::MAX_IPS),
                $current['apache_rate_limit'] ?: (AccessConfig::normalizeRate($access['apache_rate_limit'] ?? 0) ?? 0),
            );
        }

        $written = 0;
        $configs = new SupervisorConfigs();
        $targets = SupervisorRuntime::targets();
        foreach (is_array($data['supervisor'] ?? null) ? $data['supervisor'] : [] as $service => $files) {
            if (!isset($targets[$service]) || !is_array($files)) {
                continue;
            }
            foreach ($files as $name => $content) {
                try {
                    $configs->write((string) $service, (string) $name, (string) $content, true);
                    $written++;
                } catch (HttpException) {
                    // Existing or invalid file: keep what this machine has.
                }
            }
        }

        return [
            'added' => array_map(static fn (array $server): string => (string) $server['APP_NAME'], $merged['added']),
            'skipped' => $merged['skipped'],
            'supervisor' => $written,
        ];
    }
}
