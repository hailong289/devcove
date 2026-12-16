<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\AtomicFile;
use Manager\Support\Config;
use Manager\Support\LocalCertTrust;

/**
 * Guided end-to-end project setup wizard extending Laravel, Symfony, and WordPress presets.
 *
 * Guarantees:
 * - Never overwrites an existing .env file or non-empty source directory.
 * - Produces a full plan preview (including network download notice) before applying.
 * - Tracks every created resource so partial failures can be resumed or cleaned up explicitly.
 */
final class ProjectWizard
{
    /** @var array<string, array<string, mixed>> */
    public const PRESETS = [
        'laravel' => [
            'id' => 'laravel',
            'label' => 'Laravel',
            'docroot_suffix' => 'public',
            'default_db' => 'mysql',
            'supports_worker' => true,
            'worker_command' => 'php artisan queue:work --sleep=3 --tries=3 --max-time=3600',
            'scaffold_command' => 'composer create-project --prefer-dist laravel/laravel .',
            'requires_network' => true,
        ],
        'symfony' => [
            'id' => 'symfony',
            'label' => 'Symfony',
            'docroot_suffix' => 'public',
            'default_db' => 'postgres',
            'supports_worker' => true,
            'worker_command' => 'php bin/console messenger:consume async --time-limit=3600',
            'scaffold_command' => 'composer create-project symfony/skeleton .',
            'requires_network' => true,
        ],
        'wordpress' => [
            'id' => 'wordpress',
            'label' => 'WordPress',
            'docroot_suffix' => '',
            'default_db' => 'mysql',
            'supports_worker' => false,
            'worker_command' => '',
            'scaffold_command' => 'curl -fsSL https://wordpress.org/latest.tar.gz | tar -xz --strip-components=1',
            'requires_network' => true,
        ],
    ];

    private readonly string $projectPath;

    private readonly string $runtimePath;

    private readonly string $envPath;

