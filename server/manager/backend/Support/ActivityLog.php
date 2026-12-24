<?php

declare(strict_types=1);

namespace Manager\Support;

use Manager\Models\NginxReload;

/**
 * Centralized operational activity log for Manager actions (config changes,
 * container operations, PHP extensions, and background jobs).
 *
 * Stored as a bounded JSON file under runtime/ with flock + AtomicFile.
 * Links to existing php-controller / nginx action logs via action_log_ref
 * instead of duplicating command output. Not a tamper-proof security audit log.
 */
final class ActivityLog
{
    public const MAX_ENTRIES = 500;

    public const MAX_BYTES = 524288;

    public const CATEGORIES = ['config', 'container', 'extension', 'background'];

    public const STATUSES = ['running', 'success', 'failed'];

    private const MAX_DETAIL_LOG_BYTES = 131072;

    private readonly string $runtimePath;

    private readonly string $controllerBase;

    public function __construct(?string $runtimePath = null, ?string $controllerBase = null)
    {
        $this->runtimePath = rtrim($runtimePath ?? Config::runtimePath(), '/');
        $this->controllerBase = rtrim($controllerBase ?? Config::phpControllerPath(), '/');
    }

    public function filePath(): string
    {
        return $this->runtimePath . '/activity-log.json';
    }

    /**
     * Append a new entry or merge into an existing entry with the same request_id.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public function record(array $entry): array
    {
        $normalized = $this->normalizeEntry($entry);

        return $this->withLock(function () use ($normalized): array {
            $entries = $this->readRaw();
            $requestId = $normalized['request_id'];

            if ($requestId !== '') {
                foreach ($entries as $index => $existing) {
                    if (($existing['request_id'] ?? '') !== $requestId) {
                        continue;
                    }
                    $merged = $this->mergeEntries($existing, $normalized);
                    $entries[$index] = $merged;
                    $this->writeRaw($entries);

                    return $merged;
                }
            }

            array_unshift($entries, $normalized);
            $entries = $this->trim($entries);
            $this->writeRaw($entries);

            return $normalized;
        });
    }

    /**
     * Update an existing entry by its correlation request_id (e.g. when a background job finishes).
     *
     * @param array<string, mixed> $extra
     */
    public function completeByRequestId(
        string $requestId,
        string $status,
        string $messageKey = '',
        array $extra = [],
    ): bool {
        $requestId = trim($requestId);
        if ($requestId === '' || !in_array($status, self::STATUSES, true) || !is_file($this->filePath())) {
            return false;
        }

        return $this->withLock(function () use ($requestId, $status, $messageKey, $extra): bool {
            $entries = $this->readRaw();
            $updated = false;
            $now = gmdate('Y-m-d\TH:i:s\Z');

            foreach ($entries as $index => $entry) {
                if (($entry['request_id'] ?? '') !== $requestId) {
                    continue;
                }
                $entries[$index]['status'] = $status;
                $entries[$index]['updated_at'] = $now;
                if ($messageKey !== '') {
                    $entries[$index]['message_key'] = ActivitySanitizer::sanitizeTarget($messageKey);
                }
                if (isset($extra['message_parameters']) && is_array($extra['message_parameters'])) {
                    $entries[$index]['message_parameters'] = ActivitySanitizer::sanitizeParameters($extra['message_parameters']);
                }
                $updated = true;
                break;
            }

            if ($updated) {
                $this->writeRaw($entries);
            }

            return $updated;
        });
    }

    /**
     * Reconcile any "running" background job entries against php-controller status files and locks.
     */
    public function reconcilePending(): void
    {
        $entries = $this->readRaw();
        $hasRunning = false;
        foreach ($entries as $entry) {
            if (($entry['status'] ?? '') === 'running') {
                $hasRunning = true;
                break;
            }
        }
        if (!$hasRunning) {
            return;
        }

        $this->withLock(function (): void {
            $entries = $this->readRaw();
            $changed = false;
            $now = time();

            foreach ($entries as $index => $entry) {
                if (($entry['status'] ?? '') !== 'running') {
                    continue;
                }
                $resolved = $this->resolveRunningEntry($entry, $now);
                if ($resolved !== null) {
                    $entries[$index]['status'] = $resolved['status'];
                    $entries[$index]['updated_at'] = $resolved['updated_at'];
                    if ($resolved['message_key'] !== '') {
                        $entries[$index]['message_key'] = $resolved['message_key'];
                    }
                    $changed = true;
                }
            }

            if ($changed) {
                $this->writeRaw($entries);
            }
        });
    }

