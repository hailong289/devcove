<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Manager\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = dirname(__DIR__) . '/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    echo "OK: $msg\n";
}

$hostProject = '/var/host-project';

// --- Task 1: env-prepend.php ---
$root = sys_get_temp_dir() . '/env-prepend-' . bin2hex(random_bytes(4));
mkdir("$root/proj/vendor", 0777, true);
mkdir("$root/novendor", 0777, true);
file_put_contents("$root/proj/.env.cum1", "APP_NAME=cum1\n");
file_put_contents("$root/proj/config.php", "<?php\n");
file_put_contents("$root/novendor/.env.cum1", "APP_NAME=x\n");
file_put_contents("$root/proj/vendor/autoload.php", <<<'PHP'
<?php
namespace Dotenv;
if (!class_exists(Dotenv::class, false)) {
    class Dotenv
    {
        public static function createUnsafeImmutable($dir, $name)
        {
            $GLOBALS['dotenv_calls'][] = [$dir, $name];
            return new class {
                public function safeLoad(): array { return []; }
            };
        }
    }
}
PHP);

require $hostProject . '/scripts/php/env-prepend.php';
assert_true(empty($GLOBALS['dotenv_calls']), 'prepend without APP_ENV_FILE does nothing');
assert_true(manager_load_env_file('', 'fpm-fcgi', '', $root) === false, 'empty file → false');
// novendor first: no Dotenv class loaded yet
assert_true(manager_load_env_file("$root/novendor/.env.cum1", 'fpm-fcgi', '/x/index.php', $root) === false, 'no vendor → false');
assert_true(manager_load_env_file("$root/proj/.env.cum1", 'fpm-fcgi', '/x/index.php', $root) === true, 'fpm loads');
assert_true(end($GLOBALS['dotenv_calls']) === ["$root/proj", '.env.cum1'], 'dotenv called with dir + name');
assert_true(manager_load_env_file("$root/proj/.env.cum1", 'cli', "$root/proj/artisan", $root) === true, 'cli artisan loads');
assert_true(manager_load_env_file("$root/proj/.env.cum1", 'cli', '/usr/local/bin/composer', $root) === false, 'cli composer skipped');
assert_true(manager_load_env_file('/etc/.env.cum1', 'fpm-fcgi', '', $root) === false, 'outside root → false');
assert_true(manager_load_env_file("$root/proj/../proj/.env.cum1", 'fpm-fcgi', '', $root) === false, '.. → false');
assert_true(manager_load_env_file("$root/proj/config.php", 'fpm-fcgi', '', $root) === false, 'bad name → false');
assert_true(manager_load_env_file("$root/proj/.env.nope", 'fpm-fcgi', '', $root) === false, 'missing → false');
assert_true(manager_load_env_file('proj/.env.cum1', 'fpm-fcgi', '', $root) === false, 'relative → false');

foreach (['php7.4', 'php8', 'php8.0', 'php8.1', 'php8.3', 'php8.4', 'php8.5', 'php8.6'] as $v) {
    $ini = (string) file_get_contents("$hostProject/configs/$v/php.ini");
    assert_true(
        preg_match('~^auto_prepend_file\s*=\s*/var/scripts/php/env-prepend\.php\s*$~m', $ini) === 1,
        "$v php.ini sets auto_prepend_file"
    );
}

// --- Task 2: EnvConfig ENV_FILE + SiteTools::envFileInfo ---
use Manager\Models\EnvConfig;
use Manager\Models\SiteTools;

assert_true(EnvConfig::envFilePath(['SERVER_PATH' => '/var/www/source/spa/public', 'ENV_FILE' => '.env.cum1']) === '/var/www/source/spa/.env.cum1', 'envFilePath strips public');
assert_true(EnvConfig::envFilePath(['SERVER_PATH' => '/var/www/source/spa/public']) === '', 'envFilePath empty without ENV_FILE');
assert_true(EnvConfig::envFilePath(['SERVER_PATH' => '/var/www/source/spa/public', 'ENV_FILE' => '.env']) === '', 'envFilePath empty for .env');
assert_true(EnvConfig::envFilePath(['SERVER_PATH' => '/etc/x', 'ENV_FILE' => '.env.cum1']) === '', 'envFilePath empty outside source');
assert_true(EnvConfig::envFilePath(['SERVER_PATH' => '/var/www/source/spa', 'ENV_FILE' => '../x']) === '', 'envFilePath rejects bad name');

