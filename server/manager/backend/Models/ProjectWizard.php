<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\AtomicFile;
use Manager\Support\Config;
use Manager\Support\DockerExec;
use Manager\Support\JsonFile;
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

        if ($spec['database'] === 'mysql' || $spec['database'] === 'postgres') {
            $steps[] = [
                'id' => 'database',
                'action' => 'create',
                'target' => $spec['database'] . ' / ' . $spec['db_name'],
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

        $scaffoldCommand = $willScaffold ? $this->renderScaffoldCommand($preset, $spec) : '';

        if ($willScaffold) {
            $steps[] = [
                'id' => 'scaffold',
                'action' => 'terminal_command',
                'target' => $scaffoldCommand,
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
            'scaffold_command' => $scaffoldCommand,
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

        // Step 3b: Create MySQL / PostgreSQL database when the DB container is running.
        if (!$failed && ($spec['database'] === 'mysql' || $spec['database'] === 'postgres')) {
            $steps[] = $this->ensureDatabase($spec, $reloadWeb);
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
     * Launch the preset's scaffold command detached inside the site's PHP container
     * and track its live output as a pollable background job.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function startScaffold(array $input): array
    {
        $siteKey = trim((string) ($input['site_key'] ?? ''));
        $presetId = strtolower(trim((string) ($input['preset'] ?? '')));
        $createEnv = !empty($input['create_env']);

        if (!isset(self::PRESETS[$presetId])) {
            throw new HttpException('wizard.invalid_preset', 422);
        }
        $preset = self::PRESETS[$presetId];

        $servers = (new EnvConfig($this->envPath))->allOrEmpty();
        $server = is_array($servers[$siteKey] ?? null) ? $servers[$siteKey] : null;
        if ($server === null) {
            throw new HttpException('wizard.scaffold_site_missing', 404);
        }

        $container = ltrim(trim((string) ($server['CONTAINER_PHP_VERSION'] ?? '')), '/');
        $serverPath = rtrim(trim((string) ($server['SERVER_PATH'] ?? '')), '/');
        if ($container === '' || $serverPath === '') {
            throw new HttpException('wizard.scaffold_php_not_running', 409);
        }

        $suffix = (string) ($preset['docroot_suffix'] ?? '');
        $projectDir = $serverPath;
        if ($suffix !== '' && str_ends_with($projectDir, '/' . $suffix)) {
            $projectDir = substr($projectDir, 0, -(strlen($suffix) + 1));
        }
        if ($projectDir === '') {
            throw new HttpException('wizard.scaffold_site_missing', 422);
        }

        $containerId = DockerExec::containerIdByName($container);
        $inspect = $containerId !== null ? DockerExec::inspectNamedContainer($container) : null;
        if ($containerId === null || !is_array($inspect) || empty($inspect['State']['Running'])) {
            throw new HttpException('wizard.scaffold_php_not_running', 409);
        }

        $scaffoldCmd = $this->renderScaffoldCommand($preset, ['create_env' => $createEnv]);
        if ($scaffoldCmd === '') {
            throw new HttpException('wizard.invalid_preset', 422);
        }

        $jobId = bin2hex(random_bytes(12));
        $logPath = '/tmp/devcove-scaffold-' . $jobId . '.log';
        $shellCmd = sprintf(
            'mkdir -p %s && cd %s && COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 TERM=dumb /bin/sh -c %s > %s 2>&1',
            escapeshellarg($projectDir),
            escapeshellarg($projectDir),
            escapeshellarg($scaffoldCmd),
            escapeshellarg($logPath),
        );

        $execId = DockerExec::startDetachedExec($containerId, ['/bin/sh', '-c', $shellCmd]);
        if ($execId === '') {
            throw new HttpException('wizard.scaffold_start_failed', 502);
        }

        $startedAt = gmdate('Y-m-d\TH:i:s\Z');
        $record = [
            'job_id' => $jobId,
            'site_key' => $siteKey,
            'preset' => $presetId,
            'container' => $container,
            'exec_id' => $execId,
            'log_path' => $logPath,
            'status' => 'running',
            'exit_code' => null,
            'log' => '',
            'started_at' => $startedAt,
            'finished_at' => null,
        ];
        $this->saveScaffoldJob($jobId, $record);

        return $this->publicScaffoldJob($record);
    }

    /**
     * Poll a running or finished scaffold job for its latest log output and exit status.
     *
     * @return array<string, mixed>
     */
    public function scaffoldStatus(string $jobId): array
    {
        if (preg_match('/^[a-f0-9]{24}$/', $jobId) !== 1) {
            throw new HttpException('wizard.scaffold_job_not_found', 404);
        }
        $record = $this->readScaffoldJob($jobId);
        if ($record === null) {
            throw new HttpException('wizard.scaffold_job_not_found', 404);
        }
        if (($record['status'] ?? '') !== 'running') {
            return $this->publicScaffoldJob($record);
        }

        $container = (string) ($record['container'] ?? '');
        $execId = (string) ($record['exec_id'] ?? '');
        $logPath = (string) ($record['log_path'] ?? '');
        $containerId = $container !== '' ? DockerExec::containerIdByName($container) : null;

        $log = (string) ($record['log'] ?? '');
        if ($containerId !== null && $logPath !== '') {
            try {
                $read = DockerExec::run(
                    $containerId,
                    ['/bin/sh', '-c', 'tail -c 65536 ' . escapeshellarg($logPath) . ' 2>/dev/null || true'],
                    '',
                    5,
                    65536,
                );
                $log = (string) ($read['stdout'] ?? '');
            } catch (\Throwable) {
                // Keep last captured log on transient read failure.
            }
        }

        $info = $execId !== '' ? DockerExec::inspectExec($execId) : null;
        $running = is_array($info) && !empty($info['Running']);
        $record['log'] = $log;

        if (!$running) {
            $exitCode = is_array($info) ? (int) ($info['ExitCode'] ?? 1) : 1;
            $record['status'] = $exitCode === 0 ? 'done' : 'failed';
            $record['exit_code'] = $exitCode;
            $record['finished_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $this->saveScaffoldJob($jobId, $record);
            if ($containerId !== null && $logPath !== '') {
                try {
                    DockerExec::run($containerId, ['/bin/sh', '-c', 'rm -f ' . escapeshellarg($logPath)], '', 3, 1024);
                } catch (\Throwable) {
                }
            }
        }

        return $this->publicScaffoldJob($record);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readScaffoldJob(string $jobId): ?array
    {
        $path = $this->runtimePath . '/wizard-jobs/' . $jobId . '.json';

        return JsonFile::readObject($path);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function saveScaffoldJob(string $jobId, array $record): void
    {
        $dir = $this->runtimePath . '/wizard-jobs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $encoded = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($encoded)) {
            AtomicFile::write($dir . '/' . $jobId . '.json', $encoded . "\n");
        }
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function publicScaffoldJob(array $record): array
    {
        return [
            'job_id' => (string) ($record['job_id'] ?? ''),
            'site_key' => (string) ($record['site_key'] ?? ''),
            'preset' => (string) ($record['preset'] ?? ''),
            'status' => (string) ($record['status'] ?? 'running'),
            'exit_code' => $record['exit_code'] ?? null,
            'log' => (string) ($record['log'] ?? ''),
            'started_at' => (string) ($record['started_at'] ?? ''),
            'finished_at' => $record['finished_at'] ?? null,
        ];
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
     * Wrap Composer create-project so a wizard-created .env does not trigger
     * "Project directory is not empty", restoring .env (and APP_KEY for Laravel) afterward.
     *
     * @param array<string, mixed> $preset
     * @param array<string, mixed> $spec
     */
    private function renderScaffoldCommand(array $preset, array $spec): string
    {
        $base = (string) ($preset['scaffold_command'] ?? '');
        if ($base === '' || empty($spec['create_env']) || !str_starts_with($base, 'composer create-project ')) {
            return $base;
        }

        $afterRestore = ($preset['id'] ?? '') === 'laravel'
            ? ' && php artisan key:generate --force && (php artisan migrate --force || true)'
            : '';

        return sprintf(
            'if [ -f .env ]; then mv .env /tmp/.devcove-env.$$ && (%s && mv -f /tmp/.devcove-env.$$ .env%s || { [ -f .env ] || mv /tmp/.devcove-env.$$ .env; exit 1; }); else %s; fi',
            $base,
            $afterRestore,
            $base,
        );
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

        // Laravel default — include APP_KEY so Laravel boots immediately and `php artisan key:generate` can replace it.
        $appKey = $preview ? '' : ('base64:' . base64_encode(random_bytes(32)));
        $lines = [
            'APP_NAME="' . $spec['app_name'] . '"',
            'APP_ENV=local',
            'APP_KEY=' . $appKey,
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

    /**
     * Create the configured MySQL or PostgreSQL database if its container is running.
     * Non-fatal when the DB container is not started yet so project setup still succeeds.
     *
     * @param array<string, mixed> $spec
     * @return array{id: string, status: string, target: string, detail: string}
     */
    private function ensureDatabase(array $spec, bool $allowDocker): array
    {
        $dbType = (string) ($spec['database'] ?? 'none');
        $dbName = (string) ($spec['db_name'] ?? '');
        $target = $dbType . ' / ' . $dbName;

        if (!$allowDocker) {
            return ['id' => 'database', 'status' => 'skipped', 'target' => $target, 'detail' => 'docker_skipped'];
        }
        if (preg_match('/^[a-zA-Z0-9_]+$/', $dbName) !== 1) {
            return ['id' => 'database', 'status' => 'skipped', 'target' => $target, 'detail' => 'invalid_name'];
        }

        $container = $dbType === 'postgres' ? 'postgres_container' : 'mysql_container';
        try {
            $containerId = DockerExec::containerIdByName($container);
            $inspect = $containerId !== null ? DockerExec::inspectNamedContainer($container) : null;
            if ($containerId === null || !is_array($inspect) || empty($inspect['State']['Running'])) {
                return ['id' => 'database', 'status' => 'skipped', 'target' => $target, 'detail' => 'database_not_running'];
            }

            $envList = is_array($inspect['Config']['Env'] ?? null) ? $inspect['Config']['Env'] : [];
            if ($dbType === 'postgres') {
                $pgUser = $this->containerEnvValue($envList, 'POSTGRES_USER') ?? 'postgres';
                $check = DockerExec::run(
                    $containerId,
                    ['psql', '-U', $pgUser, '-d', 'postgres', '-tAc', sprintf("SELECT 1 FROM pg_database WHERE datname='%s'", $dbName)],
                    '',
                    10,
                    1024,
                );
                if (trim((string) ($check['stdout'] ?? '')) === '1') {
                    return ['id' => 'database', 'status' => 'skipped', 'target' => $target, 'detail' => 'already_exists'];
                }
                $res = DockerExec::run(
                    $containerId,
                    ['psql', '-U', $pgUser, '-d', 'postgres', '-c', sprintf('CREATE DATABASE "%s";', $dbName)],
                    '',
                    10,
                    4096,
                );
            } else {
                $mysqlPass = $this->containerEnvValue($envList, 'MYSQL_ROOT_PASSWORD') ?? '1';
                $sql = sprintf(
                    'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
                    $dbName,
                );
                $cmd = $mysqlPass !== ''
                    ? 'MYSQL_PWD=' . escapeshellarg($mysqlPass) . ' mysql -uroot -e ' . escapeshellarg($sql)
                    : 'mysql -uroot -e ' . escapeshellarg($sql);
                $res = DockerExec::run($containerId, ['sh', '-c', $cmd], '', 10, 4096);
            }

            if ((int) ($res['exit_code'] ?? 1) === 0) {
                return ['id' => 'database', 'status' => 'ok', 'target' => $target, 'detail' => ''];
            }

            $err = trim((string) ($res['stderr'] ?? $res['stdout'] ?? 'create_failed'));

            return ['id' => 'database', 'status' => 'skipped', 'target' => $target, 'detail' => $err !== '' ? $err : 'create_failed'];
        } catch (\Throwable $e) {
            return ['id' => 'database', 'status' => 'skipped', 'target' => $target, 'detail' => $e->getMessage()];
        }
    }

    /**
     * @param list<mixed> $envList
     */
    private function containerEnvValue(array $envList, string $key): ?string
    {
        $prefix = $key . '=';
        foreach ($envList as $entry) {
            if (is_string($entry) && str_starts_with($entry, $prefix)) {
                return substr($entry, strlen($prefix));
            }
        }

        return null;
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
