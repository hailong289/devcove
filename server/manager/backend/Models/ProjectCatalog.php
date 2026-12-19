<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\AtomicFile;
use Manager\Support\ComposeEnv;
use Manager\Support\Config;
use Manager\Support\DockerLiveState;
use Manager\Support\JsonFile;
use Manager\Support\LocalCertTrust;

/**
 * Inspect and safely delete source project directories under server/source/.
 *
 * Guarantees:
 * - Only direct child directories of server/source/ matching strict slug rules are exposed.
 * - Deletion requires explicit confirm_name === folder and stays strictly inside server/source/ without following symlinks.
 * - Linked sites, SSL certificates, DNS, and Supervisor worker configs can be removed cleanly in the same operation.
 */
final class ProjectCatalog
{
    private const FOLDER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';

    private const MAX_SIZE_WALK_FILES = 4000;

    private const MAX_SIZE_WALK_NS = 350_000_000; // 350ms fallback cap on Windows bind mounts

    private const SIZE_CACHE_TTL = 600; // 10 minutes

    private const DU_TIMEOUT_SECONDS = 8;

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

    public function sourceRoot(): string
    {
        return $this->projectPath . '/server/source';
    }

    /**
     * Host-facing source directory configured via SOURCE_DIR in .env (fallback: ./server/source).
     */
    public function displaySourceRoot(): string
    {
        $configured = ComposeEnv::get('SOURCE_DIR', $this->projectPath . '/.env');
        $raw = is_string($configured) ? trim($configured) : '';
        if ($raw === '') {
            return './server/source';
        }

        return rtrim($raw, '/\\') ?: $raw;
    }

