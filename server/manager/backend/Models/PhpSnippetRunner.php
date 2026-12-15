<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\DockerExec;
use Manager\Support\DockerLiveState;

final class PhpSnippetRunner
{
    public const MAX_CODE_BYTES = 65536;

    public const TIMEOUT_SECONDS = 10;

    public const MAX_OUTPUT_BYTES = 262144;

    /**
     * Runs before a snippet in a site's folder: Composer autoload, the site's picked env file, then a booted Laravel
     * app ($app) so models, config() and DB work like in tinker.
     */
    private const SITE_PRELUDE = 'if (is_file("vendor/autoload.php")) { require "vendor/autoload.php"; }'
        . ' if (($__mgrEnv = getenv("APP_ENV_FILE")) && method_exists("Dotenv\\Dotenv", "createUnsafeImmutable")) {'
        . ' Dotenv\\Dotenv::createUnsafeImmutable(dirname($__mgrEnv), basename($__mgrEnv))->safeLoad(); }'
        . ' unset($__mgrEnv);'
        . ' if (is_file("artisan") && is_file("bootstrap/app.php")) { $app = require "bootstrap/app.php";'
        . ' $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); }';

    public static function normalizeCode(string $code): string
    {
        if (str_starts_with($code, "\xEF\xBB\xBF")) {
            $code = substr($code, 3);
        }
        if (!preg_match('/\A\s*<\?(php|=)/i', $code)) {
            return "<?php\n" . $code;
        }

        return $code;
    }

    /**
     * @return array{
     *     stdout: string,
     *     stderr: string,
     *     exit_code: int,
     *     timed_out: bool,
     *     truncated: bool,
     *     duration_ms: int,
     *     php_version: string
     * }
     */
    public function run(string $service, string $code, string $site = '', ?EnvConfig $env = null): array
    {
        $targets = PhpRuntime::targets();
        if (!isset($targets[$service])) {
            throw new HttpException('php_controller.invalid_service', 400);
        }
        if (strlen($code) > self::MAX_CODE_BYTES) {
            throw new HttpException('php_controller.code_too_large', 400);
        }
        if (trim($code) === '') {
            throw new HttpException('php_controller.code_empty', 400);
        }

        $runtime = new PhpRuntime();
        $state = $runtime->statuses()[$service]['state'] ?? 'not_created';
        if ($state !== 'running') {
            throw new HttpException('php_controller.container_not_running', 409);
        }

        $containerName = (string) ($targets[$service]['container'] ?? '');
        $containerId = DockerExec::containerIdByName($containerName);
        if ($containerId === null || DockerLiveState::stateFor($containerName) !== 'running') {
            throw new HttpException('php_controller.container_not_running', 409);
        }

        $script = self::normalizeCode($code);
        $workingDir = PhpVersionId::sourcePrefix($service);
        $vars = ['MGR_PHP_B64=' . base64_encode($script)];
        $prelude = '';
        if ($site !== '') {
            $server = self::siteServer($site, $containerName, $env ?? new EnvConfig());
            $workingDir = TerminalSession::projectDirFromServerPath((string) ($server['SERVER_PATH'] ?? ''));
            $envFile = EnvConfig::envFilePath($server);
            if ($envFile !== '') {
                $vars[] = 'APP_ENV_FILE=' . $envFile;
            }
            $prelude = self::SITE_PRELUDE;
        }
        $bootstrap = $prelude . '$p="/tmp/.mgr-php-run-".uniqid("",true).".php";'
            . 'register_shutdown_function(function () use ($p) { @unlink($p); });'
            . 'file_put_contents($p, base64_decode(getenv("MGR_PHP_B64")));'
            . 'include $p;';
        set_time_limit(self::TIMEOUT_SECONDS + 15);
        $started = microtime(true);
        $result = DockerExec::run(
            $containerId,
            [
                'php',
                '-d',
                'display_errors=1',
                '-d',
                'error_reporting=E_ALL',
                '-d',
                'max_execution_time=' . self::TIMEOUT_SECONDS,
                '-r',
                $bootstrap,
            ],
            '',
            self::TIMEOUT_SECONDS + 2,
            self::MAX_OUTPUT_BYTES,
            $workingDir,
            $vars,
        );
        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $stderr = preg_replace(
            '/^PHP Warning:\s+Module "[^"]+" is already loaded in Unknown on line 0\R?/m',
            '',
            $result['stderr'],
        ) ?? $result['stderr'];
        $stdout = preg_replace('/\/tmp\/\.mgr-php-run-[^\s:]+\.php/', 'snippet.php', $result['stdout']) ?? $result['stdout'];
        $stderr = preg_replace('/\/tmp\/\.mgr-php-run-[^\s:]+\.php/', 'snippet.php', $stderr) ?? $stderr;

        return [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exit_code' => $result['exit_code'],
            'timed_out' => $result['timed_out'],
            'truncated' => $result['truncated'],
            'duration_ms' => $durationMs,
            'php_version' => PhpVersionId::label($service),
        ];
    }

    /**
     * The site a snippet runs in; it must be served by the container the snippet runs on.
     *
     * @return array<string, mixed>
     */
    public static function siteServer(string $key, string $container, EnvConfig $env): array
    {
        $servers = $env->allOrEmpty();
        if (!preg_match('/^SERVER_NAME\d+$/', $key) || !is_array($servers[$key] ?? null)) {
            throw new HttpException('error.server_missing', 404);
        }
        $server = $servers[$key];
        if ((string) ($server['CONTAINER_PHP_VERSION'] ?? '') !== $container) {
            throw new HttpException('php_controller.run_site_other_php', 422);
        }
        if (TerminalSession::projectDirFromServerPath((string) ($server['SERVER_PATH'] ?? '')) === '') {
            throw new HttpException('site_tools.folder_missing', 404);
        }

        return $server;
    }
}