$envCfg = new EnvConfig(sys_get_temp_dir() . '/env-file-' . bin2hex(random_bytes(4)) . '.json');
$base = ['app_name' => 'spa-dev', 'domain_name' => 'spa-dev.test', 'server_path' => '/var/www/source/spa/public', 'php_version' => 'php-8.5'];
$v = $envCfg->validate($base + ['env_file' => '.env.cum1'], []);
assert_true($v['errors'] === [] && ($v['server']['ENV_FILE'] ?? '') === '.env.cum1', 'validate stores ENV_FILE');
$v = $envCfg->validate($base + ['env_file' => '.env'], []);
assert_true(!isset($v['server']['ENV_FILE']), 'validate drops .env');
$v = $envCfg->validate($base + ['env_file' => '../x'], []);
assert_true(isset($v['errors']['env_file']) && $v['errors']['env_file']['key'] === 'validation.env_file', 'validate rejects bad env_file');
$existing = ['SERVER_NAME1' => ['APP_NAME' => 'spa-dev', 'DOMAIN_NAME' => 'spa-dev.test', 'SERVER_PATH' => '/var/www/source/spa/public', 'ENV_FILE' => '.env.cum2']];
$v = $envCfg->validate($base, $existing, 'SERVER_NAME1');
assert_true(($v['server']['ENV_FILE'] ?? '') === '.env.cum2', 'omitted env_file keeps previous');
$v = $envCfg->validate(['app_name' => 'spa-stg', 'domain_name' => 'spa-stg.test'] + $base + ['env_file' => '.env.cum1'], $existing);
assert_true($v['errors'] === [], 'second site on same server_path allowed');

$proj = sys_get_temp_dir() . '/env-info-' . bin2hex(random_bytes(4));
mkdir("$proj/server/source/shop/bootstrap/cache", 0777, true);
mkdir("$proj/server/source/shop/vendor/vlucas/phpdotenv", 0777, true);
mkdir("$proj/configs/php8.5", 0777, true);
foreach (['.env.cum1', '.env', '.env.example'] as $n) {
    file_put_contents("$proj/server/source/shop/$n", "A=1\n");
}
file_put_contents("$proj/configs/php8.5/php.ini", "memory_limit=1G\nauto_prepend_file = /var/scripts/php/env-prepend.php\n");
$tools = new SiteTools(null, $proj);
$info = $tools->envFileInfo('/var/www/source/shop/public', 'php-8.5');
assert_true($info['files'] === ['.env', '.env.cum1'], 'envFileInfo lists files, .env first, no example');
assert_true($info['config_cached'] === false && $info['has_dotenv'] === true && $info['prepend_conflict'] === false, 'envFileInfo flags clean');
file_put_contents("$proj/server/source/shop/bootstrap/cache/config.php", "<?php return [];\n");
file_put_contents("$proj/configs/php8.5/php.ini", "auto_prepend_file = /opt/other.php\n");
$info = $tools->envFileInfo('/var/www/source/shop/public', 'php-8.5');
assert_true($info['config_cached'] === true && $info['prepend_conflict'] === true, 'envFileInfo flags cache + conflict');
$info = $tools->envFileInfo('/var/www/source/missing', 'php-9.9');
assert_true($info['files'] === [] && $info['has_dotenv'] === false && $info['prepend_conflict'] === false, 'envFileInfo tolerates missing dir/ini');

// --- Task 4: SiteCron env_file ---
use Manager\Http\HttpException;
use Manager\Models\SiteCron;

$cron = new SiteCron();
$conf = $cron->render('abcdef012345', '/var/www/source/shop', 'php artisan schedule:run', 1, '/var/www/source/shop/.env.cum1');
assert_true(str_contains($conf, "\nenvironment=APP_ENV_FILE=\"/var/www/source/shop/.env.cum1\"\n"), 'cron render adds environment=');
assert_true($cron->parse($conf)['env_file'] === '/var/www/source/shop/.env.cum1', 'cron parse round-trips env_file');
$plain = $cron->render('abcdef012345', '/var/www/source/shop', 'php artisan schedule:run', 1);
assert_true(!str_contains($plain, 'environment=') && $cron->parse($plain)['env_file'] === '', 'cron without env_file unchanged');
foreach (['/var/www/source/other/.env.cum1', '/var/www/source/shop/x.php', '/var/www/source/shop/../.env'] as $bad) {
    $threw = false;
    try {
        $cron->render('abcdef012345', '/var/www/source/shop', 'php artisan schedule:run', 1, $bad);
    } catch (HttpException $e) {
        $threw = $e->getMessage() === 'cron.invalid_env_file';
    }
    assert_true($threw, "cron rejects env_file $bad");
}