    /**
     * List all project folders under server/source/ enriched with framework, size, linked sites, workspaces, and workers.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $root = $this->sourceRoot();
        if (!is_dir($root)) {
            return [];
        }

        $rootReal = realpath($root);
        if ($rootReal === false) {
            return [];
        }

        $servers = (new EnvConfig($this->envPath))->allOrEmpty();
        $sitesByFolder = $this->indexSitesByFolder($servers);
        $workspacesBySite = $this->indexWorkspacesBySite();
        $workersBySlug = $this->indexWorkersBySlug();
        $sizeCache = $this->readSizeCache();
        $now = time();

        $entries = @scandir($root);
        if (!is_array($entries)) {
            return [];
        }

        $displayRoot = $this->displaySourceRoot();
        $projects = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            if (preg_match(self::FOLDER_PATTERN, $entry) !== 1) {
                continue;
            }
            $abs = $root . '/' . $entry;
            if (is_link($abs) || !is_dir($abs)) {
                continue;
            }
            $real = realpath($abs);
            if ($real === false || !str_starts_with($real, $rootReal . DIRECTORY_SEPARATOR)) {
                continue;
            }

            $detected = SourceLogs::frameworkFromMarkers($real);
            $framework = ($detected['framework'] !== '' && $detected['framework'] !== 'plain') ? $detected['framework'] : 'php';
            $mtime = @filemtime($real);
            $mtimeInt = $mtime !== false ? $mtime : 0;

            $cached = is_array($sizeCache[$entry] ?? null) ? $sizeCache[$entry] : null;
            $sizeBytes = $cached !== null && isset($cached['bytes']) && is_int($cached['bytes']) ? $cached['bytes'] : null;
            $sizeEstimated = $cached !== null && !empty($cached['estimated']);
            $sizeFresh = $cached !== null
                && $sizeBytes !== null
                && (int) ($cached['mtime'] ?? -1) === $mtimeInt
                && ($now - (int) ($cached['computed_at'] ?? 0)) < self::SIZE_CACHE_TTL;

            $linkedSites = $sitesByFolder[$entry] ?? [];
            $workspaceNames = [];
            $workerMatches = [];
            $slugSet = [strtolower($entry) => true];
            foreach ($linkedSites as $site) {
                $siteKey = (string) ($site['key'] ?? '');
                foreach ($workspacesBySite[$siteKey] ?? [] as $wsName) {
                    $workspaceNames[$wsName] = true;
                }
                $appSlug = strtolower(trim((string) ($site['app_name'] ?? '')));
                if ($appSlug !== '') {
                    $slugSet[$appSlug] = true;
                }
            }
            foreach (array_keys($slugSet) as $slug) {
                foreach ($workersBySlug[$slug] ?? [] as $worker) {
                    $workerId = $worker['service'] . '/' . $worker['file'];
                    $workerMatches[$workerId] = $worker;
                }
            }

            $projects[] = [
                'folder' => $entry,
                'path' => $displayRoot . '/' . $entry,
                'framework' => $framework,
                'marker' => $detected['marker'],
                'has_env' => is_file($real . '/.env'),
                'has_git' => is_dir($real . '/.git'),
                'size_bytes' => $sizeBytes,
                'size_estimated' => $sizeEstimated,
                'size_stale' => !$sizeFresh,
                'updated_at' => $mtime !== false ? gmdate('Y-m-d\TH:i:s\Z', $mtime) : '',
                'sites' => $linkedSites,
                'workspaces' => array_keys($workspaceNames),
                'workers' => array_values($workerMatches),
                'orphan' => $linkedSites === [],
            ];
        }

        usort($projects, static function (array $a, array $b): int {
            $aLinked = empty($a['orphan']) ? 0 : 1;
            $bLinked = empty($b['orphan']) ? 0 : 1;
            if ($aLinked !== $bLinked) {
                return $aLinked <=> $bLinked;
            }

            return strcasecmp((string) $a['folder'], (string) $b['folder']);
        });

        return $projects;
    }

    /**
     * Compute (or serve from cache) disk usage for a single project folder.
     *
     * @return array{folder: string, size_bytes: int, size_estimated: bool, size_stale: bool}
     */
    public function measureSize(string $folder, bool $force = false): array
    {
        $folder = trim($folder);
        if (preg_match(self::FOLDER_PATTERN, $folder) !== 1) {
            throw new HttpException('projects.invalid_folder', 422);
        }

        $root = $this->sourceRoot();
        $rootReal = realpath($root);
        $abs = $root . '/' . $folder;
        if ($rootReal === false || is_link($abs) || !is_dir($abs)) {
            throw new HttpException('projects.not_found', 404);
        }
        $targetReal = realpath($abs);
        if ($targetReal === false || !str_starts_with($targetReal, $rootReal . DIRECTORY_SEPARATOR)) {
            throw new HttpException('projects.invalid_folder', 422);
        }

        $mtime = @filemtime($targetReal);
        $mtimeInt = $mtime !== false ? $mtime : 0;
        $now = time();

        if (!$force) {
            $cache = $this->readSizeCache();
            $cached = is_array($cache[$folder] ?? null) ? $cache[$folder] : null;
            if (
                $cached !== null
                && isset($cached['bytes'])
                && is_int($cached['bytes'])
                && (int) ($cached['mtime'] ?? -1) === $mtimeInt
                && ($now - (int) ($cached['computed_at'] ?? 0)) < self::SIZE_CACHE_TTL
            ) {
                return [
                    'folder' => $folder,
                    'size_bytes' => $cached['bytes'],
                    'size_estimated' => !empty($cached['estimated']),
                    'size_stale' => false,
                ];
            }
        }

        [$bytes, $estimated] = $this->measureDirectoryBytes($targetReal);
        $this->updateSizeCache($folder, [
            'bytes' => $bytes,
            'estimated' => $estimated,
            'mtime' => $mtimeInt,
            'computed_at' => time(),
        ]);

        return [
            'folder' => $folder,
            'size_bytes' => $bytes,
            'size_estimated' => $estimated,
            'size_stale' => false,
        ];
    }

