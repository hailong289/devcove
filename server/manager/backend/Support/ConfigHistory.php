<?php

declare(strict_types=1);

namespace Manager\Support;

use Manager\Http\HttpException;
use Manager\Models\ApacheConfig;
use Manager\Models\ComposeFileParser;
use Manager\Models\EnvConfig;
use Manager\Models\InfraCompose;
use Manager\Models\NginxTemplates;
use Manager\Models\PhpIniEditor;

/**
 * Automatic pre-save versioning, external-edit detection, diffing, and validated rollback
 * for Manager-managed config files: env.json, php.ini, compose/*.yml, Nginx templates, Apache vhosts.
 *
 * Never snapshots .env files, SSL private keys, or Docker connection credentials.
 * Previews/diffs returned via API mask secret patterns with ActivitySanitizer while rollback
 * restores the validated snapshot cleanly.
 */
final class ConfigHistory
{
    public const MAX_REVISIONS_PER_TARGET = 30;

    public const MAX_TOTAL_BYTES = 4194304; // 4 MiB

    public const KINDS = ['sites', 'php_ini', 'compose', 'nginx', 'apache'];

    private static bool $suppressAutoSnapshot = false;

    private readonly string $runtimePath;

    private readonly string $projectPath;

    private readonly string $envPath;

    public function __construct(
        ?string $runtimePath = null,
        ?string $projectPath = null,
        ?string $envPath = null,
    ) {
        $this->runtimePath = rtrim($runtimePath ?? Config::runtimePath(), '/');
        $this->projectPath = rtrim($projectPath ?? Config::projectPath(), '/');
        $this->envPath = $envPath ?? Config::envPath();
    }

    public function historyDir(): string
    {
        return $this->runtimePath . '/config-history';
    }

    /**
     * Build a stable target identifier for a config file.
     */
    public static function targetId(string $kind, string $relativePath): string
    {
        $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');

        return $kind . ':' . $relativePath;
    }

    /**
     * Record a snapshot of the file's content BEFORE saving new content.
     * Deduplicates consecutive identical hashes.
     *
     * @return array<string, mixed>|null
     */
    public function snapshotBeforeSave(
        string $kind,
        string $relativePath,
        string $beforeContent,
        string $afterContent,
        string $reason = 'save',
    ): ?array {
        if (!in_array($kind, self::KINDS, true)) {
            return null;
        }
        $relativePath = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            return null;
        }

        $beforeHash = hash('sha256', $beforeContent);
        $afterHash = hash('sha256', $afterContent);
        if ($beforeHash === $afterHash) {
            return null;
        }

        $targetId = self::targetId($kind, $relativePath);