    /**
     * Query centralized activity entries with category, status, and search filters.
     *
     * @param array<string, mixed> $filters
     * @return array{
     *     entries: list<array<string, mixed>>,
     *     total: int,
     *     stored_total: int,
     *     limit: int,
     *     offset: int,
     *     max_entries: int,
     *     counts: array{all: int, running: int, success: int, failed: int}
     * }
     */
    public function list(array $filters = []): array
    {
        $this->reconcilePending();
        $all = $this->readRaw();

        $counts = [
            'all' => count($all),
            'running' => 0,
            'success' => 0,
            'failed' => 0,
        ];
        foreach ($all as $entry) {
            $state = (string) ($entry['status'] ?? '');
            if (isset($counts[$state])) {
                $counts[$state]++;
            }
        }

        $category = strtolower(trim((string) ($filters['category'] ?? 'all')));
        if (!in_array($category, self::CATEGORIES, true)) {
            $category = 'all';
        }
        $status = strtolower(trim((string) ($filters['status'] ?? 'all')));
        if (!in_array($status, self::STATUSES, true)) {
            $status = 'all';
        }
        $query = strtolower(trim((string) ($filters['q'] ?? '')));

        $filtered = array_values(array_filter(
            $all,
            static function (array $entry) use ($category, $status, $query): bool {
                if ($category !== 'all' && ($entry['category'] ?? '') !== $category) {
                    return false;
                }
                if ($status !== 'all' && ($entry['status'] ?? '') !== $status) {
                    return false;
                }
                if ($query !== '') {
                    $haystack = strtolower(implode(' ', [
                        (string) ($entry['target'] ?? ''),
                        (string) ($entry['action'] ?? ''),
                        (string) ($entry['request_id'] ?? ''),
                        (string) ($entry['message_key'] ?? ''),
                        (string) ($entry['path'] ?? ''),
                        (string) ($entry['category'] ?? ''),
                    ]));
                    if (!str_contains($haystack, $query)) {
                        return false;
                    }
                }

                return true;
            },
        ));

        $limit = (int) ($filters['limit'] ?? 100);
        if ($limit < 1) {
            $limit = 100;
        }
        if ($limit > self::MAX_ENTRIES) {
            $limit = self::MAX_ENTRIES;
        }
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        return [
            'entries' => array_slice($filtered, $offset, $limit),
            'total' => count($filtered),
            'stored_total' => count($all),
            'limit' => $limit,
            'offset' => $offset,
            'max_entries' => self::MAX_ENTRIES,
            'counts' => $counts,
        ];
    }

    /**
     * Fetch a single entry along with linked action log content (redacted).
     *
     * @return array{entry: array<string, mixed>, action_log: ?array<string, mixed>}|null
     */
    public function detail(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }

        $this->reconcilePending();
        $entries = $this->readRaw();
        foreach ($entries as $entry) {
            if (($entry['id'] ?? '') !== $id) {
                continue;
            }

            return [
                'entry' => $entry,
                'action_log' => $this->loadActionLog($entry['action_log_ref'] ?? null),
            ];
        }

