<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\DockerExec;
use Manager\Support\DockerLiveState;

/**
 * Per-site tools: Artisan command catalog and the project's .env* files.
 * Commands run inside the site's PHP container; .env is read through the host mount like SourceLogs.
 */
final class SiteTools
{
    /** Symfony Console options every command inherits; the form hides them. */
    private const GLOBAL_OPTIONS = ['help', 'silent', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction', 'env'];

    private const ENV_MAX_BYTES = 262144;

    public function __construct(private readonly ?EnvConfig $env = null, private readonly ?string $projectPath = null)
    {
    }

    /**
     * @return list<array{name: string, description: string, arguments: list<array<string, mixed>>, options: list<array<string, mixed>>}>
     */
    public function artisanCommands(string $key): array
    {
        $server = $this->server($key);
        $host = (new SourceLogs())->hostProjectDir((string) ($server['SERVER_PATH'] ?? ''));
        if ($host === '' || !is_file($host . '/artisan')) {
            throw new HttpException('site_tools.not_laravel', 404);
        }
        // The full list repeats help text and global options per command (>1 MB on big apps); trim it in the container.
        $slim = '$j = stream_get_contents(STDIN); $d = json_decode(substr($j, (int) strpos($j, "{")), true);'
            . ' if (!is_array($d)) { fwrite(STDERR, $j); exit(1); }'
            . ' $g = array_flip(["--' . implode('", "--', self::GLOBAL_OPTIONS) . '"]);'
            . ' foreach ($d["commands"] as &$c) { unset($c["help"], $c["usage"]);'
            . ' $c["definition"]["options"] = array_diff_key((array) ($c["definition"]["options"] ?? []), $g, array_flip(array_map(fn ($k) => substr($k, 2), array_keys($g)))); }'
            . ' echo json_encode(["commands" => $d["commands"]]);';
        $result = $this->exec($server, ['sh', '-c', 'php artisan list --format=json | php -r "$1"', 'sh', $slim], 30);
        $json = $result['stdout'];
        $start = strpos($json, '{');
        $decoded = $start === false ? null : json_decode(substr($json, $start), true);
        if ($result['exit_code'] !== 0 || !is_array($decoded) || !is_array($decoded['commands'] ?? null)) {
            throw new HttpException('site_tools.artisan_failed', 502, [], ['message' => self::firstLine($result)]);
        }

        $commands = [];
        foreach ($decoded['commands'] as $cmd) {
            if (!is_array($cmd) || !empty($cmd['hidden']) || !is_string($cmd['name'] ?? null)) {
                continue;
            }
            $definition = is_array($cmd['definition'] ?? null) ? $cmd['definition'] : [];
            $arguments = [];
            foreach ((array) ($definition['arguments'] ?? []) as $arg) {
                if (!is_array($arg) || ($arg['name'] ?? '') === 'command') {
                    continue;
                }
                $arguments[] = [
                    'name' => (string) $arg['name'],
                    'required' => (bool) ($arg['is_required'] ?? false),
                    'array' => (bool) ($arg['is_array'] ?? false),
                    'description' => (string) ($arg['description'] ?? ''),
                ];
            }
            $options = [];
            foreach ((array) ($definition['options'] ?? []) as $opt) {
                $name = is_array($opt) ? ltrim((string) ($opt['name'] ?? ''), '-') : '';
                if ($name === '' || in_array($name, self::GLOBAL_OPTIONS, true)) {
                    continue;
                }
                $options[] = [
                    'name' => $name,
                    'accept_value' => (bool) ($opt['accept_value'] ?? false),
                    'description' => (string) ($opt['description'] ?? ''),
                ];
            }
            $commands[] = [
                'name' => $cmd['name'],
                'description' => (string) ($cmd['description'] ?? ''),
                'arguments' => $arguments,
                'options' => $options,
            ];
        }

        return $commands;
    }

    /**
     * The .env* files in the project root (.env, .env.example, .env.testing, …).
     *
     * @return array{files: list<array{name: string, size: int, modified: int}>, config_cached: bool}
     */
    public function envFiles(string $key): array
    {
        $dir = $this->hostDir($this->server($key));
        $files = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (self::isEnvName($name) && is_file($dir . '/' . $name)) {
                $files[] = ['name' => $name, 'size' => (int) filesize($dir . '/' . $name), 'modified' => (int) filemtime($dir . '/' . $name)];
            }
        }

        return ['files' => $files, 'config_cached' => is_file($dir . '/bootstrap/cache/config.php')];
    }