        return $this->withLock(function () use ($targetId, $kind, $relativePath, $beforeContent, $beforeHash, $afterHash, $reason): array {
            $store = $this->readTargetStore($targetId);
            $store['target_id'] = $targetId;
            $store['kind'] = $kind;
            $store['relative_path'] = $relativePath;
            $store['last_known_hash'] = $afterHash;
            $store['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');

            $revisions = is_array($store['revisions'] ?? null) ? $store['revisions'] : [];
            $latest = $revisions[0] ?? null;
            if (!is_array($latest) || ($latest['hash'] ?? '') !== $beforeHash) {
                $revision = [
                    'id' => bin2hex(random_bytes(8)),
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    'reason' => ActivitySanitizer::sanitizeTarget($reason),
                    'hash' => $beforeHash,
                    'size' => strlen($beforeContent),
                    'content' => $beforeContent,
                ];
                array_unshift($revisions, $revision);
            } else {
                $revision = $latest;
            }

            if (count($revisions) > self::MAX_REVISIONS_PER_TARGET) {
                $revisions = array_slice($revisions, 0, self::MAX_REVISIONS_PER_TARGET);
            }
            $store['revisions'] = $revisions;
            $this->writeTargetStore($targetId, $store);
            $this->enforceGlobalStorageCap();

            return [
                'id' => $revision['id'],
                'created_at' => $revision['created_at'],
                'reason' => $revision['reason'],
                'hash' => $revision['hash'],
                'size' => $revision['size'],
            ];
        });
    }

    /**
     * Best-effort wrapper so config saves never fail if history directory is unavailable.
     */
    public static function snapshotSafe(
        string $kind,
        string $relativePath,
        string $beforeContent,
        string $afterContent,
        string $reason = 'save',
        ?string $runtimePath = null,
        ?string $projectPath = null,
        ?string $envPath = null,
    ): void {
        if (self::$suppressAutoSnapshot) {
            return;
        }
        try {
            (new self($runtimePath, $projectPath, $envPath))
                ->snapshotBeforeSave($kind, $relativePath, $beforeContent, $afterContent, $reason);
        } catch (\Throwable) {
            // History recording must not break primary saves.
        }
    }

    /**
     * List all tracked config targets and their revision metadata (no raw file content).
     *
     * @return array{targets: list<array<string, mixed>>, total_revisions: int, max_revisions_per_target: int}
     */
    public function list(string $kindFilter = 'all'): array
    {
        $kindFilter = strtolower(trim($kindFilter));
        if (!in_array($kindFilter, self::KINDS, true)) {
            $kindFilter = 'all';
        }

        $dir = $this->historyDir();
        if (!is_dir($dir)) {
            return [
                'targets' => [],
                'total_revisions' => 0,
                'max_revisions_per_target' => self::MAX_REVISIONS_PER_TARGET,
            ];
        }

        $targets = [];
        $totalRevisions = 0;

        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $store = JsonFile::readObject($file);
            if (!is_array($store)) {
                continue;
            }
            $kind = (string) ($store['kind'] ?? '');
            $relativePath = (string) ($store['relative_path'] ?? '');
            $targetId = (string) ($store['target_id'] ?? '');
            if (!in_array($kind, self::KINDS, true) || $relativePath === '' || $targetId === '') {
                continue;
            }
            if ($kindFilter !== 'all' && $kind !== $kindFilter) {
                continue;
            }

            $revisions = [];
            foreach (is_array($store['revisions'] ?? null) ? $store['revisions'] : [] as $rev) {
                if (!is_array($rev) || !is_string($rev['id'] ?? null)) {
                    continue;
                }
                $revisions[] = [
                    'id' => $rev['id'],
                    'created_at' => (string) ($rev['created_at'] ?? ''),
                    'reason' => (string) ($rev['reason'] ?? 'save'),
                    'hash' => (string) ($rev['hash'] ?? ''),
                    'size' => (int) ($rev['size'] ?? 0),
                ];
            }
            if ($revisions === []) {
                continue;
            }

            $currentContent = $this->readCurrentContent($kind, $relativePath);
            $currentHash = $currentContent !== null ? hash('sha256', $currentContent) : '';
            $lastKnown = (string) ($store['last_known_hash'] ?? '');
            $externalModified = $currentContent !== null && $lastKnown !== '' && $currentHash !== $lastKnown;

            $totalRevisions += count($revisions);
            $targets[] = [
                'target_id' => $targetId,
                'kind' => $kind,
                'relative_path' => $relativePath,
                'language' => self::editorLanguage($kind),
                'exists' => $currentContent !== null,
                'current_hash' => $currentHash,
                'external_modified' => $externalModified,
                'updated_at' => (string) ($store['updated_at'] ?? ($revisions[0]['created_at'] ?? '')),
                'revision_count' => count($revisions),
                'revisions' => $revisions,
            ];
        }

        usort($targets, static fn (array $a, array $b): int => strcmp($b['updated_at'], $a['updated_at']));

        return [
            'targets' => $targets,
            'total_revisions' => $totalRevisions,
            'max_revisions_per_target' => self::MAX_REVISIONS_PER_TARGET,
        ];
    }

    /**
     * Return redacted before/current content for MonacoDiff preview.
     *
     * @return array<string, mixed>
     */
    public function diff(string $targetId, string $revisionId): array
    {
        $store = $this->readTargetStore($targetId);
        $kind = (string) ($store['kind'] ?? '');
        $relativePath = (string) ($store['relative_path'] ?? '');
        if (!in_array($kind, self::KINDS, true) || $relativePath === '') {
            throw new HttpException('config_history.not_found', 404);
        }

        $revision = null;
        foreach (is_array($store['revisions'] ?? null) ? $store['revisions'] : [] as $rev) {
            if (is_array($rev) && ($rev['id'] ?? '') === $revisionId) {
                $revision = $rev;
                break;
            }
        }
        if ($revision === null) {
            throw new HttpException('config_history.revision_missing', 404);
        }

        $rawSnapshot = (string) ($revision['content'] ?? '');
        $rawCurrent = $this->readCurrentContent($kind, $relativePath);
        $currentHash = $rawCurrent !== null ? hash('sha256', $rawCurrent) : '';
        $lastKnown = (string) ($store['last_known_hash'] ?? '');
        $externalModified = $rawCurrent !== null && $lastKnown !== '' && $currentHash !== $lastKnown;

        $redactedSnapshot = ActivitySanitizer::redactString($rawSnapshot);
        $redactedCurrent = ActivitySanitizer::redactString($rawCurrent ?? '');
        $secretsMasked = ($redactedSnapshot !== $rawSnapshot) || ($redactedCurrent !== ($rawCurrent ?? ''));

        $validationError = $this->validateContent($kind, $relativePath, $rawSnapshot);

        return [
            'target_id' => $targetId,
            'kind' => $kind,
            'relative_path' => $relativePath,
            'language' => self::editorLanguage($kind),
            'revision' => [
                'id' => (string) $revision['id'],
                'created_at' => (string) ($revision['created_at'] ?? ''),
                'reason' => (string) ($revision['reason'] ?? 'save'),
                'hash' => (string) ($revision['hash'] ?? ''),
                'size' => (int) ($revision['size'] ?? 0),
            ],
            'current_exists' => $rawCurrent !== null,
            'current_hash' => $currentHash,
            'external_modified' => $externalModified,
            'secrets_masked' => $secretsMasked,
            'valid' => $validationError === null,
            'validation_error' => $validationError,
            'snapshot_content' => $redactedSnapshot,
            'current_content' => $redactedCurrent,
            'supports_apply' => in_array($kind, ['nginx', 'apache'], true),
        ];
    }

    /**
     * Validate and restore a saved revision to disk.
     * Snapshots current disk content first so every rollback can itself be undone.
     *
     * @return array<string, mixed>
     */
    public function restore(
        string $targetId,
        string $revisionId,
        bool $apply = false,
        string $expectedHash = '',
    ): array {
        return $this->withLock(function () use ($targetId, $revisionId, $apply, $expectedHash): array {
            $store = $this->readTargetStore($targetId);
            $kind = (string) ($store['kind'] ?? '');
            $relativePath = (string) ($store['relative_path'] ?? '');
            if (!in_array($kind, self::KINDS, true) || $relativePath === '') {
                throw new HttpException('config_history.not_found', 404);
            }

            $revision = null;
            foreach (is_array($store['revisions'] ?? null) ? $store['revisions'] : [] as $rev) {
                if (is_array($rev) && ($rev['id'] ?? '') === $revisionId) {
                    $revision = $rev;
                    break;
                }
            }
            if ($revision === null) {
                throw new HttpException('config_history.revision_missing', 404);
            }

            $snapshotContent = (string) ($revision['content'] ?? '');
            $validationError = $this->validateContent($kind, $relativePath, $snapshotContent);
            if ($validationError !== null) {
                throw new HttpException('config_history.invalid_snapshot', 422, [], ['detail' => $validationError]);
            }

            $currentContent = $this->readCurrentContent($kind, $relativePath);
            $currentHash = $currentContent !== null ? hash('sha256', $currentContent) : '';
            if ($expectedHash !== '' && $currentHash !== '' && !hash_equals($expectedHash, $currentHash)) {
                throw new HttpException('config_history.concurrent_change', 409);
            }

            // Record current content before overwriting so rollback is reversible.
            if ($currentContent !== null && hash('sha256', $currentContent) !== hash('sha256', $snapshotContent)) {
                $revisions = is_array($store['revisions'] ?? null) ? $store['revisions'] : [];
                array_unshift($revisions, [
                    'id' => bin2hex(random_bytes(8)),
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                    'reason' => 'pre_rollback',
                    'hash' => $currentHash,
                    'size' => strlen($currentContent),
                    'content' => $currentContent,
                ]);
                if (count($revisions) > self::MAX_REVISIONS_PER_TARGET) {
                    $revisions = array_slice($revisions, 0, self::MAX_REVISIONS_PER_TARGET);
                }
                $store['revisions'] = $revisions;
            }

            $applied = $this->writeTargetContent($kind, $relativePath, $snapshotContent, $apply);
            $newHash = hash('sha256', $snapshotContent);
            $store['last_known_hash'] = $newHash;
            $store['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $this->writeTargetStore($targetId, $store);

            return [
                'target_id' => $targetId,
                'kind' => $kind,
                'relative_path' => $relativePath,
                'restored_revision_id' => $revisionId,
                'current_hash' => $newHash,
                'applied' => $applied,
                'restart_hint' => $this->restartHint($kind, $applied),
            ];
        });
    }

    /**
     * Validate config syntax before applying a rollback so broken configs never replace working ones.
     */
    public function validateContent(string $kind, string $relativePath, string $content): ?string
    {
        if (str_contains($content, "\0")) {
            return 'File contains null bytes.';
        }
        if (!preg_match('//u', $content)) {
            return 'File is not valid UTF-8.';
        }

        return match ($kind) {
            'sites' => $this->validateSitesJson($content),
            'php_ini' => $this->validatePhpIni($content),
            'compose' => $this->validateComposeYaml($content),
            'nginx' => $this->validateNginxTemplate($content),
            'apache' => $this->validateApacheVhost($content),
            default => 'Unsupported config type.',
        };
    }

    private function validateSitesJson(string $content): ?string
    {
        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return 'Invalid JSON: ' . $e->getMessage();
        }
        if (!is_array($decoded)) {
            return 'env.json must be a JSON object.';
        }
        foreach ($decoded as $key => $server) {
            if (!is_string($key) || !preg_match('/^SERVER_NAME\d+$/', $key) || !is_array($server)) {
                return 'Invalid server key or entry structure.';
            }
            if (!is_string($server['APP_NAME'] ?? null) || trim($server['APP_NAME']) === '') {
                return 'Server entry ' . $key . ' is missing APP_NAME.';
            }
        }

        return null;
    }

    private function validatePhpIni(string $content): ?string
    {
        if (strlen($content) > 262144) {
            return 'php.ini exceeds 256 KiB limit.';
        }
        $lines = preg_split("/\r\n|\n|\r/", $content) ?: [];
        foreach ($lines as $idx => $line) {
            $trim = trim($line);
            if ($trim === '' || str_starts_with($trim, ';') || str_starts_with($trim, '#')) {
                continue;
            }
            if (str_starts_with($trim, '[')) {
                if (!str_ends_with($trim, ']')) {
                    return 'Unclosed section header on line ' . ($idx + 1) . '.';
                }
                continue;
            }
            if (!str_contains($trim, '=')) {
                return 'Expected key = value on line ' . ($idx + 1) . '.';
            }
        }

        return null;
    }

    private function validateComposeYaml(string $content): ?string
    {
        if (trim($content) === '' || strlen($content) > 524288) {
            return 'Compose file is empty or exceeds 512 KiB.';
        }
        if (preg_match('/^services\s*:/m', $content) !== 1) {
            return 'Compose YAML must declare a services: section.';
        }
        if (ComposeFileParser::services($content) === []) {
            return 'No valid services found in Compose YAML.';
        }

        return null;
    }

    private function validateNginxTemplate(string $content): ?string
    {
        if (trim($content) === '' || strlen($content) > 524288) {
            return 'Nginx template is empty or exceeds 512 KiB.';
        }
        $depth = 0;
        $lines = preg_split("/\r\n|\n|\r/", $content) ?: [];
        foreach ($lines as $line) {
            $stripped = (string) preg_replace('/#.*$/', '', $line);
            $depth += substr_count($stripped, '{') - substr_count($stripped, '}');
            if ($depth < 0) {
                return 'Unexpected closing brace } in Nginx configuration.';
            }
        }
        if ($depth !== 0) {
            return 'Unbalanced braces { } in Nginx configuration.';
        }

        return null;
    }

    private function validateApacheVhost(string $content): ?string
    {
        if (trim($content) === '' || strlen($content) > 524288) {
            return 'Apache vhost is empty or exceeds 512 KiB.';
        }
        if (stripos($content, '<VirtualHost') === false || stripos($content, '</VirtualHost>') === false) {
            return 'Apache vhost must contain a <VirtualHost> block.';
        }

        return null;
    }

    private function resolveAbsolutePath(string $kind, string $relativePath): string
    {
        $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
        if ($relativePath === '' || str_contains($relativePath, '..') || str_contains($relativePath, "\0")) {
            throw new HttpException('config_history.invalid_target', 400);
        }

        if ($kind === 'sites') {
            if ($relativePath !== 'env.json') {
                throw new HttpException('config_history.invalid_target', 400);
            }

            return $this->envPath;
        }

        $allowedPrefix = match ($kind) {
            'php_ini' => 'configs/',
            'compose' => 'compose/',
            'nginx' => 'nginx/templates/',
            'apache' => 'apache/sites/',
            default => throw new HttpException('config_history.invalid_target', 400),
        };
        if (!str_starts_with($relativePath, $allowedPrefix)) {
            throw new HttpException('config_history.invalid_target', 400);
        }

        $full = $this->projectPath . '/' . $relativePath;
        $realRoot = realpath($this->projectPath);
        $realDir = realpath(dirname($full));
        if ($realRoot === false || $realDir === false || !str_starts_with($realDir, $realRoot)) {
            throw new HttpException('config_history.invalid_target', 400);
        }

        return $realDir . '/' . basename($full);
    }

    private function readCurrentContent(string $kind, string $relativePath): ?string
    {
        try {
            $path = $this->resolveAbsolutePath($kind, $relativePath);
        } catch (HttpException) {
            return null;
        }
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path);

        return is_string($raw) ? $raw : null;
    }

    /**
     * Write restored content back to disk. Only triggers web server reload when $apply is true.
     */
    private function writeTargetContent(string $kind, string $relativePath, string $content, bool $apply): bool
    {
        $path = $this->resolveAbsolutePath($kind, $relativePath);

        self::$suppressAutoSnapshot = true;
        try {
            if ($kind === 'nginx' && $apply) {
                // Reuses NginxTemplates::save which triggers watcher nginx -t + rollback on invalid syntax.
                (new NginxTemplates($this->projectPath . '/nginx/templates', $this->runtimePath))
                    ->save(basename($path), $content, true);

                return true;
            }

            if ($kind === 'apache' && $apply) {
                // Reuses ApacheConfig::saveVhost which runs httpd -t and reverts on error.
                (new ApacheConfig($this->projectPath, $this->runtimePath))
                    ->saveVhost(basename($path), $content);

                return true;
            }

            if (!AtomicFile::write($path, $content)) {
                throw new HttpException('config_history.restore_failed', 500);
            }

            return false;
        } finally {
            self::$suppressAutoSnapshot = false;
        }
    }

    private function restartHint(string $kind, bool $applied): string
    {
        if ($applied) {
            return '';
        }

        return match ($kind) {
            'sites' => 'config_history.hint_reload_web',
            'php_ini' => 'config_history.hint_restart_php',
            'compose' => 'config_history.hint_recreate_service',
            'nginx' => 'config_history.hint_reload_nginx',
            'apache' => 'config_history.hint_reload_apache',
            default => '',
        };
    }

    private static function editorLanguage(string $kind): string
    {
        return match ($kind) {
            'sites' => 'json',
            'php_ini' => 'ini',
            'compose' => 'yaml',
            default => 'plaintext',
        };
    }

    private function targetFilePath(string $targetId): string
    {
        return $this->historyDir() . '/' . hash('sha256', $targetId) . '.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function readTargetStore(string $targetId): array
    {
        $decoded = JsonFile::readObject($this->targetFilePath($targetId));

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $store
     */
    private function writeTargetStore(string $targetId, array $store): void
    {
        $json = json_encode($store, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        AtomicFile::write($this->targetFilePath($targetId), $json);
    }

    private function enforceGlobalStorageCap(): void
    {
        $dir = $this->historyDir();
        if (!is_dir($dir)) {
            return;
        }
        $files = glob($dir . '/*.json') ?: [];
        $total = 0;
        foreach ($files as $file) {
            $total += (int) @filesize($file);
        }
        if ($total <= self::MAX_TOTAL_BYTES) {
            return;
        }

        // Trim oldest revisions from the largest stores first until under cap.
        usort($files, static fn (string $a, string $b): int => (int) @filesize($b) <=> (int) @filesize($a));
        foreach ($files as $file) {
            if ($total <= self::MAX_TOTAL_BYTES) {
                break;
            }
            $store = JsonFile::readObject($file);
            if (!is_array($store) || !is_array($store['revisions'] ?? null) || count($store['revisions']) <= 1) {
                continue;
            }
            $beforeSize = (int) @filesize($file);
            while (count($store['revisions']) > 1 && $total > self::MAX_TOTAL_BYTES) {
                array_pop($store['revisions']);
                $json = json_encode($store, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
                AtomicFile::write($file, $json);
                $afterSize = strlen($json);
                $total -= max(0, $beforeSize - $afterSize);
                $beforeSize = $afterSize;
            }
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        $dir = $this->historyDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($dir . '/.lock', 'c+');
        if ($fh === false) {
            return $callback();
        }
        try {
            @flock($fh, LOCK_EX);

            return $callback();
        } finally {
            @flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