    /**
     * Delete selected project resources (source directory, linked site configs, Supervisor workers).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function delete(string $folder, array $options, bool $reloadWeb = true): array
    {
        $folder = trim($folder);
        if (preg_match(self::FOLDER_PATTERN, $folder) !== 1) {
            throw new HttpException('projects.invalid_folder', 422);
        }

        $confirmName = trim((string) ($options['confirm_name'] ?? ''));
        if ($confirmName !== $folder) {
            throw new HttpException('projects.confirm_mismatch', 422);
        }

        $deleteFiles = !empty($options['delete_files']);
        $deleteSites = !empty($options['delete_sites']);
        $deleteWorkers = !empty($options['delete_workers']);
        if (!$deleteFiles && !$deleteSites && !$deleteWorkers) {
            throw new HttpException('projects.nothing_selected', 422);
        }

        $root = $this->sourceRoot();
        $rootReal = realpath($root);
        $abs = $root . '/' . $folder;
        if ($rootReal === false || is_link($abs) || !is_dir($abs)) {
            throw new HttpException('projects.not_found', 404);
        }
        $targetReal = realpath($abs);
        if ($targetReal === false || !str_starts_with($targetReal, $rootReal . DIRECTORY_SEPARATOR)) {
            throw new HttpException('projects.invalid_folder', 422);
        }

        $env = new EnvConfig($this->envPath);
        $servers = $env->allOrEmpty();
        $sitesByFolder = $this->indexSitesByFolder($servers);
        $linkedSites = $sitesByFolder[$folder] ?? [];

        $sitesRemoved = [];
        $workersRemoved = [];
        $filesDeleted = false;

        $slugSet = [strtolower($folder) => true];
        foreach ($linkedSites as $site) {
            $appSlug = strtolower(trim((string) ($site['app_name'] ?? '')));
            if ($appSlug !== '') {
                $slugSet[$appSlug] = true;
            }
        }

        if ($deleteSites && $linkedSites !== []) {
            $ssl = new SslCertificates($this->projectPath);
            $deletedApps = [];
            foreach ($linkedSites as $site) {
                $key = (string) ($site['key'] ?? '');
                if ($key === '' || !isset($servers[$key])) {
                    continue;
                }
                $serverCfg = $servers[$key];
                $appName = (string) ($serverCfg['APP_NAME'] ?? '');
                if ($appName !== '') {
                    if ($reloadWeb) {
                        try {
                            (new SiteTunnel())->stop($serverCfg);
                        } catch (\Throwable) {
                        }
                    }
                    $deletedApps[$appName] = true;
                }
                unset($servers[$key]);
                $sitesRemoved[] = (string) ($site['domain_name'] !== '' ? $site['domain_name'] : $key);
            }
            if ($sitesRemoved !== []) {
                $env->save($servers);
                if ($reloadWeb) {
                    DnsConfig::sync();
                    foreach (array_keys($deletedApps) as $appName) {
                        $ssl->deleteApp($appName);
                    }
                    if ($deletedApps !== []) {
                        LocalCertTrust::refresh();
                    }
                    try {
                        (new NginxReload($this->runtimePath))->request();
                        if (DockerLiveState::stateFor('apache_container') === 'running') {
                            (new ApacheConfig())->requestReload();
                        }
                    } catch (\Throwable) {
                    }
                }
            }
        }

        if ($deleteWorkers) {
            $workersBySlug = $this->indexWorkersBySlug();
            $sup = new SupervisorConfigs($this->projectPath);
            $seen = [];
            foreach (array_keys($slugSet) as $slug) {
                foreach ($workersBySlug[$slug] ?? [] as $worker) {
                    $workerId = $worker['service'] . '/' . $worker['file'];
                    if (isset($seen[$workerId])) {
                        continue;
                    }
                    $seen[$workerId] = true;
                    try {
                        $confDir = $sup->confDirAbsolute($worker['service']);
                        $confPath = $confDir . '/' . $worker['file'];
                        if (is_file($confPath) && @unlink($confPath)) {
                            $workersRemoved[] = $workerId;
                        }
                    } catch (\Throwable) {
                    }
                }
            }
        }

        if ($deleteFiles) {
            if (!$this->removeProjectDirectory($rootReal, $targetReal, $reloadWeb)) {
                throw new HttpException('projects.delete_files_failed', 500);
            }
            $this->updateSizeCache($folder, null);
            $filesDeleted = true;
        }

        return [
            'folder' => $folder,
            'files_deleted' => $filesDeleted,
            'sites_removed' => $sitesRemoved,
            'workers_removed' => $workersRemoved,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $servers
     * @return array<string, list<array<string, mixed>>>
     */
    private function indexSitesByFolder(array $servers): array
    {
        $map = [];
        $prefix = '/var/www/source/';
        foreach ($servers as $key => $server) {
            if (!is_array($server)) {
                continue;
            }
            $serverPath = (string) ($server['SERVER_PATH'] ?? '');
            $projDir = TerminalSession::projectDirFromServerPath($serverPath);
            if (!str_starts_with($projDir, $prefix)) {
                continue;
            }
            $rest = substr($projDir, strlen($prefix));
            $folder = explode('/', ltrim($rest, '/'), 2)[0] ?? '';
            if ($folder === '' || preg_match(self::FOLDER_PATTERN, $folder) !== 1) {
                continue;
            }
            $map[$folder] ??= [];
            $map[$folder][] = [
                'key' => (string) $key,
                'app_name' => (string) ($server['APP_NAME'] ?? ''),
                'domain_name' => (string) ($server['DOMAIN_NAME'] ?? ''),
                'ssl_enabled' => ($server['SSL_ENABLED'] ?? $server['ssl_enabled'] ?? false) === true,
                'php_container' => (string) ($server['CONTAINER_PHP_VERSION'] ?? ''),
                'web_server' => strtolower((string) ($server['WEB_SERVER'] ?? 'nginx')) === 'apache' ? 'apache' : 'nginx',
                'enabled' => ($server['ENABLED'] ?? true) !== false,
            ];
        }

        return $map;
    }