    /** @return array{name: string, content: string, hash: string} */
    public function readEnvFile(string $key, string $name): array
    {
        $path = $this->envPath($key, $name);
        if (!is_file($path)) {
            throw new HttpException('error.not_found', 404);
        }
        $content = (string) file_get_contents($path);

        return ['name' => $name, 'content' => $content, 'hash' => sha1($content)];
    }

    /**
     * $hash is what the editor loaded, '' to create the file; a mismatch means it changed (or already exists).
     *
     * @return array{name: string, content: string, hash: string}
     */
    public function writeEnvFile(string $key, string $name, string $content, string $hash): array
    {
        if (strlen($content) > self::ENV_MAX_BYTES) {
            throw new HttpException('error.validation', 422);
        }
        $path = $this->envPath($key, $name);
        $current = is_file($path) ? sha1((string) file_get_contents($path)) : '';
        if ($current !== $hash) {
            throw new HttpException('site_tools.env_changed', 409);
        }
        // In place, so an existing file keeps its owner and mode.
        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new HttpException('site_tools.env_write_failed', 500);
        }

        return $this->readEnvFile($key, $name);
    }

    /**
     * What the site's UI offers: the .env manager when the project root has any .env* file,
     * the Artisan picker when it has an artisan file.
     *
     * @param array<string, mixed> $server
     * @return array{has_env: bool, has_artisan: bool, env_files: list<string>}
     */
    public static function projectFlags(array $server): array
    {
        $dir = (new SourceLogs())->hostProjectDir((string) ($server['SERVER_PATH'] ?? ''));
        if ($dir === '' || !is_dir($dir)) {
            return ['has_env' => false, 'has_artisan' => false, 'env_files' => []];
        }
        $hasEnv = false;
        // Pickable alternatives to the default .env (same rule as envFileInfo).
        $envFiles = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (self::isEnvName($name) && is_file($dir . '/' . $name)) {
                $hasEnv = true;
                if ($name !== '.env' && $name !== '.env.example') {
                    $envFiles[] = $name;
                }
            }
        }
        sort($envFiles);

        return ['has_env' => $hasEnv, 'has_artisan' => is_file($dir . '/artisan'), 'env_files' => $envFiles];
    }

    /**
     * Env files a site on this source can pick, plus what would stop the choice from working.
     *
     * @return array{files: list<string>, config_cached: bool, has_dotenv: bool, prepend_conflict: bool}
     */
    public function envFileInfo(string $serverPath, string $phpVersion): array
    {
        $dir = str_contains($serverPath, '..') ? '' : (new SourceLogs($this->projectPath))->hostProjectDir($serverPath);
        $files = [];
        if ($dir !== '' && is_dir($dir)) {
            foreach (scandir($dir) ?: [] as $name) {
                if ($name !== '.env.example' && self::isEnvName($name) && is_file($dir . '/' . $name)) {
                    $files[] = $name;
                }
            }
        }
        usort($files, static fn (string $a, string $b): int => [$a !== '.env', $a] <=> [$b !== '.env', $b]);

        $conflict = false;
        $restart = false;
        if (PhpVersionId::isValidService($phpVersion)) {
            try {
                $editor = new PhpIniEditor($this->projectPath ?? '');
                $ini = $editor->read($phpVersion);
                // FPM reads php.ini only at start: an ini newer than the container is not active yet.
                $started = (string) (DockerExec::inspectNamedContainer(PhpVersionId::container($phpVersion))['State']['StartedAt'] ?? '');
                $restart = self::restartNeeded($started, (int) filemtime($editor->absolutePath($phpVersion)));
                // Any other non-empty value may win over ours; no line of ours means the feature is off.
                preg_match_all('/^[ \t]*auto_prepend_file[ \t]*=[ \t]*"?([^"\r\n]*?)"?[ \t]*$/m', $ini, $m);
                $values = array_filter(array_map('trim', $m[1]), static fn (string $v): bool => $v !== '');
                $conflict = $values === [] || array_diff($values, ['/var/scripts/php/env-prepend.php']) !== [];
            } catch (HttpException) {
                // No ini for this version: nothing to conflict with.
            }
        }

        return [
            'files' => $files,
            'config_cached' => $dir !== '' && is_file($dir . '/bootstrap/cache/config.php'),
            'has_dotenv' => $dir !== '' && is_dir($dir . '/vendor/vlucas/phpdotenv'),
            'prepend_conflict' => $conflict,
            'restart_needed' => $restart,
        ];
    }

    /** $startedAt: Docker State.StartedAt ('' or zero time when not running). */
    public static function restartNeeded(string $startedAt, int $iniMtime): bool
    {
        // Docker gives nanoseconds; keep whole seconds for strtotime.
        $started = strtotime(substr($startedAt, 0, 19) . 'Z');

        return $started !== false && $started > 0 && $iniMtime > $started;
    }

    /** `.env` or `.env.<suffix>`; never a path. */
    public static function isEnvName(string $name): bool
    {
        return (bool) preg_match('/^\.env(\.[A-Za-z0-9_-]+)*$/', $name);
    }

    private function envPath(string $key, string $name): string
    {
        if (!self::isEnvName($name)) {
            throw new HttpException('error.validation', 422);
        }
        $path = $this->hostDir($this->server($key)) . '/' . $name;
        if (is_link($path)) {
            throw new HttpException('error.validation', 422);
        }

        return $path;
    }

    /** @return array<string, mixed> */
    private function server(string $key): array
    {
        if (!preg_match('/^SERVER_NAME\d+$/', $key)) {
            throw new HttpException('error.server_missing', 404);
        }
        $servers = ($this->env ?? new EnvConfig())->allOrEmpty();
        if (!is_array($servers[$key] ?? null)) {
            throw new HttpException('error.server_missing', 404);
        }

        return $servers[$key];
    }

    /** @param array<string, mixed> $server */
    private function hostDir(array $server): string
    {
        $dir = (new SourceLogs())->hostProjectDir((string) ($server['SERVER_PATH'] ?? ''));
        if ($dir === '' || !is_dir($dir)) {
            throw new HttpException('site_tools.folder_missing', 404);
        }

        return $dir;
    }

    /**
     * @param array<string, mixed> $server
     * @param list<string> $cmd
     * @return array{stdout: string, stderr: string, exit_code: int, timed_out: bool, truncated: bool}
     */
    private function exec(array $server, array $cmd, int $timeout): array
    {
        $container = (string) ($server['CONTAINER_PHP_VERSION'] ?? '');
        if ($container === '' || !isset(TerminalSession::allowedPhpContainers()[$container])) {
            throw new HttpException('terminal.unavailable', 400);
        }
        if (DockerLiveState::stateFor($container) !== 'running') {
            throw new HttpException('terminal.container_not_running', 409);
        }
        $containerId = DockerExec::containerIdByName($container);
        if ($containerId === null) {
            throw new HttpException('terminal.container_not_running', 409);
        }
        $cwd = TerminalSession::projectDirFromServerPath((string) ($server['SERVER_PATH'] ?? ''));

        $envFile = EnvConfig::envFilePath($server);

        return DockerExec::run($containerId, $cmd, '', $timeout, 1048576, $cwd, $envFile !== '' ? ['APP_ENV_FILE=' . $envFile] : []);
    }

    /** @param array{stdout: string, stderr: string, timed_out: bool} $result */
    private static function firstLine(array $result): string
    {
        if ($result['timed_out']) {
            return 'timeout';
        }
        $text = trim($result['stderr'] !== '' ? $result['stderr'] : $result['stdout']);

        return mb_substr(strtok($text, "\n") ?: $text, 0, 300);
    }
}