// --- Final review fixes ---
assert_true(manager_load_env_file("$root/proj/.env.cum1", 'cli', "$root/proj/artisan", $root, ['artisan', 'test']) === false, 'artisan test skipped');
assert_true(manager_load_env_file("$root/proj/.env.cum1", 'cli', "$root/proj/artisan", $root, ['artisan', 'about']) === true, 'artisan about loads');

$info = $tools->envFileInfo('/var/www/source/shop/../../configs', 'php-8.5');
assert_true($info['files'] === [] && $info['config_cached'] === false, 'envFileInfo rejects ..');

assert_true(SiteTools::restartNeeded('2026-12-10T01:00:00.123456789Z', strtotime('2026-12-10T02:00:00Z')) === true, 'restart needed when ini newer than container');
assert_true(SiteTools::restartNeeded('2026-12-10T03:00:00.5Z', strtotime('2026-12-10T02:00:00Z')) === false, 'no restart when container newer');
assert_true(SiteTools::restartNeeded('', strtotime('2026-12-10T02:00:00Z')) === false, 'no restart info when not running');

// phpdotenv v4 (createImmutable only) and v3 (create only), each in its own process.
foreach (['v4' => 'createImmutable', 'v3' => 'create'] as $label => $method) {
    $p = "$root/$label";
    mkdir("$p/vendor", 0777, true);
    file_put_contents("$p/.env.cum1", "A=1\n");
    file_put_contents("$p/vendor/autoload.php", "<?php namespace Dotenv; class Dotenv { public static function $method(\$d, \$n) { echo \"$method:\$n\"; return new class { public function safeLoad() { return []; } }; } }");
    $out = shell_exec('APP_ENV_FILE= php -r ' . escapeshellarg(
        'require "' . $hostProject . '/scripts/php/env-prepend.php"; var_export(manager_load_env_file("' . "$p/.env.cum1" . '", "fpm-fcgi", "", "' . $root . '"));'
    ) . ' 2>&1');
    assert_true($out === "$method:.env.cum1true", "phpdotenv $label fallback ($out)");
}

// --- Minor fixes ---
file_put_contents("$proj/configs/php8.5/php.ini", "auto_prepend_file = /opt/xhprof.php\nauto_prepend_file = /var/scripts/php/env-prepend.php\n");
assert_true($tools->envFileInfo('/var/www/source/shop/public', 'php-8.5')['prepend_conflict'] === true, 'conflict when an earlier auto_prepend_file is set');
file_put_contents("$proj/configs/php8.5/php.ini", "memory_limit=1G\n");
assert_true($tools->envFileInfo('/var/www/source/shop/public', 'php-8.5')['prepend_conflict'] === true, 'conflict when manager line missing');
file_put_contents("$proj/configs/php8.5/php.ini", "auto_prepend_file =\nauto_prepend_file = /var/scripts/php/env-prepend.php\n");
assert_true($tools->envFileInfo('/var/www/source/shop/public', 'php-8.5')['prepend_conflict'] === false, 'empty extra line is no conflict');

$conf = $cron->render('abcdef012345', '/var/www/source/shop/ ', 'php artisan schedule:run', 1, '/var/www/source/shop/.env.cum1');
assert_true($cron->parse($conf)['directory'] === '/var/www/source/shop' && $cron->parse($conf)['env_file'] === '/var/www/source/shop/.env.cum1', 'cron normalizes trailing slash/space');

$v = $envCfg->validate(['server_path' => '/srv/app/public'] + $base + ['env_file' => '.env.cum1'], []);
assert_true(($v['errors']['env_file']['key'] ?? '') === 'validation.env_file_outside_source', 'env_file needs a /var/www/source path');