    /**
     * @return array<string, list<string>>
     */
    private function indexWorkspacesBySite(): array
    {
        $map = [];
        try {
            $store = new WorkspaceStore($this->runtimePath, $this->projectPath, $this->envPath);
            $raw = JsonFile::readObject($store->filePath());
            $list = is_array($raw['workspaces'] ?? null) ? $raw['workspaces'] : [];
            foreach ($list as $ws) {
                if (!is_array($ws)) {
                    continue;
                }
                $name = (string) ($ws['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                foreach (is_array($ws['sites'] ?? null) ? $ws['sites'] : [] as $siteKey) {
                    $sk = (string) $siteKey;
                    if ($sk !== '') {
                        $map[$sk] ??= [];
                        $map[$sk][] = $name;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $map;
    }

    /**
     * Fast worker scan: reads existing conf_dir directories directly without creating missing ones.
     *
     * @return array<string, list<array{service: string, file: string}>>
     */
    private function indexWorkersBySlug(): array
    {
        $map = [];
        try {
            foreach (SupervisorRuntime::targets($this->projectPath) as $service => $target) {
                $rel = (string) ($target['conf_dir'] ?? '');
                if ($rel === '' || str_contains($rel, '..')) {
                    continue;
                }
                $dir = $this->projectPath . '/' . $rel;
                if (!is_dir($dir)) {
                    continue;
                }
                foreach (glob($dir . '/*-worker.conf') ?: [] as $path) {
                    if (!is_file($path)) {
                        continue;
                    }
                    $file = basename($path);
                    $lower = strtolower($file);
                    if (str_contains($lower, '.example')) {
                        continue;
                    }
                    $slug = substr($lower, 0, -strlen('-worker.conf'));
                    if ($slug === '') {
                        continue;
                    }
                    $map[$slug] ??= [];
                    $map[$slug][] = ['service' => (string) $service, 'file' => $file];
                }
            }
        } catch (\Throwable) {
        }

        return $map;
    }

    private function sizeCachePath(): string
    {
        return $this->runtimePath . '/project-sizes.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function readSizeCache(): array
    {
        $decoded = JsonFile::readObject($this->sizeCachePath());

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed>|null $entry
     */
    private function updateSizeCache(string $folder, ?array $entry): void
    {
        if (!is_dir($this->runtimePath)) {
            @mkdir($this->runtimePath, 0775, true);
        }
        $lock = @fopen($this->runtimePath . '/project-sizes.lock', 'c+');
        try {
            if ($lock !== false) {
                @flock($lock, LOCK_EX);
            }
            $cache = $this->readSizeCache();
            if ($entry === null) {
                unset($cache[$folder]);
            } else {
                $cache[$folder] = $entry;
            }
            $json = json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($json)) {
                AtomicFile::write($this->sizeCachePath(), $json . "\n");
            }
        } catch (\Throwable) {
        } finally {
            if ($lock !== false) {
                @flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * Prefer native `du -sk` with timeout (C binary, ~5-10x faster than PHP recursive iterators on bind mounts).
     *
     * @return array{0: int, 1: bool} [bytes, estimated]
     */
    private function measureDirectoryBytes(string $dir): array
    {
        if (DIRECTORY_SEPARATOR === '/' && function_exists('exec')) {
            $output = [];
            $code = 1;
            $cmd = 'timeout ' . self::DU_TIMEOUT_SECONDS . ' du -sk -- ' . escapeshellarg($dir) . ' 2>/dev/null';
            @exec($cmd, $output, $code);
            if ($code === 0 && isset($output[0]) && preg_match('/^(\d+)\s+/', trim($output[0]), $m) === 1) {
                return [(int) $m[1] * 1024, false];
            }
        }

        return $this->directorySize($dir);
    }

    /**
     * @return array{0: int, 1: bool} [bytes, estimated]
     */
    private function directorySize(string $dir): array
    {
        $bytes = 0;
        $files = 0;
        $estimated = false;
        $deadline = hrtime(true) + self::MAX_SIZE_WALK_NS;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            foreach ($it as $fileInfo) {
                if (++$files > self::MAX_SIZE_WALK_FILES || (($files & 63) === 0 && hrtime(true) >= $deadline)) {
                    $estimated = true;
                    break;
                }
                if ($fileInfo instanceof \SplFileInfo && !$fileInfo->isLink() && $fileInfo->isFile()) {
                    $size = @$fileInfo->getSize();
                    if (is_int($size) && $size > 0) {
                        $bytes += $size;
                    }
                }
            }
        } catch (\Throwable) {
            $estimated = true;
        }

        return [$bytes, $estimated];
    }

    /**
     * Remove a project directory safely without blocking HTTP requests on huge bind-mounted trees (e.g. vendor/).
     *
     * On Unix/Docker runtime ($allowAsync = true), atomically renames the folder to a hidden sibling
     * `.devcove-trash-*` (O(1), < 5ms) and detaches `rm -rf` in the background. Falls back to synchronous
     * removal if rename fails (e.g. locked handle) or when $allowAsync is false (unit tests).
     */
    private function removeProjectDirectory(string $rootReal, string $targetReal, bool $allowAsync): bool
    {
        if (!file_exists($targetReal) && !is_link($targetReal)) {
            return true;
        }

        if ($allowAsync && DIRECTORY_SEPARATOR === '/' && function_exists('exec')) {
            $trashPath = $rootReal . '/.devcove-trash-' . bin2hex(random_bytes(6));
            if (@rename($targetReal, $trashPath)) {
                $cmd = 'nohup rm -rf -- ' . escapeshellarg($trashPath) . ' >/dev/null 2>&1 &';
                @exec($cmd);

                return true;
            }
            // Rename failed (for example, a file handle is locked on host): try fast native rm -rf.
            @exec('rm -rf -- ' . escapeshellarg($targetReal) . ' 2>/dev/null');
            if (!file_exists($targetReal) && !is_link($targetReal)) {
                return true;
            }
        }

        return $this->deleteDirectoryTree($targetReal);
    }

    private function deleteDirectoryTree(string $dir): bool
    {
        if (is_link($dir)) {
            return @unlink($dir) || !is_link($dir);
        }
        if (!is_dir($dir)) {
            return true;
        }

        $items = @scandir($dir);
        if (!is_array($items)) {
            return !is_dir($dir);
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path) || is_file($path)) {
                if (!@unlink($path)) {
                    @chmod($path, 0666);
                    if (!@unlink($path) && (file_exists($path) || is_link($path))) {
                        return false;
                    }
                }
            } elseif (is_dir($path)) {
                if (!$this->deleteDirectoryTree($path)) {
                    return false;
                }
            }
        }

        if (!@rmdir($dir)) {
            @chmod($dir, 0777);
            if (!@rmdir($dir) && is_dir($dir)) {
                return false;
            }
        }

        return true;
    }
}
