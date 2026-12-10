<?php
// Managed by the manager (auto_prepend_file): preload the site's env file named
// by APP_ENV_FILE. Laravel's Dotenv repository is immutable, so it keeps these
// values and fills only the keys this file lacks. Never fatal, never force APP_ENV.
// Runs on every PHP version the manager ships (7.4+): keep the syntax 7.4-safe.

if (!function_exists('manager_load_env_file')) {
    function manager_load_env_file(string $file, string $sapi, string $script, string $root = '/var/www/source', array $argv = []): bool
    {
        if ($file === '') {
            return false;
        }
        // CLI: only artisan; composer/phpunit in a site terminal stay untouched.
        // `artisan test` hands its env to phpunit; keys only in the site file would leak into the tests.
        if ($sapi === 'cli' && (basename($script) !== 'artisan' || ($argv[1] ?? '') === 'test')) {
            return false;
        }
        $prefix = rtrim($root, '/') . '/';
        if (strncmp($file, $prefix, strlen($prefix)) !== 0 || strpos($file, '..') !== false) {
            return false;
        }
        $name = basename($file);
        if (preg_match('/^\.env(\.[A-Za-z0-9_-]+)*$/', $name) !== 1 || !is_file($file) || !is_readable($file)) {
            return false;
        }
        $dir = dirname($file);
        try {
            if (is_file($dir . '/vendor/autoload.php')) {
                require_once $dir . '/vendor/autoload.php';
            }
            if (!class_exists(\Dotenv\Dotenv::class)) {
                return false;
            }
            // phpdotenv v5 (Laravel 8+), v4 (Laravel 7), v3 (Laravel 5.8/6); all immutable.
            foreach (['createUnsafeImmutable', 'createImmutable', 'create'] as $factory) {
                if (method_exists(\Dotenv\Dotenv::class, $factory)) {
                    \Dotenv\Dotenv::$factory($dir, $name)->safeLoad();
                    return true;
                }
            }
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }
}

manager_load_env_file(
    (string) ($_SERVER['APP_ENV_FILE'] ?? getenv('APP_ENV_FILE') ?: ''),
    PHP_SAPI,
    (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''),
    '/var/www/source',
    (array) ($_SERVER['argv'] ?? [])
);