        return null;
    }

    public function clear(): int
    {
        return $this->withLock(function (): int {
            $count = count($this->readRaw());
            $this->writeRaw([]);

            return $count;
        });
    }

    /**
     * Best-effort helper so background job code never crashes if runtime is read-only.
     *
     * @param array<string, mixed> $entry
     */
    public static function recordSafe(array $entry, ?string $runtimePath = null, ?string $controllerBase = null): void
    {
        try {
            (new self($runtimePath, $controllerBase))->record($entry);
        } catch (\Throwable) {
            // Activity log must never break primary operations.
        }
    }

    /**
     * @param array<string, mixed> $extra
     */
    public static function completeSafe(
        string $requestId,
        string $status,
        string $messageKey = '',
        array $extra = [],
        ?string $runtimePath = null,
        ?string $controllerBase = null,
    ): void {
        try {
            (new self($runtimePath, $controllerBase))->completeByRequestId($requestId, $status, $messageKey, $extra);
        } catch (\Throwable) {
            // Activity log must never break primary operations.
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{status: string, updated_at: string, message_key: string}|null
     */
    private function resolveRunningEntry(array $entry, int $now): ?array
    {
        $ref = is_array($entry['action_log_ref'] ?? null) ? $entry['action_log_ref'] : null;
        $requestId = (string) ($entry['request_id'] ?? '');
        $createdTs = strtotime((string) ($entry['timestamp'] ?? '')) ?: 0;
        $age = $createdTs > 0 ? max(0, $now - $createdTs) : (JobLock::MAX_SECONDS + 1);

        if ($ref !== null && isset($ref['key']) && is_string($ref['key']) && $ref['key'] !== '') {
            $kind = (string) ($ref['kind'] ?? '');
            $key = $ref['key'];

            if ($kind === 'nginx_reload') {
                $status = (new NginxReload($this->runtimePath))->status();
                if (is_array($status)) {
                    $updatedAt = (string) ($status['updated_at'] ?? '');
                    $updatedTs = strtotime($updatedAt) ?: 0;
                    if ($updatedTs >= $createdTs && $updatedTs > 0) {
                        $ok = ($status['status'] ?? '') === 'success';

                        return [
                            'status' => $ok ? 'success' : 'failed',
                            'updated_at' => $updatedAt,
                            'message_key' => $ok ? 'nginx.reloaded' : 'nginx.reload_failed',
                        ];
                    }
                }
            } else {
                // Check active job locks first; if the same request_id is still locked, keep running.
                if ($this->isRequestLocked($requestId, $key)) {
                    return null;
                }

                $statusFile = $this->controllerBase . '/status/' . $key . '.json';
                $decoded = JsonFile::readObject($statusFile);
                if (is_array($decoded)) {
                    $fileReq = (string) ($decoded['request_id'] ?? '');
                    $fileState = (string) ($decoded['state'] ?? '');
                    $fileMsg = (string) ($decoded['message_key'] ?? '');
                    $fileUpdated = (string) ($decoded['updated_at'] ?? '');
                    $fileTs = strtotime($fileUpdated) ?: 0;

                    $matched = ($requestId !== '' && $fileReq === $requestId)
                        || ($fileReq === '' && $fileTs >= $createdTs && $fileState !== 'busy');

                    if ($matched && $fileState !== 'busy') {
                        $failed = $fileState === 'error'
                            || str_ends_with($fileMsg, '_failed')
                            || str_contains($fileMsg, 'failed');

                        return [
                            'status' => $failed ? 'failed' : 'success',
                            'updated_at' => $fileUpdated !== '' ? $fileUpdated : gmdate('Y-m-d\TH:i:s\Z'),
                            'message_key' => $fileMsg,
                        ];
                    }
                }
            }
        }

        if ($age > JobLock::MAX_SECONDS) {
            return [
                'status' => 'failed',
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'message_key' => 'activity.job_timed_out',
            ];
        }

        return null;
    }

    private function isRequestLocked(string $requestId, string $key): bool
    {
        if ($requestId === '') {
            return false;
        }
        $composeLock = JobLock::read(JobLock::path($this->controllerBase, JobLock::COMPOSE));
        if (is_array($composeLock) && ($composeLock['request_id'] ?? '') === $requestId) {
            return JobLock::ageSeconds($composeLock) <= JobLock::MAX_SECONDS;
        }
        $extLock = JobLock::read(JobLock::path($this->controllerBase, JobLock::extensionName($key)));
        if (is_array($extLock) && ($extLock['request_id'] ?? '') === $requestId) {
            return JobLock::ageSeconds($extLock) <= JobLock::MAX_SECONDS;
        }

        return false;
    }

    /**
     * Load existing action log output on demand (never duplicated into activity-log.json).
     *
     * @param mixed $ref
     * @return array<string, mixed>|null
     */
    private function loadActionLog(mixed $ref): ?array
    {
        if (!is_array($ref)) {
            return null;
        }
        $kind = (string) ($ref['kind'] ?? '');
        $key = (string) ($ref['key'] ?? '');
        $slot = is_string($ref['slot'] ?? null) ? $ref['slot'] : '';

        if ($kind === '' || $key === '') {
            return null;
        }
        // Only allow safe file stem characters.
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,160}$/', $key) !== 1) {
            return null;
        }

        if ($kind === 'nginx_reload') {
            $logPath = $this->runtimePath . '/nginx.reload.log';
            $content = $this->readTailRedacted($logPath);
            $status = (new NginxReload($this->runtimePath))->status() ?? [];

            return [
                'source' => 'runtime/nginx.reload.log',
                'available' => $content !== '',
                'state' => (string) ($status['status'] ?? ''),
                'updated_at' => (string) ($status['updated_at'] ?? ''),
                'content' => $content,
            ];
        }

        $statusDir = $this->controllerBase . '/status';
        $bundle = ActionLogReader::bundle($statusDir, $key);
        $content = '';
        if ($slot !== '' && isset($bundle[$slot]) && is_string($bundle[$slot])) {
            $content = $bundle[$slot];
        }
        if ($content === '') {
            $content = (string) ($bundle['content'] ?? '');
        }
        $content = $this->capLogContent(ActivitySanitizer::redactString($content));

        return [
            'source' => 'php-controller-runtime/status/' . $key,
            'available' => $content !== '' || (bool) ($bundle['available'] ?? false),
            'state' => (string) ($bundle['state'] ?? ''),
            'request_id' => (string) ($bundle['request_id'] ?? ''),
            'updated_at' => (string) ($bundle['updated_at'] ?? ''),
            'content' => $content,
        ];
    }

    private function readTailRedacted(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }
        $size = (int) filesize($path);
        if ($size <= 0) {
            return '';
        }
        if ($size <= self::MAX_DETAIL_LOG_BYTES) {
            $raw = @file_get_contents($path);
            $text = is_string($raw) ? $raw : '';
        } else {
            $fh = @fopen($path, 'rb');
            if ($fh === false) {
                return '';
            }
            fseek($fh, -self::MAX_DETAIL_LOG_BYTES, SEEK_END);
            $text = (string) stream_get_contents($fh);
            fclose($fh);
        }

        return $this->capLogContent(ActivitySanitizer::redactString($text));
    }

    private function capLogContent(string $text): string
    {
        if (strlen($text) <= self::MAX_DETAIL_LOG_BYTES) {
            return $text;
        }

        return substr($text, -self::MAX_DETAIL_LOG_BYTES);
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function normalizeEntry(array $entry): array
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $category = (string) ($entry['category'] ?? 'config');
        if (!in_array($category, self::CATEGORIES, true)) {
            $category = 'config';
        }
        $status = (string) ($entry['status'] ?? 'success');
        if (!in_array($status, self::STATUSES, true)) {
            $status = 'success';
        }

        $ref = null;
        if (is_array($entry['action_log_ref'] ?? null)) {
            $rKind = (string) ($entry['action_log_ref']['kind'] ?? '');
            $rKey = (string) ($entry['action_log_ref']['key'] ?? '');
            $rSlot = isset($entry['action_log_ref']['slot']) && is_string($entry['action_log_ref']['slot'])
                ? $entry['action_log_ref']['slot']
                : '';
            if ($rKind !== '' && $rKey !== '' && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,160}$/', $rKey) === 1) {
                $ref = ['kind' => $rKind, 'key' => $rKey];
                if ($rSlot !== '') {
                    $ref['slot'] = $rSlot;
                }
            }
        }

        $requestId = is_string($entry['request_id'] ?? null) ? trim($entry['request_id']) : '';
        $requestId = preg_replace('/[^a-zA-Z0-9_-]/', '', $requestId) ?? '';
        if (strlen($requestId) > 64) {
            $requestId = substr($requestId, 0, 64);
        }

        $id = is_string($entry['id'] ?? null) && preg_match('/^[a-f0-9]{12,32}$/', $entry['id']) === 1
            ? $entry['id']
            : bin2hex(random_bytes(8));

        $timestamp = is_string($entry['timestamp'] ?? null) && $entry['timestamp'] !== ''
            ? $entry['timestamp']
            : $now;
        $updatedAt = is_string($entry['updated_at'] ?? null) && $entry['updated_at'] !== ''
            ? $entry['updated_at']
            : $timestamp;

        return [
            'id' => $id,
            'timestamp' => $timestamp,
            'updated_at' => $updatedAt,
            'category' => $category,
            'action' => ActivitySanitizer::sanitizeTarget((string) ($entry['action'] ?? 'unknown')),
            'target' => ActivitySanitizer::sanitizeTarget((string) ($entry['target'] ?? '')),
            'status' => $status,
            'request_id' => $requestId,
            'method' => strtoupper(substr((string) ($entry['method'] ?? 'POST'), 0, 10)),
            'path' => ActivitySanitizer::sanitizePath((string) ($entry['path'] ?? '')),
            'http_status' => isset($entry['http_status']) && is_int($entry['http_status']) ? $entry['http_status'] : null,
            'message_key' => ActivitySanitizer::sanitizeTarget((string) ($entry['message_key'] ?? '')),
            'message_parameters' => is_array($entry['message_parameters'] ?? null)
                ? ActivitySanitizer::sanitizeParameters($entry['message_parameters'])
                : [],
            'action_log_ref' => $ref,
        ];
    }

    /**
     * Merge an HTTP-layer event with a background-job-layer event sharing the same request_id.
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    private function mergeEntries(array $existing, array $incoming): array
    {
        $merged = $existing;
        // Keep original id & timestamp; prefer richer HTTP context if existing was JOB.
        if (($existing['method'] ?? '') === 'JOB' && ($incoming['method'] ?? '') !== 'JOB') {
            $merged['method'] = $incoming['method'];
            $merged['path'] = $incoming['path'];
            $merged['http_status'] = $incoming['http_status'];
            if ($incoming['action'] !== '' && $incoming['action'] !== 'unknown') {
                $merged['action'] = $incoming['action'];
            }
            if ($incoming['target'] !== '') {
                $merged['target'] = $incoming['target'];
            }
        }
        // Do not overwrite a finalized status (success/failed) back to running.
        if (($existing['status'] ?? '') === 'running' || ($incoming['status'] ?? '') !== 'running') {
            $merged['status'] = $incoming['status'];
            $merged['updated_at'] = $incoming['updated_at'];
        }
        if ($incoming['message_key'] !== '' && ($existing['message_key'] === '' || $merged['status'] !== 'running')) {
            $merged['message_key'] = $incoming['message_key'];
            $merged['message_parameters'] = $incoming['message_parameters'];
        }
        if (($existing['action_log_ref'] ?? null) === null && $incoming['action_log_ref'] !== null) {
            $merged['action_log_ref'] = $incoming['action_log_ref'];
        }

        return $merged;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readRaw(): array
    {
        $decoded = JsonFile::readObject($this->filePath());
        if (!is_array($decoded) || !isset($decoded['entries']) || !is_array($decoded['entries'])) {
            return [];
        }

        return array_values(array_filter($decoded['entries'], 'is_array'));
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function trim(array $entries): array
    {
        if (count($entries) > self::MAX_ENTRIES) {
            $entries = array_slice($entries, 0, self::MAX_ENTRIES);
        }

        while (count($entries) > 1) {
            $encoded = json_encode(['version' => 1, 'entries' => $entries], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded) && strlen($encoded) <= self::MAX_BYTES) {
                break;
            }
            array_pop($entries);
        }

        return $entries;
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function writeRaw(array $entries): void
    {
        $entries = $this->trim($entries);
        $payload = json_encode(
            ['version' => 1, 'entries' => $entries],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n";
        AtomicFile::write($this->filePath(), $payload);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        if (!is_dir($this->runtimePath)) {
            @mkdir($this->runtimePath, 0775, true);
        }
        $lockPath = $this->runtimePath . '/activity-log.lock';
        $fh = @fopen($lockPath, 'c+');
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