    public function __construct(
        ?string $projectPath = null,
        ?string $runtimePath = null,
        ?string $envPath = null,
    ) {
        $this->projectPath = rtrim($projectPath ?? Config::projectPath(), '/');
        $this->runtimePath = rtrim($runtimePath ?? Config::runtimePath(), '/');
        $this->envPath = $envPath ?? Config::envPath();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function presets(): array
    {
        return array_values(self::PRESETS);
    }

    /**
     * Validate wizard choices and return a preview plan without writing any files.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function plan(array $input): array
    {
        $spec = $this->normalizeSpec($input);
        $preset = self::PRESETS[$spec['preset']];
        $env = new EnvConfig($this->envPath);
        $existingServers = $env->allOrEmpty();

        $siteValidation = $env->validate([
            'app_name' => $spec['app_name'],
            'domain_name' => $spec['domain_name'],
            'server_path' => $spec['server_path'],
            'php_version' => $spec['php_service'],
            'ssl_enabled' => $spec['ssl_enabled'],
            'web_server' => $spec['web_server'],
        ], $existingServers, null);

        $dirExists = is_dir($spec['host_project_dir']);
        $dirNonEmpty = $dirExists && $this->isDirectoryNonEmpty($spec['host_project_dir']);
        $envFilePath = $spec['host_project_dir'] . '/.env';
        $envFileExists = is_file($envFilePath);

        $workerFilename = $spec['app_name'] . '-worker.conf';
        $workerExists = false;
        if ($spec['enable_worker'] && $spec['supervisor_service'] !== '') {
            try {
                $confDir = (new SupervisorConfigs($this->projectPath))->confDirAbsolute($spec['supervisor_service']);
                $workerExists = is_file($confDir . '/' . $workerFilename);
            } catch (HttpException) {
                $workerExists = false;
            }
        }

        $willScaffold = $spec['download_source'] && !$dirNonEmpty;
        $warnings = [];
        if ($dirNonEmpty && $spec['download_source']) {
            $warnings[] = 'wizard.warn_source_non_empty';
        }
        if ($envFileExists && $spec['create_env']) {
            $warnings[] = 'wizard.warn_env_exists';
        }
        if ($workerExists && $spec['enable_worker']) {
            $warnings[] = 'wizard.warn_worker_exists';
        }

        $steps = [
            [
                'id' => 'directory',
                'action' => $dirExists ? 'keep_existing' : 'create',
                'target' => $spec['host_project_rel'],
                'network' => false,
            ],
            [
                'id' => 'site',
                'action' => 'create',
                'target' => $spec['domain_name'],
                'network' => false,
            ],
        ];

        if ($spec['create_env']) {
            $steps[] = [
                'id' => 'env_file',
                'action' => $envFileExists ? 'skip_existing' : 'create',
                'target' => $spec['host_project_rel'] . '/.env',
                'network' => false,
            ];
        }

        if ($spec['enable_worker'] && $preset['supports_worker']) {
            $steps[] = [
                'id' => 'worker',
                'action' => $workerExists ? 'skip_existing' : 'create',
                'target' => $spec['supervisor_service'] . '/' . $workerFilename,
                'network' => false,
            ];
        }

        if ($willScaffold) {
            $steps[] = [
                'id' => 'scaffold',
                'action' => 'terminal_command',
                'target' => $preset['scaffold_command'],
                'network' => true,
            ];
        }

        return [
            'valid' => $siteValidation['errors'] === [],
            'errors' => $siteValidation['errors'],
            'spec' => $spec,
            'requires_network' => $willScaffold,
            'dir_exists' => $dirExists,
            'dir_non_empty' => $dirNonEmpty,
            'env_exists' => $envFileExists,
            'worker_exists' => $workerExists,
            'warnings' => $warnings,
            'steps' => $steps,
            'env_preview' => $spec['create_env'] ? $this->renderEnvPreview($spec) : '',
            'worker_preview' => ($spec['enable_worker'] && $preset['supports_worker'])
                ? $this->renderWorkerConfig($spec, $preset)
                : '',
            'scaffold_command' => $willScaffold ? $preset['scaffold_command'] : '',
        ];
    }

    /**
     * Execute the planned setup steps non-destructively and report created resources.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function apply(array $input, bool $reloadWeb = true): array
    {
        $plan = $this->plan($input);
        if (!$plan['valid']) {
            throw new HttpException('validation.failed', 422, $plan['errors']);
        }

        $spec = $plan['spec'];
        $preset = self::PRESETS[$spec['preset']];
        $steps = [];
        $created = [
            'site_key' => null,
            'created_dir' => null,
            'created_docroot' => null,
            'created_env_file' => null,
            'supervisor_service' => null,
            'supervisor_config' => null,
        ];
        $failed = false;

        // Step 1: Project directory (and docroot subdir if needed) — never overwrite existing files.
        try {
            if (!is_dir($spec['host_project_dir'])) {
                if (!mkdir($spec['host_project_dir'], 0775, true) && !is_dir($spec['host_project_dir'])) {
                    throw new \RuntimeException('Unable to create project directory.');
                }
                $created['created_dir'] = $spec['host_project_rel'];
                $steps[] = ['id' => 'directory', 'status' => 'ok', 'target' => $spec['host_project_rel'], 'detail' => ''];
            } else {
                $steps[] = ['id' => 'directory', 'status' => 'skipped', 'target' => $spec['host_project_rel'], 'detail' => 'already_exists'];
            }

            if ($preset['docroot_suffix'] !== '') {
                $docrootAbs = $spec['host_project_dir'] . '/' . $preset['docroot_suffix'];
                if (!is_dir($docrootAbs) && !$plan['requires_network']) {
                    if (@mkdir($docrootAbs, 0775, true)) {
                        $created['created_docroot'] = $spec['host_project_rel'] . '/' . $preset['docroot_suffix'];
                    }
                }
            }
        } catch (\Throwable $e) {
            $failed = true;
            $steps[] = ['id' => 'directory', 'status' => 'failed', 'target' => $spec['host_project_rel'], 'detail' => $e->getMessage()];
        }

        // Step 2: Register site in env.json + SSL + DNS + web server reload.
        if (!$failed) {
            try {
                $env = new EnvConfig($this->envPath);
                $servers = $env->allOrEmpty();
                $validation = $env->validate([
                    'app_name' => $spec['app_name'],
                    'domain_name' => $spec['domain_name'],
                    'server_path' => $spec['server_path'],
                    'php_version' => $spec['php_service'],
                    'ssl_enabled' => $spec['ssl_enabled'],
                    'web_server' => $spec['web_server'],
                ], $servers, null);
                if ($validation['errors'] !== []) {
                    throw new HttpException('validation.failed', 422, $validation['errors']);
                }
                if ($reloadWeb && !empty($validation['server']['SSL_ENABLED'])) {
                    (new SslCertificates($this->projectPath))->persist([], $validation['server'], '', '');
                    LocalCertTrust::refresh();
                }
                $key = $env->nextKey($servers);
                $servers[$key] = $validation['server'];
                $env->save($servers);
                $created['site_key'] = $key;
                if ($reloadWeb) {
                    DnsConfig::sync();
                    (new NginxReload($this->runtimePath))->request();
                }
                $steps[] = ['id' => 'site', 'status' => 'ok', 'target' => $spec['domain_name'], 'detail' => $key];
            } catch (\Throwable $e) {
                $failed = true;
                $steps[] = ['id' => 'site', 'status' => 'failed', 'target' => $spec['domain_name'], 'detail' => $e->getMessage()];
            }
        }

        // Step 3: Non-destructive .env creation (never overwrite existing .env).
        if (!$failed && $spec['create_env']) {
            $envFileAbs = $spec['host_project_dir'] . '/.env';
            $envFileRel = $spec['host_project_rel'] . '/.env';
            if (is_file($envFileAbs)) {
                $steps[] = ['id' => 'env_file', 'status' => 'skipped', 'target' => $envFileRel, 'detail' => 'already_exists'];
            } else {
                try {
                    $content = $this->renderEnvFile($spec);
                    if (!AtomicFile::write($envFileAbs, $content)) {
                        throw new \RuntimeException('Failed to write .env file.');
                    }
                    $created['created_env_file'] = $envFileRel;
                    $steps[] = ['id' => 'env_file', 'status' => 'ok', 'target' => $envFileRel, 'detail' => ''];
                } catch (\Throwable $e) {
                    $failed = true;
                    $steps[] = ['id' => 'env_file', 'status' => 'failed', 'target' => $envFileRel, 'detail' => $e->getMessage()];
                }
            }
        }

        // Step 4: Supervisor worker config (never overwrite existing conf).
        if (!$failed && $spec['enable_worker'] && $preset['supports_worker'] && $spec['supervisor_service'] !== '') {
            $workerFile = $spec['app_name'] . '-worker.conf';
            try {
                $sup = new SupervisorConfigs($this->projectPath);
                $confDir = $sup->confDirAbsolute($spec['supervisor_service']);
                if (is_file($confDir . '/' . $workerFile)) {
                    $steps[] = [
                        'id' => 'worker',
                        'status' => 'skipped',
                        'target' => $spec['supervisor_service'] . '/' . $workerFile,
                        'detail' => 'already_exists',
                    ];
                } else {
                    $sup->write($spec['supervisor_service'], $workerFile, $this->renderWorkerConfig($spec, $preset), true);
                    $created['supervisor_service'] = $spec['supervisor_service'];
                    $created['supervisor_config'] = $workerFile;
                    $steps[] = [
                        'id' => 'worker',
                        'status' => 'ok',
                        'target' => $spec['supervisor_service'] . '/' . $workerFile,
                        'detail' => '',
                    ];
                }
            } catch (\Throwable $e) {
                $failed = true;
                $steps[] = [
                    'id' => 'worker',
                    'status' => 'failed',
                    'target' => $spec['supervisor_service'] . '/' . $workerFile,
                    'detail' => $e->getMessage(),
                ];
            }
        }

        // Step 5: Report terminal scaffold command if requested (requires network & runs explicitly in site Terminal).
        if (!$failed && $plan['requires_network']) {
            $steps[] = [
                'id' => 'scaffold',
                'status' => 'pending_terminal',
                'target' => $plan['scaffold_command'],
                'detail' => 'network_required',
            ];
        }

        return [
            'status' => $failed ? 'failed' : 'success',
            'site_key' => $created['site_key'],
            'steps' => $steps,
            'created_resources' => $created,
            'scaffold_command' => $plan['scaffold_command'],
            'requires_network' => $plan['requires_network'],
        ];
    }

    /**
     * Explicit, confirmed cleanup of ONLY the resources created by this wizard run.
     * Never deletes pre-existing source folders or non-empty directories.
     *
     * @param array<string, mixed> $resources
     * @return array{cleaned: list<string>, skipped: list<string>}
     */
    public function cleanup(array $resources): array
    {
        $cleaned = [];
        $skipped = [];

        $siteKey = is_string($resources['site_key'] ?? null) ? trim($resources['site_key']) : '';
        if ($siteKey !== '' && preg_match('/^SERVER_NAME\d+$/', $siteKey) === 1) {
            $env = new EnvConfig($this->envPath);
            $servers = $env->allOrEmpty();
            if (isset($servers[$siteKey])) {
                unset($servers[$siteKey]);
                $env->save($servers);
                $cleaned[] = 'site:' . $siteKey;
            }
        }

        $supSvc = is_string($resources['supervisor_service'] ?? null) ? trim($resources['supervisor_service']) : '';
        $supConf = is_string($resources['supervisor_config'] ?? null) ? trim($resources['supervisor_config']) : '';
        if ($supSvc !== '' && $supConf !== '') {
            try {
                (new SupervisorConfigs($this->projectPath))->delete($supSvc, $supConf);
                $cleaned[] = 'worker:' . $supSvc . '/' . $supConf;
            } catch (HttpException) {
                $skipped[] = 'worker:' . $supSvc . '/' . $supConf;
            }
        }

        $envRel = is_string($resources['created_env_file'] ?? null) ? ltrim(str_replace('\\', '/', $resources['created_env_file']), '/') : '';
        if ($envRel !== '' && !str_contains($envRel, '..') && str_ends_with($envRel, '/.env') && str_starts_with($envRel, 'server/')) {
            $abs = $this->projectPath . '/' . $envRel;
            if (is_file($abs) && @unlink($abs)) {
                $cleaned[] = 'env:' . $envRel;
            }
        }

        $docrootRel = is_string($resources['created_docroot'] ?? null) ? ltrim(str_replace('\\', '/', $resources['created_docroot']), '/') : '';
        if ($docrootRel !== '' && !str_contains($docrootRel, '..') && str_starts_with($docrootRel, 'server/')) {
            $abs = $this->projectPath . '/' . $docrootRel;
            if (is_dir($abs) && !$this->isDirectoryNonEmpty($abs) && @rmdir($abs)) {
                $cleaned[] = 'dir:' . $docrootRel;
            }
        }

        $dirRel = is_string($resources['created_dir'] ?? null) ? ltrim(str_replace('\\', '/', $resources['created_dir']), '/') : '';
        if ($dirRel !== '' && !str_contains($dirRel, '..') && str_starts_with($dirRel, 'server/')) {
            $abs = $this->projectPath . '/' . $dirRel;
            if (is_dir($abs)) {
                if (!$this->isDirectoryNonEmpty($abs) && @rmdir($abs)) {
                    $cleaned[] = 'dir:' . $dirRel;
                } else {
                    $skipped[] = 'dir:' . $dirRel . ' (not empty)';
                }
            }
        }

        return ['cleaned' => $cleaned, 'skipped' => $skipped];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function normalizeSpec(array $input): array
    {
        $presetId = strtolower(trim((string) ($input['preset'] ?? 'laravel')));
        if (!isset(self::PRESETS[$presetId])) {
            throw new HttpException('wizard.invalid_preset', 422);
        }
        $preset = self::PRESETS[$presetId];

        $appName = preg_replace('/[^a-zA-Z0-9._-]/', '-', trim((string) ($input['app_name'] ?? ''))) ?? '';
        $appName = trim($appName, '-');
        if ($appName === '') {
            throw new HttpException('wizard.invalid_app_name', 422);
        }

        $domain = strtolower(trim((string) ($input['domain_name'] ?? ($appName . '.test'))));
        $folder = preg_replace('/[^a-zA-Z0-9._-]/', '-', trim((string) ($input['folder'] ?? $appName))) ?? '';
        $folder = trim($folder, '/.');
        if ($folder === '') {
            $folder = $appName;
        }

        $phpService = trim((string) ($input['php_service'] ?? ''));
        $versions = PhpVersionCatalog::versions($this->projectPath);
        if ($phpService === '' || !isset($versions[$phpService])) {
            $phpService = (string) (array_key_first($versions) ?? 'php-8.3');
        }

        $database = strtolower(trim((string) ($input['database'] ?? $preset['default_db'])));
        if (!in_array($database, ['none', 'mysql', 'postgres'], true)) {
            $database = $preset['default_db'];
        }
        $dbName = preg_replace('/[^a-zA-Z0-9_]/', '_', strtolower(trim((string) ($input['db_name'] ?? $appName)))) ?? 'app';
        $dbName = trim($dbName, '_') ?: 'app';

        $sourcePrefix = PhpVersionId::sourcePrefix($phpService);
        $hostSourceRel = 'server/' . PhpVersionId::sourceDirName($phpService);
        $hostProjectRel = $hostSourceRel . '/' . $folder;
        $hostProjectDir = $this->projectPath . '/' . $hostProjectRel;

        $containerProjectDir = rtrim($sourcePrefix, '/') . '/' . $folder;
        $serverPath = $preset['docroot_suffix'] !== ''
            ? $containerProjectDir . '/' . $preset['docroot_suffix']
            : $containerProjectDir;

        $webServer = strtolower(trim((string) ($input['web_server'] ?? 'nginx'))) === 'apache' ? 'apache' : 'nginx';
        $sslEnabled = (bool) ($input['ssl_enabled'] ?? true);
        $useRedis = (bool) ($input['use_redis'] ?? false);
        $createEnv = array_key_exists('create_env', $input) ? (bool) $input['create_env'] : true;
        $enableWorker = (bool) ($input['enable_worker'] ?? false) && (bool) $preset['supports_worker'];
        $downloadSource = (bool) ($input['download_source'] ?? false);
        $supervisorService = PhpVersionId::supervisorService($phpService);

        return [
            'preset' => $presetId,
            'app_name' => $appName,
            'domain_name' => $domain,
            'folder' => $folder,
            'php_service' => $phpService,
            'supervisor_service' => $supervisorService,
            'web_server' => $webServer,
            'ssl_enabled' => $sslEnabled,
            'database' => $database,
            'db_name' => $dbName,
            'use_redis' => $useRedis,
            'create_env' => $createEnv,
            'enable_worker' => $enableWorker,
            'download_source' => $downloadSource,
            'host_project_rel' => $hostProjectRel,
            'host_project_dir' => $hostProjectDir,
            'container_project_dir' => $containerProjectDir,
            'server_path' => $serverPath,
        ];
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function renderEnvPreview(array $spec): string
    {
        return $this->renderEnvFile($spec, true);
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function renderEnvFile(array $spec, bool $preview = false): string
    {
        $scheme = $spec['ssl_enabled'] ? 'https' : 'http';
        $appUrl = $scheme . '://' . $spec['domain_name'];
        $dbPass = $preview ? '<local-dev-password>' : '1';

        if ($spec['preset'] === 'symfony') {
            $lines = [
                'APP_ENV=dev',
                'APP_URL=' . $appUrl,
            ];
            if ($spec['database'] === 'mysql') {
                $lines[] = sprintf('DATABASE_URL="mysql://root:%s@mysql_container:3306/%s?serverVersion=8.0"', $dbPass, $spec['db_name']);
            } elseif ($spec['database'] === 'postgres') {
                $lines[] = sprintf('DATABASE_URL="postgresql://postgres:%s@postgres_container:5432/%s?serverVersion=16&charset=utf8"', $dbPass, $spec['db_name']);
            }
            if ($spec['use_redis']) {
                $lines[] = 'REDIS_URL=redis://redis_container:6379';
            }
            $lines[] = 'MAILER_DSN=smtp://mailpit_container:1025';

            return implode("\n", $lines) . "\n";
        }

        if ($spec['preset'] === 'wordpress') {
            $lines = [
                'WP_HOME=' . $appUrl,
                'WP_SITEURL=' . $appUrl,
                'DB_HOST=mysql_container',
                'DB_NAME=' . $spec['db_name'],
                'DB_USER=root',
                'DB_PASSWORD=' . $dbPass,
            ];
            if ($spec['use_redis']) {
                $lines[] = 'WP_REDIS_HOST=redis_container';
            }

            return implode("\n", $lines) . "\n";
        }

        // Laravel default
        $lines = [
            'APP_NAME="' . $spec['app_name'] . '"',
            'APP_ENV=local',
            'APP_DEBUG=true',
            'APP_URL=' . $appUrl,
        ];
        if ($spec['database'] === 'mysql') {
            $lines[] = 'DB_CONNECTION=mysql';
            $lines[] = 'DB_HOST=mysql_container';
            $lines[] = 'DB_PORT=3306';
            $lines[] = 'DB_DATABASE=' . $spec['db_name'];
            $lines[] = 'DB_USERNAME=root';
            $lines[] = 'DB_PASSWORD=' . $dbPass;
        } elseif ($spec['database'] === 'postgres') {
            $lines[] = 'DB_CONNECTION=pgsql';
            $lines[] = 'DB_HOST=postgres_container';
            $lines[] = 'DB_PORT=5432';
            $lines[] = 'DB_DATABASE=' . $spec['db_name'];
            $lines[] = 'DB_USERNAME=postgres';
            $lines[] = 'DB_PASSWORD=' . $dbPass;
        } else {
            $lines[] = 'DB_CONNECTION=sqlite';
        }

        if ($spec['use_redis']) {
            $lines[] = 'REDIS_HOST=redis_container';
            $lines[] = 'REDIS_PORT=6379';
            $lines[] = 'CACHE_STORE=redis';
            $lines[] = 'QUEUE_CONNECTION=redis';
        } elseif ($spec['enable_worker']) {
            $lines[] = 'QUEUE_CONNECTION=database';
        }

        $lines[] = 'MAIL_MAILER=smtp';
        $lines[] = 'MAIL_HOST=mailpit_container';
        $lines[] = 'MAIL_PORT=1025';

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $preset
     */
    private function renderWorkerConfig(array $spec, array $preset): string
    {
        $program = preg_replace('/[^a-zA-Z0-9_-]/', '-', $spec['app_name'] . '-worker') ?? 'worker';

        return implode("\n", [
            '[program:' . $program . ']',
            'directory=' . $spec['container_project_dir'],
            'command=' . $preset['worker_command'],
            'autostart=true',
            'autorestart=true',
            'numprocs=1',
            'redirect_stderr=true',
            'stdout_logfile=/var/log/supervisor/' . $program . '.log',
            'stdout_logfile_maxbytes=5MB',
            'stdout_logfile_backups=2',
            'stopwaitsecs=30',
        ]) . "\n";
    }

    private function isDirectoryNonEmpty(string $dir): bool
    {
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                return true;
            }
        }

        return false;
    }
}
