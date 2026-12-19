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

use Manager\Http\HttpException;
use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\DockerConnection;
use Manager\Models\DoctorReport;
use Manager\Models\PhpExtensionBuildConfig;
use Manager\Models\ProjectCatalog;
use Manager\Models\ProjectWizard;
use Manager\Models\WorkspaceStore;
use Manager\Support\ActivityClassifier;
use Manager\Support\ActivityLog;
use Manager\Support\ActivitySanitizer;
use Manager\Support\ConfigHistory;
use Manager\Support\DockerExec;
use Manager\Support\DockerLiveState;
use Manager\Models\ComposerLibrary;
use Manager\Models\ContainerStats;
use Manager\Models\DataConvert;
use Manager\Models\EnvConfig;
use Manager\Models\HostsSync;
use Manager\Models\ComposeFileParser;
use Manager\Models\DockerDisk;
use Manager\Models\PhpXdebug;
use Manager\Models\SiteCron;
use Manager\Models\DnsConfig;
use Manager\Models\DnsRecords;
use Manager\Models\SiteHealth;
use Manager\Models\SslTrust;
use Manager\Models\ComposeFileRuntime;
use Manager\Models\ComposeInclude;
use Manager\Models\InfraCompose;
use Manager\Models\InfraRuntime;
use Manager\Models\NginxManagement;
use Manager\Support\ComposeJobs;
use Manager\Support\ExtensionJobs;
use Manager\Support\ExtensionManifest;
use Manager\Support\ExtensionReplay;
use Manager\Support\JobLock;
use Manager\Models\PhpExtensionCatalog;
use Manager\Models\PhpIniEditor;
use Manager\Models\PhpRuntime;
use Manager\Models\PhpVersionId;
use Manager\Models\SupervisorRuntime;

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    echo "OK: $msg\n";
}

$editor = new PhpIniEditor('/tmp');

$sample = "extension=sockets.so;\n;extension=imagick.so;\nmemory_limit=1024M\n";
assert_true($editor->extensionLineStatus($sample, 'sockets') === 'active', 'sockets active');
assert_true($editor->extensionLineStatus($sample, 'imagick') === 'commented', 'imagick commented');
assert_true($editor->extensionLineStatus($sample, 'redis') === 'absent', 'redis absent');

$enabled = $editor->toggleExtensionContent($sample, 'imagick', true);
assert_true($editor->extensionLineStatus($enabled, 'imagick') === 'active', 'enable imagick');
$disabled = $editor->toggleExtensionContent($enabled, 'imagick', false);
assert_true($editor->extensionLineStatus($disabled, 'imagick') === 'commented', 'disable imagick');
$withRedis = $editor->toggleExtensionContent($sample, 'redis', true);
assert_true(str_contains($withRedis, 'extension=redis.so'), 'append redis');

assert_true(PhpIniEditor::relativePath('php-8.5') === 'configs/php8.5/php.ini', 'path 8.5');
assert_true(PhpIniEditor::relativePath('php-8.2') === 'configs/php8/php.ini', 'path 8.2');
assert_true(PhpIniEditor::relativePath('php-8.1') === 'configs/php8.1/php.ini', 'path 8.1');
assert_true(PhpIniEditor::relativePath('php-8.0') === 'configs/php8.0/php.ini', 'path 8.0');
assert_true(PhpIniEditor::relativePath('php-7.4') === 'configs/php7.4/php.ini', 'path 7.4');

$modules = ['Core', 'redis', 'sockets'];
$ini = "extension=sockets.so;\n;extension=imagick.so;\n";
$entries = PhpExtensionCatalog::entries('php-8.2', $modules, $ini);
$byName = [];
foreach ($entries as $e) {
    $byName[$e['name']] = $e['status'];
}
assert_true($byName['redis'] === 'loaded', 'redis loaded');
assert_true($byName['imagick'] === 'disabled_in_ini', 'imagick disabled_in_ini');
assert_true($byName['mongodb'] === 'available_to_install', 'mongodb available');
$iniByName = array_column($entries, 'ini', 'name');
assert_true(($iniByName['sockets'] ?? '') === 'active' && ($iniByName['redis'] ?? '') === 'absent' && ($iniByName['imagick'] ?? '') === 'commented', 'extension ini line reported for on/off chips');
assert_true($editor->extensionLineStatus($editor->toggleExtensionContent($ini, 'sockets', false), 'sockets') === 'commented', 'disable sockets comments its line');

$iniActive = "extension=imagick.so;\n";
$entriesActive = PhpExtensionCatalog::entries('php-8.2', ['Core'], $iniActive);
$byActive = [];
foreach ($entriesActive as $e) {
    $byActive[$e['name']] = $e['status'];
}
assert_true($byActive['imagick'] === 'enabled_in_ini', 'imagick enabled_in_ini');

$entriesOpcache = PhpExtensionCatalog::entries('php-8.5', ['Core', 'Zend OPcache'], '');
$byOpcache = [];
foreach ($entriesOpcache as $e) {
    $byOpcache[$e['name']] = $e['status'];
}
assert_true(($byOpcache['opcache'] ?? '') === 'loaded', 'Zend OPcache maps to loaded opcache');

$removed = $editor->removeExtensionContent("extension=foo.so;\n;extension=imagick.so;\nmemory_limit=1G\n", 'imagick');
assert_true($editor->extensionLineStatus($removed, 'imagick') === 'absent', 'remove imagick lines');
assert_true(str_contains($removed, 'extension=foo.so'), 'keep redis line');

assert_true(PhpExtensionCatalog::isCurated('redis'), 'curated redis');
assert_true(PhpExtensionCatalog::isCurated('pdo_pgsql'), 'curated pdo_pgsql');
assert_true(!PhpExtensionCatalog::isCurated('foobar'), 'not curated foobar');
assert_true(PhpExtensionCatalog::isValidName('gd'), 'valid gd');
assert_true(PhpExtensionCatalog::isValidName('pdo_mysql'), 'valid pdo_mysql');
assert_true(!PhpExtensionCatalog::isValidName('PDO'), 'invalid uppercase');
assert_true(!PhpExtensionCatalog::isValidName('1gd'), 'invalid leading digit');

$customEntries = PhpExtensionCatalog::entries('php-8.2', ['Core', 'yaml'], '', ['yaml']);
$byCustom = [];
foreach ($customEntries as $e) {
    $byCustom[$e['name']] = $e['status'];
}
assert_true(($byCustom['yaml'] ?? '') === 'loaded', 'custom yaml loaded');
assert_true(($byCustom['redis'] ?? '') === 'available_to_install', 'curated still listed');

assert_true(PhpVersionId::defaultService() === 'php-8.5', 'default service');
assert_true(PhpVersionId::supervisorService('php-8.5') === 'supervisor-8.5', 'default supervisor service');
assert_true(PhpVersionId::supervisorContainer('php-8.5') === 'supervisor85_container', 'default supervisor container');
assert_true(PhpVersionId::supervisorConfDir('php-8.5') === 'configs/supervisor.d/php8.5', 'default supervisor conf dir');
assert_true(PhpVersionId::supervisorService('php-8.2') === 'supervisor-8.2', '8.2 supervisor service');
assert_true(PhpVersionId::supervisorConfDir('php-8.2') === 'configs/supervisor.d/php8.2', '8.2 supervisor conf dir');
assert_true(PhpVersionId::supervisorConfDir('php-8.1') === 'configs/supervisor.d/php8.1', '8.1 supervisor conf dir');
assert_true(PhpVersionId::supervisorService('php-8.1') === 'supervisor-8.1', '8.1 supervisor service');
assert_true(PhpVersionId::supervisorContainer('php-8.1') === 'supervisor81_container', '8.1 supervisor container');
assert_true(PhpVersionId::phpServiceFromSupervisor('supervisor') === 'php-8.5', 'legacy supervisor → php-8.5');
assert_true(PhpVersionId::phpServiceFromSupervisor('supervisor-8.5') === 'php-8.5', 'supervisor-8.5 → php-8.5');
assert_true(PhpVersionId::phpServiceFromSupervisor('supervisor-8.1') === 'php-8.1', 'supervisor-8.1 → php-8.1');
assert_true(PhpVersionId::isValidSupervisorService('supervisor'), 'valid supervisor');
assert_true(PhpVersionId::isValidSupervisorService('supervisor-8.2.33-alpine'), 'valid alpine supervisor');

use Manager\Support\ControllerRequests;

$staleDir = sys_get_temp_dir() . '/mgr-req-stale-' . bin2hex(random_bytes(4));
mkdir($staleDir, 0775, true);
$staleFile = $staleDir . '/abc__nginx__start.json';
file_put_contents($staleFile, "{}\n");
touch($staleFile, time() - 7200);
assert_true(ControllerRequests::hasBlocking($staleDir, 'nginx', ['start']) === false, 'stale nginx request purged');
assert_true(!is_file($staleFile), 'stale request file removed');
$freshFile = $staleDir . '/def__nginx__start.json';
file_put_contents($freshFile, "{}\n");
assert_true(ControllerRequests::hasBlocking($staleDir, 'nginx', ['start']) === true, 'fresh nginx request blocks');
@unlink($freshFile);
$extReq = $staleDir . '/aaa__php-8.5__install-ext-opcache.json';
file_put_contents($extReq, "{}\n");
assert_true(
    ControllerRequests::hasBlocking($staleDir, 'php-8.5', ['install-ext', 'uninstall-ext']) === true,
    'install-ext-opcache request blocks',
);
$unextReq = $staleDir . '/bbb__php-8.5__uninstall-ext-redis.json';
file_put_contents($unextReq, "{}\n");
assert_true(
    ControllerRequests::hasBlocking($staleDir, 'php-8.5', ['install-ext', 'uninstall-ext']) === true,
    'uninstall-ext-redis request blocks',
);
@unlink($extReq);
@unlink($unextReq);
@rmdir($staleDir);

$infraTargets = InfraRuntime::targets();
assert_true(isset($infraTargets['mysql'], $infraTargets['postgres'], $infraTargets['redis'], $infraTargets['rabbitmq'], $infraTargets['kafka'], $infraTargets['mailpit'], $infraTargets['minio']), 'infra targets');
assert_true($infraTargets['mysql']['profile'] === 'mysql', 'mysql profile');
assert_true($infraTargets['postgres']['profile'] === 'postgres', 'postgres profile');
assert_true($infraTargets['postgres']['container'] === 'postgres_container', 'postgres container');
assert_true($infraTargets['postgres']['compose_file'] === 'compose/postgres.yml', 'postgres compose file');
assert_true($infraTargets['redis']['container'] === 'redis_container', 'redis container');
assert_true($infraTargets['mysql']['compose_file'] === 'compose/mysql.yml', 'mysql compose file');
assert_true(str_contains($infraTargets['rabbitmq']['create_command'], '--profile rabbitmq'), 'rabbitmq create cmd');
assert_true($infraTargets['kafka']['profile'] === 'kafka', 'kafka profile');
assert_true($infraTargets['kafka']['container'] === 'kafka_container', 'kafka container');
assert_true($infraTargets['kafka']['compose_file'] === 'compose/kafka.yml', 'kafka compose file');
assert_true($infraTargets['mailpit']['profile'] === 'mailpit', 'mailpit profile');
assert_true($infraTargets['mailpit']['container'] === 'mailpit_container', 'mailpit container');
assert_true($infraTargets['mailpit']['compose_file'] === 'compose/mailpit.yml', 'mailpit compose file');
assert_true($infraTargets['minio']['profile'] === 'minio', 'minio profile');
assert_true($infraTargets['minio']['container'] === 'minio_container', 'minio container');
assert_true($infraTargets['minio']['compose_file'] === 'compose/minio.yml', 'minio compose file');

$jobs = new ComposeJobs(
    static fn (): string => 'helper-test',
    static fn (string $id): array => ['State' => ['Running' => true, 'Status' => 'running']],
    static function (string $id): void {},
);
$extensions = new ExtensionJobs(
    static fn (string $container, string $action, string $extension): string => 'exec-test',
    static fn (string $id): array => ['Running' => true, 'ExitCode' => 0],
);

$infraTmp = sys_get_temp_dir() . '/infra-runtime-' . bin2hex(random_bytes(4));
mkdir($infraTmp . '/requests', 0775, true);
mkdir($infraTmp . '/status', 0775, true);
$infra = new InfraRuntime($infraTmp, $jobs);
$statuses = $infra->statuses();
$mysqlState = $statuses['mysql']['state'] ?? '';
assert_true(
    in_array($mysqlState, ['not_created', 'running', 'stopped'], true),
    'mysql default state from files or live docker',
);
$requestId = $infra->request('mysql', 'create');
assert_true(strlen($requestId) === 32, 'infra request id');
assert_true($infra->hasBlockingRequests('mysql'), 'mysql has blocking create');
$busyStatuses = $infra->statuses();
assert_true(($busyStatuses['mysql']['state'] ?? '') === 'busy', 'mysql busy while queued');

$composeProj = sys_get_temp_dir() . '/infra-compose-' . bin2hex(random_bytes(4));
mkdir($composeProj . '/compose', 0775, true);
file_put_contents($composeProj . '/compose/mysql.yml', "services:\n  mysql:\n    image: mysql:8\n");
$compose = new InfraCompose($composeProj);
$read = $compose->read('mysql');
assert_true(($read['relative_path'] ?? '') === 'compose/mysql.yml', 'compose relative path');
assert_true(str_contains($read['content'] ?? '', 'mysql:8'), 'compose read content');
$written = $compose->write('mysql', "services:\n  mysql:\n    image: mysql:8.4\n");
assert_true(($written['size'] ?? 0) > 10, 'compose write size');
assert_true(str_contains((string) file_get_contents($composeProj . '/compose/mysql.yml'), 'mysql:8.4'), 'compose file updated');
$created = $compose->writeFile('custom.yml', "services:\n  custom:\n    image: alpine\n", true);
assert_true(($created['name'] ?? '') === 'custom.yml', 'compose create custom');
file_put_contents($composeProj . '/compose/php-8.5.yml', "services:\n  php-8.5: {}\n");
$list = $compose->list();
assert_true(count($list) >= 2, 'compose list has files');
$listedNames = array_column($list, 'name');
assert_true(!in_array('php-8.5.yml', $listedNames, true), 'php compose hidden from services list');
assert_true(in_array('mysql.yml', $listedNames, true), 'mysql compose listed');
$phpList = $compose->list('php');
$phpListedNames = array_column($phpList, 'name');
assert_true(in_array('php-8.5.yml', $phpListedNames, true), 'php compose listed with scope=php');
assert_true(!in_array('mysql.yml', $phpListedNames, true), 'mysql hidden from php scope list');
assert_true($compose->isCoreFile('mysql.yml'), 'mysql is core');
assert_true($compose->isCoreFile('postgres.yml'), 'postgres is core');
assert_true($compose->isCoreFile('kafka.yml'), 'kafka is core');
assert_true($compose->isCoreFile('mailpit.yml'), 'mailpit is core');
assert_true($compose->isCoreFile('minio.yml'), 'minio is core');

$composerError = static function (callable $fn): string {
    try {
        $fn();
    } catch (HttpException $e) {
        return $e->errorKey();
    }

    return '';
};
assert_true(ComposerLibrary::parseReleases('{"stable":[{"version":"2.11.2","min-php":70205,"lts":false},{"version":"2.2.32","min-php":50300,"lts":true}]}')[1] === ['key' => 'lts', 'version' => '2.2.32', 'min_php' => 50300], 'composer releases parsed');
assert_true(ComposerLibrary::parseReleases('not json') === [], 'composer bad releases json');
assert_true(ComposerLibrary::phpVersionId('php-7.4') === 70499, 'composer php version id');

$libRoot = sys_get_temp_dir() . '/mgr-composer-lib-' . bin2hex(random_bytes(4));
$pharBody = "<?php echo 'fake';";
$libHttp = [
    'https://getcomposer.org/versions' => '{"stable":[{"version":"2.11.2","min-php":80100,"lts":false},{"version":"2.2.32","min-php":50300,"lts":true}]}',
    'https://getcomposer.org/download/2.11.2/composer.phar' => $pharBody,
    'https://getcomposer.org/download/2.11.2/composer.phar.sha256sum' => hash('sha256', $pharBody) . "  composer.phar\n",
    'https://getcomposer.org/download/2.2.32/composer.phar' => $pharBody,
    'https://getcomposer.org/download/2.2.32/composer.phar.sha256sum' => hash('sha256', 'other') . "  composer.phar\n",
];
$libFetch = static function (string $url) use (&$libHttp): ?string {
    return $libHttp[$url] ?? null;
};
$libTargets = static fn (): array => ['php-8.2' => 'php8.2_container', 'php-7.4' => 'php7.4_container'];
$lib = new ComposerLibrary($libRoot, $libFetch, $libTargets, static fn (string $container): bool => $container === 'php8.2_container');

assert_true($lib->download('latest') === '2.11.2', 'composer download latest resolves version');
assert_true(is_file($libRoot . '/versions/2.11.2/composer.phar'), 'composer phar stored');
assert_true(array_column($lib->versions(), 'version') === ['2.11.2'], 'composer versions listed');
assert_true($composerError(static fn () => $lib->download('lts')) === 'composer.checksum_mismatch', 'composer bad checksum refused');
assert_true(!is_dir($libRoot . '/versions/2.2.32'), 'composer bad checksum leaves nothing');
assert_true($composerError(static fn () => $lib->download('3.0.0')) === 'composer.download_failed', 'composer network failure');
assert_true($composerError(static fn () => $lib->download('x;rm')) === 'composer.invalid_version', 'composer invalid version');

assert_true($composerError(static fn () => $lib->assign('php-8.2', '9.9.9')) === 'composer.version_missing', 'composer assign needs downloaded version');
assert_true($composerError(static fn () => $lib->assign('php-7.4', '2.11.2')) === 'composer.unsupported_php', 'composer assign respects min php');
assert_true($composerError(static fn () => $lib->assign('../etc', '2.11.2')) === 'composer.invalid_target', 'composer assign rejects bad target');
$lib->assign('php-8.2', '2.11.2');
assert_true(trim((string) file_get_contents($libRoot . '/assigned/php-8.2')) === '2.11.2', 'composer assignment file written');
assert_true($composerError(static fn () => $lib->remove('2.11.2')) === 'composer.version_in_use', 'composer cannot remove assigned version');

$libShown = $lib->show();
$rows = array_column($libShown['targets'], null, 'service');
assert_true(array_keys($rows) === ['php-7.4', 'php-8.2'], 'composer targets sorted by php version');
assert_true($rows['php-8.2']['version'] === '2.11.2' && $rows['php-8.2']['effective'] === '2.11.2', 'composer service assignment effective');
assert_true($rows['php-7.4']['version'] === null && $rows['php-7.4']['effective'] === null, 'composer unassigned uses image');
assert_true($rows['php-8.2']['mounted'] === true && $rows['php-7.4']['mounted'] === false, 'composer mount state reported');
assert_true($libShown['versions'][0]['assigned_to'] === ['php-8.2'], 'composer version lists its targets');

$libHttp['https://getcomposer.org/download/2.2.32/composer.phar.sha256sum'] = hash('sha256', $pharBody) . "  composer.phar\n";
(new ComposerLibrary($libRoot . '-fresh', $libFetch, $libTargets, static fn (): bool => true))->download('lts');
$lib->download('2.2.32');
$lib->assign('default', '2.2.32');
$rows = array_column($lib->show()['targets'], null, 'service');
assert_true($rows['php-7.4']['effective'] === '2.2.32', 'composer default applies to unassigned php');
$lib->assign('php-8.2', null);
assert_true(!is_file($libRoot . '/assigned/php-8.2'), 'composer unassign removes file');
$lib->assign('default', null);
$lib->remove('2.11.2');
assert_true(!is_dir($libRoot . '/versions/2.11.2'), 'composer remove deletes version');
assert_true($composerError(static fn () => $lib->download("2.11.2\n")) === 'composer.invalid_version', 'composer version with trailing newline refused');
assert_true($composerError(static fn () => $lib->assign("php-8.2\n", '2.2.32')) === 'composer.invalid_target', 'composer target with trailing newline refused');
// An assignment left behind by a removed PHP version must not lock that Composer version.
file_put_contents($libRoot . '/assigned/php-8.6', "2.2.32\n");
assert_true($lib->versions()[0]['assigned_to'] === [], 'composer ignores assignment of uninstalled php');
$lib->remove('2.2.32');
assert_true(!is_dir($libRoot . '/versions/2.2.32'), 'composer removes version held only by uninstalled php');
// Containers that do not exist yet are not "needs recreate".
$noContainer = new ComposerLibrary($libRoot, $libFetch, $libTargets, static fn (string $container): ?bool => $container === 'php8.2_container' ? true : null);
$rows = array_column($noContainer->show()['targets'], null, 'service');
assert_true($rows['php-7.4']['mounted'] === null && $rows['php-8.2']['mounted'] === true, 'composer mount unknown for missing container');
$composerErrorParams = static function (callable $fn): array {
    try {
        $fn();
    } catch (HttpException $e) {
        return [$e->errorKey(), $e->parameters()];
    }

    return ['', []];
};
// No feed: the error still names what was asked for.
$noFeed = new ComposerLibrary(sys_get_temp_dir() . '/mgr-composer-nofeed-' . bin2hex(random_bytes(4)), static fn (): ?string => null, $libTargets, static fn (): bool => true);
assert_true($composerErrorParams(static fn () => $noFeed->download('latest')) === ['composer.download_failed', ['version' => 'latest']], 'composer missing feed error names the choice');
// Removing a version that is not there is an error, not a silent success.
assert_true($composerError(static fn () => $lib->remove('7.7.7')) === 'composer.version_missing', 'composer remove missing version errors');
// A minor-only service means "latest patch of that minor" (Docker tags), so 7.2 runs Composer 2.x (min-php 70205).
assert_true(ComposerLibrary::phpVersionId('php-7.2') === 70299 && ComposerLibrary::phpVersionId('php-8.2.5') === 80205, 'composer php version id keeps the patch');
// A phar without its meta.json (interrupted write) is not offered nor used.
mkdir($libRoot . '/versions/3.3.3', 0775, true);
file_put_contents($libRoot . '/versions/3.3.3/composer.phar', 'trunc');
assert_true(!in_array('3.3.3', array_column($lib->versions(), 'version'), true), 'composer half-written version hidden');
assert_true($composerError(static fn () => $lib->assign('php-8.2', '3.3.3')) === 'composer.version_missing', 'composer half-written version not assignable');
// A re-download drops meta.json before touching the phar, and the written file is verified.
$lib->download('2.11.2');
assert_true(is_file($libRoot . '/versions/2.11.2/meta.json'), 'composer meta written after phar');
// Feed calls use a short timeout; only the phar download waits longer.
$timeouts = [];
(new ComposerLibrary(sys_get_temp_dir() . '/mgr-composer-to2-' . bin2hex(random_bytes(4)), static function (string $url, int $timeout) use (&$timeouts): ?string {
    $timeouts[$url] = $timeout;

    return null;
}, $libTargets, static fn (): bool => true))->show();
assert_true(($timeouts['https://getcomposer.org/versions'] ?? 0) === 4, 'composer feed uses short timeout');
assert_true($compose->isProtectedFile('php-8.1.yml'), 'php compose protected');
try {
    $compose->deleteFile('mysql.yml');
    assert_true(false, 'core compose protected');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'services.compose_core_protected', 'core compose protected');
}
$compose->deleteFile('custom.yml');
assert_true(!is_file($composeProj . '/compose/custom.yml'), 'custom compose deleted');
$mysqlCtx = $compose->actionContextForFile('mysql.yml');
assert_true(($mysqlCtx['runtime'] ?? '') === 'infra', 'mysql compose runtime');
assert_true(($mysqlCtx['service'] ?? '') === 'mysql', 'mysql compose service');
assert_true(($mysqlCtx['pull_recreate'] ?? false) === true, 'mysql compose pull recreate');
$postgresInfraCtx = $compose->actionContextForFile('postgres.yml');
assert_true(($postgresInfraCtx['runtime'] ?? '') === 'infra', 'postgres compose runtime');
assert_true(($postgresInfraCtx['service'] ?? '') === 'postgres', 'postgres compose service');
assert_true(($postgresInfraCtx['pull_recreate'] ?? false) === true, 'postgres compose pull recreate');
file_put_contents($composeProj . '/compose/php-8.5.yml', "services:\n  php-8.5: {}\n");
$phpCtx = $compose->actionContextForFile('php-8.5.yml');
assert_true(($phpCtx['runtime'] ?? '') === 'php', 'php compose runtime');
assert_true(($phpCtx['service'] ?? '') === 'php-8.5', 'php compose service');
assert_true(($phpCtx['pull_recreate'] ?? true) === false, 'php compose no pull recreate');
assert_true($compose->actionContextForFile('custom.yml') === null, 'custom compose no runtime');
$kafkaYaml = <<<'YAML'
services:
  kafka:
    profiles: ["kafka"]
    image: apache/kafka:latest
    container_name: kafka_container
YAML;
$parsed = ComposeFileParser::services($kafkaYaml);
assert_true(($parsed[0]['name'] ?? '') === 'kafka', 'parser service name');
assert_true(($parsed[0]['has_build'] ?? true) === false, 'image-only service has no build');
$buildYaml = <<<'YAML'
services:
  app:
    profiles: ["app"]
    build:
      context: .
    container_name: app_container
YAML;
$built = ComposeFileParser::services($buildYaml);
assert_true(($built[0]['has_build'] ?? false) === true, 'build-only service needs build');
$bothYaml = <<<'YAML'
services:
  mysql:
    image: mysql:8
    build:
      context: .
YAML;
$both = ComposeFileParser::services($bothYaml);
assert_true(($both[0]['has_build'] ?? true) === false, 'image plus build uses pull not build button');
assert_true(($parsed[0]['profile'] ?? '') === 'kafka', 'parser profile');
assert_true(array_key_exists('dockerfile', $parsed[0]) && $parsed[0]['dockerfile'] === null, 'image-only service has no dockerfile');
assert_true(($built[0]['dockerfile'] ?? '') === './Dockerfile', 'build context defaults dockerfile');
$phpBuild = ComposeFileParser::services("services:\n  php-8.3:\n    build:\n      context: ./docker_files\n      dockerfile: php8.3.Dockerfile\n    image: devcove-local:php-8.3\n    container_name: php8.3_container\n");
assert_true(($phpBuild[0]['dockerfile'] ?? '') === './docker_files/php8.3.Dockerfile', 'dockerfile joined to context');
assert_true(\Manager\Models\SiteTools::isEnvName('.env') && \Manager\Models\SiteTools::isEnvName('.env.testing') && \Manager\Models\SiteTools::isEnvName('.env.local.backup'), 'env file names accepted');
assert_true(!\Manager\Models\SiteTools::isEnvName('.envrc') && !\Manager\Models\SiteTools::isEnvName('.env/../x') && !\Manager\Models\SiteTools::isEnvName('.env.') && !\Manager\Models\SiteTools::isEnvName('a.env'), 'env file names rejected');
$df = DockerDisk::summarize([
    'LayersSize' => 900,
    'Images' => [
        ['RepoTags' => ['devcove-local:php-8.2'], 'Size' => 500, 'SharedSize' => 100, 'Containers' => 1],
        ['RepoTags' => ['<none>:<none>'], 'Size' => 300, 'SharedSize' => 100, 'Containers' => 0],
        ['RepoTags' => [], 'Size' => 50, 'SharedSize' => -1, 'Containers' => 0],
        ['RepoTags' => [], 'Size' => 70, 'SharedSize' => 0, 'Containers' => 1],
    ],
    'Volumes' => [['UsageData' => ['Size' => -1]], ['UsageData' => ['Size' => 40]]],
    'BuildCache' => [['Size' => 10, 'InUse' => false, 'Shared' => false], ['Size' => 5, 'InUse' => true, 'Shared' => false]],
]);
assert_true($df['images']['dangling_count'] === 2 && $df['images']['dangling_size'] === 250, 'disk usage counts dangling images without shared layers');
assert_true($df['volumes']['size'] === 40 && $df['build_cache']['reclaimable'] === 10 && $df['build_cache']['size'] === 15, 'disk usage volumes and build cache');
$shortBuild = ComposeFileParser::services("services:\n  app:\n    build: ./app\n    container_name: app\n");
assert_true(($shortBuild[0]['dockerfile'] ?? '') === './app/Dockerfile', 'short build form dockerfile');
assert_true(($parsed[0]['container'] ?? '') === 'kafka_container', 'parser container');
$withNetworks = <<<'YAML'
services:
  kafka:
    profiles: ["kafka"]
    image: apache/kafka:latest
    container_name: kafka_container

networks:
  app-network:
    driver: bridge
YAML;
$parsedNetworks = ComposeFileParser::services($withNetworks);
assert_true(count($parsedNetworks) === 1, 'parser ignores networks section');
assert_true(($parsedNetworks[0]['name'] ?? '') === 'kafka', 'parser networks section service name');
$minioYaml = <<<'YAML'
services:
  minio:
    profiles: ["minio"]
    image: minio/minio:latest
    container_name: minio_container
YAML;
$customYaml = <<<'YAML'
services:
  meilisearch:
    profiles: ["meilisearch"]
    image: getmeili/meilisearch:latest
    container_name: meilisearch_container
YAML;
$customCtx = (new InfraCompose($composeProj))->actionContextForFile('meilisearch.yml', $customYaml);
assert_true(($customCtx['runtime'] ?? '') === 'compose', 'custom compose runtime');
assert_true(($customCtx['has_build'] ?? true) === false, 'custom compose no build');
$kafkaInfraCtx = (new InfraCompose($composeProj))->actionContextForFile('kafka.yml');
assert_true(($kafkaInfraCtx['runtime'] ?? '') === 'infra', 'kafka compose runtime');
assert_true(($kafkaInfraCtx['service'] ?? '') === 'kafka', 'kafka compose service');
assert_true(($kafkaInfraCtx['pull_recreate'] ?? false) === true, 'kafka compose pull recreate');
$mailpitInfraCtx = (new InfraCompose($composeProj))->actionContextForFile('mailpit.yml');
assert_true(($mailpitInfraCtx['runtime'] ?? '') === 'infra', 'mailpit compose runtime');
assert_true(($mailpitInfraCtx['service'] ?? '') === 'mailpit', 'mailpit compose service');
assert_true(($mailpitInfraCtx['pull_recreate'] ?? false) === true, 'mailpit compose pull recreate');
$minioInfraCtx = (new InfraCompose($composeProj))->actionContextForFile('minio.yml', $minioYaml);
assert_true(($minioInfraCtx['runtime'] ?? '') === 'infra', 'minio compose runtime');
assert_true(($minioInfraCtx['service'] ?? '') === 'minio', 'minio compose service');
assert_true(($minioInfraCtx['pull_recreate'] ?? false) === true, 'minio compose pull recreate');
file_put_contents($composeProj . '/compose/meilisearch.yml', $customYaml);
$composeProjDocker = sys_get_temp_dir() . '/compose-include-' . bin2hex(random_bytes(4));
mkdir($composeProjDocker . '/compose', 0775, true);
file_put_contents(
    $composeProjDocker . '/docker-compose.yml',
    "include:\n  - path: compose/redis.yml\n    project_directory: .\n\nservices: {}\n",
);
$composeInclude = new ComposeInclude($composeProjDocker);
$composeInclude->ensureIncluded('meilisearch.yml');
assert_true($composeInclude->isIncluded('meilisearch.yml'), 'meilisearch included in docker-compose');
$composeBase = sys_get_temp_dir() . '/compose-job-' . bin2hex(random_bytes(4));
mkdir($composeBase . '/status', 0775, true);
$composeFileRuntime = new ComposeFileRuntime($composeBase, $composeProj, $jobs);
$composeReq = $composeFileRuntime->request('meilisearch.yml', 'create');
assert_true(strlen($composeReq) === 32, 'compose file create request id');
assert_true($composeFileRuntime->hasBlockingRequests('meilisearch.yml'), 'compose file blocking create');

$logDir = $composeBase . '/status';
file_put_contents($logDir . '/compose-file__meilisearch.yml.last-create.log', "create ok\n");
file_put_contents(
    $logDir . '/compose-file__meilisearch.yml.json',
    '{"compose_file":"meilisearch.yml","queue_key":"compose-file__meilisearch.yml","state":"error","message_key":"php_controller.action_failed","request_id":"a","updated_at":"2026-08-28T10:00:00Z"}' . "\n",
);
$actionLogs = $composeFileRuntime->actionLogs('meilisearch.yml');
assert_true(($actionLogs['state'] ?? '') === 'error', 'compose action logs state');
assert_true(str_contains((string) ($actionLogs['content'] ?? ''), 'create ok'), 'compose action logs content');
$pullBase = sys_get_temp_dir() . '/pull-job-' . bin2hex(random_bytes(4));
mkdir($pullBase . '/status', 0775, true);
$pullId = (new InfraRuntime($pullBase, $jobs))->request('redis', 'pull-recreate');
assert_true(strlen($pullId) === 32, 'pull-recreate request id');
assert_true((new InfraRuntime($pullBase, $jobs))->hasBlockingRequests('redis'), 'redis blocking pull-recreate');
try {
    (new InfraRuntime($infraTmp, $jobs))->request('redis', 'pull-recreate');
    assert_true(false, 'second compose must be busy');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.busy', 'compose lock is exclusive');
}
try {
    (new InfraRuntime($infraTmp, $jobs))->request('rabbitmq', 'delete');
    assert_true(false, 'delete must use deleteContainer');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'services.invalid_action', 'delete not queued');
}
try {
    (new InfraRuntime($infraTmp, $jobs))->request('rabbitmq', 'delete-image');
    assert_true(false, 'delete-image must use deleteImage');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'services.invalid_action', 'delete-image not queued');
}

$parsedImage = ComposeFileParser::services("services:\n  mysql:\n    image: mysql:8.4\n");
assert_true(($parsedImage[0]['image'] ?? '') === 'mysql:8.4', 'compose parser image field');
$parsedInterpolated = ComposeFileParser::services("services:\n  mysql:\n    image: \${DEVCOVE_IMAGE_REPO:-ghcr.io/hailong289/devcove}:mysql\n");
assert_true(($parsedInterpolated[0]['image'] ?? '') === 'ghcr.io/hailong289/devcove:mysql', 'compose parser interpolates image default');
$envTmp = sys_get_temp_dir() . '/mpd-interp-' . uniqid('', true) . '.env';
file_put_contents($envTmp, "DEVCOVE_IMAGE_REPO=devcove-local\n");
assert_true(
    ComposeFileParser::interpolateEnv('${DEVCOVE_IMAGE_REPO:-ghcr.io/hailong289/devcove}:mysql', $envTmp) === 'devcove-local:mysql',
    'compose parser interpolates image from .env',
);
@unlink($envTmp);
$infraTargets = InfraRuntime::targets();
assert_true(array_key_exists('image', $infraTargets['mysql'] ?? []), 'infra targets image key');
assert_true(array_key_exists('image_present', $infraTargets['mysql'] ?? []), 'infra targets image_present key');
assert_true(
    \Manager\Support\DockerImageIndex::listed('mysql:8.4', ['mysql:8.4', 'redis:7']),
    'image index matches repo tag',
);
assert_true(
    \Manager\Support\DockerImageIndex::listed('docker.io/library/mysql:8.4', ['mysql:8.4']),
    'image index strips docker.io library prefix',
);
assert_true(
    \Manager\Support\DockerImageIndex::listed('mysql', ['mysql:latest']) === true,
    'image index defaults bare name to latest',
);
assert_true(
    \Manager\Support\DockerImageIndex::listed('mysql:8.0', ['mysql:8.4']) === false,
    'image index rejects a different tag',
);
assert_true(\Manager\Support\DockerImageIndex::normalize('docker.io/library/redis') === 'redis:latest', 'normalize library image');

$frame = pack('C', 1) . "\0\0\0" . pack('N', 5) . 'hello';
assert_true(\Manager\Support\DockerExec::decodeLogStream($frame) === 'hello', 'decode multiplexed docker logs');
assert_true(\Manager\Support\DockerExec::decodeLogStream("plain\nlog") === "plain\nlog", 'decode raw docker logs');
$mysqlLogs = (new InfraRuntime($infraTmp))->logs('mysql', 50);
assert_true(($mysqlLogs['service'] ?? '') === 'mysql', 'infra logs service');
assert_true(($mysqlLogs['container'] ?? '') === 'mysql_container', 'infra logs container');
assert_true(array_key_exists('available', $mysqlLogs), 'infra logs available key');
try {
    (new InfraRuntime($infraTmp))->logs('nope');
    assert_true(false, 'invalid infra logs service');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'services.invalid_service', 'invalid infra logs service');
}

$phpLogs = (new PhpRuntime())->logs('php-8.5', 50);
assert_true(($phpLogs['service'] ?? '') === 'php-8.5', 'php logs service');
assert_true(($phpLogs['container'] ?? '') === 'php8.5_container', 'php logs container');
assert_true(array_key_exists('available', $phpLogs), 'php logs available key');
try {
    (new PhpRuntime())->logs('nope');
    assert_true(false, 'invalid php logs service');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.invalid_service', 'invalid php logs service');
}

use Manager\Models\TerminalSession;
use Manager\Support\Config;

$allowed = TerminalSession::allowedPhpContainers(Config::projectPath());
assert_true(isset($allowed['php8.5_container']), 'default php container allowlisted');
assert_true(!isset($allowed['nginx_container']), 'nginx not allowlisted');

assert_true(
    TerminalSession::projectDirFromServerPath('/var/www/source/spa-fnb-retail/public')
        === '/var/www/source/spa-fnb-retail',
    'terminal cwd strips /public',
);
assert_true(
    TerminalSession::projectDirFromServerPath('/var/www/source/posapp-yii-backend/web')
        === '/var/www/source/posapp-yii-backend',
    'terminal cwd strips /web',
);
assert_true(
    TerminalSession::projectDirFromServerPath('/var/www/source/app/webroot')
        === '/var/www/source/app',
    'terminal cwd strips /webroot',
);
assert_true(
    TerminalSession::projectDirFromServerPath('/tmp/evil') === '',
    'terminal cwd rejects non-source paths',
);

// Terminal output is read in bounded chunks: a huge `cat` must not load all of out.bin into memory.
$prevRuntime = getenv('MANAGER_RUNTIME_PATH');
$termRuntime = sys_get_temp_dir() . '/mgr-term-' . bin2hex(random_bytes(4));
putenv('MANAGER_RUNTIME_PATH=' . $termRuntime);
$termId = str_repeat('ab', 8);
mkdir(TerminalSession::sessionDir($termId), 0775, true);
file_put_contents(TerminalSession::sessionDir($termId) . '/meta.json', '{}');
TerminalSession::appendOutput(TerminalSession::sessionDir($termId), str_repeat('x', 3 * 1024 * 1024));
$firstChunk = TerminalSession::readOutput($termId, 0);
assert_true(strlen($firstChunk['data']) === TerminalSession::READ_MAX_BYTES, 'terminal read is capped');
assert_true($firstChunk['offset'] === TerminalSession::READ_MAX_BYTES, 'terminal offset follows the capped chunk');
$rest = 0;
for ($since = $firstChunk['offset']; ($chunk = TerminalSession::readOutput($termId, $since))['data'] !== ''; $since = $chunk['offset']) {
    $rest += strlen($chunk['data']);
}
assert_true($firstChunk['offset'] + $rest === 3 * 1024 * 1024, 'terminal output resumes from the offset without loss');
// A chatty command (`yes`, a busy `tail -f`) must not grow out.bin without bound.
$chattyId = str_repeat('cd', 8);
mkdir(TerminalSession::sessionDir($chattyId), 0775, true);
file_put_contents(TerminalSession::sessionDir($chattyId) . '/meta.json', '{}');
for ($i = 0; $i < 9; $i++) {
    TerminalSession::appendOutput(TerminalSession::sessionDir($chattyId), str_repeat((string) $i, 1024 * 1024));
}
clearstatcache();
assert_true(filesize(TerminalSession::sessionDir($chattyId) . '/out.bin') <= TerminalSession::OUT_MAX_BYTES + 64, 'out.bin is trimmed');
$late = TerminalSession::readOutput($chattyId, 0);
assert_true($late['offset'] > 4 * 1024 * 1024 && $late['data'][0] !== '0', 'a reader behind the trim resumes at the kept output');
$end = TerminalSession::readOutput($chattyId, 9 * 1024 * 1024 - 3);
assert_true($end['data'] === '888' && $end['offset'] === 9 * 1024 * 1024, 'offsets stay absolute after a trim');
putenv($prevRuntime === false ? 'MANAGER_RUNTIME_PATH' : 'MANAGER_RUNTIME_PATH=' . $prevRuntime);
exec('rm -rf ' . escapeshellarg($termRuntime));
assert_true(
    TerminalSession::projectDirFromServerPath('/var/www/source_php8.5/app/public') === '',
    'terminal cwd rejects legacy version path',
);
assert_true(PhpVersionId::sourcePrefix('php-8.5') === '/var/www/source', 'shared source prefix 8.5');
assert_true(PhpVersionId::sourcePrefix('php-7.4') === '/var/www/source', 'shared source prefix 7.4');
assert_true(PhpVersionId::sourceDirName('php-8.4-alpine') === 'source', 'variant shares source dir');

use Manager\Models\DockerHubPhpTags;

assert_true(DockerHubPhpTags::isVersionStem('5.6'), '5.6 is version stem');
assert_true(DockerHubPhpTags::isVersionStem('7.4.33'), '7.4.33 is version stem');
assert_true(!DockerHubPhpTags::isVersionStem('fpm'), 'fpm is not version stem');
assert_true(DockerHubPhpTags::tagMatchesStem('5.6-fpm', '5.6'), '5.6-fpm matches 5.6');
assert_true(DockerHubPhpTags::tagMatchesStem('5.6.40-fpm-alpine', '5.6'), '5.6.40 matches 5.6');
assert_true(!DockerHubPhpTags::tagMatchesStem('8.5.6-fpm', '5.6'), '8.5.6 must not match 5.6');
assert_true(DockerHubPhpTags::isFpmTag('5.6-fpm-jessie'), 'jessie fpm tagged');
assert_true(!DockerHubPhpTags::isFpmTag('5.6-cli'), 'cli is not fpm');

use Manager\Models\PhpVersionInstaller;
use Manager\Support\AtomicFile;

$atomicDir = sys_get_temp_dir() . '/atomic-' . bin2hex(random_bytes(4));
mkdir($atomicDir, 0775, true);
$atomicPath = $atomicDir . '/req.json';
assert_true(AtomicFile::write($atomicPath, "{\"ok\":true}\n") === true, 'AtomicFile write');
assert_true(is_file($atomicPath) && str_contains((string) file_get_contents($atomicPath), '"ok":true'), 'AtomicFile content');

$installProj = sys_get_temp_dir() . '/php-install-' . bin2hex(random_bytes(4));
mkdir($installProj . '/compose', 0775, true);
$crlfCompose = "include:\r\n"
    . "  - path: compose/php-8.5.yml\r\n"
    . "    project_directory: .\r\n"
    . "  - path: compose/redis.yml\r\n"
    . "    project_directory: .\r\n"
    . "\r\n"
    . "services: {}\r\n";
file_put_contents($installProj . '/docker-compose.yml', $crlfCompose);
$installer = new PhpVersionInstaller($installProj);
$ensureInclude = new ReflectionMethod(PhpVersionInstaller::class, 'ensureComposeInclude');
$ensureInclude->invoke($installer, 'php-8.6');
$updatedCompose = (string) file_get_contents($installProj . '/docker-compose.yml');
assert_true(str_contains($updatedCompose, 'path: compose/php-8.6.yml'), 'CRLF compose include php-8.6');
assert_true(!str_contains($updatedCompose, "\r"), 'compose rewritten as LF');
$hasInclude = new ReflectionMethod(PhpVersionInstaller::class, 'hasComposeInclude');
assert_true($hasInclude->invoke($installer, 'php-8.6') === true, 'hasComposeInclude finds php-8.6');
assert_true($hasInclude->invoke($installer, 'php-9.9') === false, 'hasComposeInclude misses unknown');
file_put_contents($installProj . '/compose/php-8.6.yml', "services:\n  php-8.6: {}\n");
$installer->repairComposeInclude('php-8.6');
assert_true($hasInclude->invoke($installer, 'php-8.6') === true, 'repairComposeInclude idempotent');

$installStoppedProj = sys_get_temp_dir() . '/php-install-stopped-' . bin2hex(random_bytes(4));
mkdir($installStoppedProj . '/compose', 0775, true);
file_put_contents(
    $installStoppedProj . '/docker-compose.yml',
    "include:\n  - path: compose/php-8.5.yml\n    project_directory: .\n\nservices: {}\n",
);
$installRuntime = new PhpRuntime($installStoppedProj, $jobs, $extensions, $installStoppedProj);
$installed = (new PhpVersionInstaller($installStoppedProj, $installRuntime))->install('8.6');
assert_true(strlen((string) ($installed['request_id'] ?? '')) === 32, 'PHP install starts compose helper');
assert_true(is_file($installStoppedProj . '/compose/php-8.6.yml'), 'PHP install writes compose');
$installedCompose = (string) file_get_contents($installStoppedProj . '/compose/php-8.6.yml');
assert_true(str_contains($installedCompose, '- ./runtime/composer:/opt/composer:ro') && str_contains($installedCompose, 'COMPOSER_PHP_SERVICE: php-8.6'), 'PHP install mounts the shared composer library');
assert_true((glob($installStoppedProj . '/requests/*.json') ?: []) === [], 'PHP install wrote no request files');
assert_true(PhpVersionInstaller::isRemovable('php-8.6', $installStoppedProj), 'generated PHP version is removable');
$installedDockerfile86 = (string) file_get_contents($installStoppedProj . '/docker_files/generated/php-8.6.Dockerfile');
assert_true(
    str_contains($installedDockerfile86, 'pie install -n phpredis/phpredis:^6.4@RC')
        && str_contains($installedDockerfile86, 'mbstring')
        && !str_contains($installedDockerfile86, 'pecl install'),
    'generated PHP 8.6 Dockerfile uses PIE and includes mbstring',
);
$shippedRoot = dirname(__DIR__, 4);
assert_true(!PhpVersionInstaller::isRemovable('php-8.5', $shippedRoot), 'shipped PHP version is not removable');
assert_true(!PhpVersionInstaller::isRemovable('php-8.6', $shippedRoot), 'shipped PHP 8.6 version is not removable');

$removeProj = sys_get_temp_dir() . '/php-remove-' . bin2hex(random_bytes(4));
mkdir($removeProj . '/compose', 0775, true);
file_put_contents(
    $removeProj . '/docker-compose.yml',
    "include:\n  - path: compose/php-8.5.yml\n    project_directory: .\n\nservices: {}\n",
);
$removeJobs = new ComposeJobs(
    static fn (): string => 'helper-test',
    static fn (string $id): array => ['State' => ['Running' => false]],
    static function (string $id): void {},
);
$removeRuntime = new PhpRuntime($removeProj, $removeJobs, $extensions, $removeProj);
(new PhpVersionInstaller($removeProj, $removeRuntime))->install('8.6');
(new PhpVersionInstaller($removeProj, $removeRuntime))->remove('php-8.6');
assert_true(!is_file($removeProj . '/compose/php-8.6.yml'), 'remove deletes generated compose');
assert_true(!str_contains((string) file_get_contents($removeProj . '/docker-compose.yml'), 'php-8.6.yml'), 'remove drops compose include');
try {
    (new PhpVersionInstaller($shippedRoot))->remove('php-8.5');
    assert_true(false, 'shipped version remove must fail');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.version_not_removable', 'shipped version is not removable');
}

$envMissingDir = sys_get_temp_dir() . '/mgr-env-missing-' . bin2hex(random_bytes(4));
mkdir($envMissingDir, 0775, true);
$missingPath = $envMissingDir . '/env.json';
$envMissing = new EnvConfig($missingPath);
assert_true($envMissing->allOrEmpty() === [], 'allOrEmpty missing file');
try {
    $envMissing->all();
    assert_true(false, 'all() should throw when missing');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'error.env_missing', 'all() throws env_missing');
}

$validPath = $envMissingDir . '/valid-env.json';
file_put_contents($validPath, "{\"SERVER_NAME1\":{\"DOMAIN_NAME\":\"a.test\",\"APP_NAME\":\"a\"}}\n");
$envValid = new EnvConfig($validPath);
$loaded = $envValid->allOrEmpty();
assert_true(isset($loaded['SERVER_NAME1']), 'allOrEmpty loads existing env');

$hostsTmp = sys_get_temp_dir() . '/hosts-sync-' . bin2hex(random_bytes(4));
mkdir($hostsTmp, 0775, true);
$hosts = new HostsSync($hostsTmp);
$hosts->saveExtras(['solo.test']);
$desired = $hosts->desiredDomains([]);
assert_true($desired === ['solo.test'], 'desiredDomains extras only');
$listed = $hosts->listedDomains([], null);
assert_true(count($listed) === 1 && ($listed[0]['source'] ?? '') === 'hosts', 'listedDomains hosts-only');

$clearEnvPath = $envMissingDir . '/clear-domain-env.json';
file_put_contents(
    $clearEnvPath,
    "{\"SERVER_NAME1\":{\"DOMAIN_NAME\":\"app1.test\",\"APP_NAME\":\"app1\",\"SERVER_PATH\":\"/var/www/source/app1/public\"}}\n",
);
$clearEnv = new EnvConfig($clearEnvPath);
$clearHosts = new HostsSync($hostsTmp);
$clearHosts->saveExtras(['app1.test', 'other.test']);
$clearedDomain = $clearHosts->normalizeDomain((string) ($clearEnv->all()['SERVER_NAME1']['DOMAIN_NAME'] ?? ''));
$clearedServer = $clearEnv->clearDomain('SERVER_NAME1');
$clearHosts->removeExtra($clearedDomain);
$afterClear = $clearEnv->all();
assert_true(isset($afterClear['SERVER_NAME1']), 'clearDomain keeps the server');
assert_true(($clearedServer['DOMAIN_NAME'] ?? 'x') === '', 'clearDomain blanks DOMAIN_NAME');
assert_true(($afterClear['SERVER_NAME1']['APP_NAME'] ?? '') === 'app1', 'clearDomain keeps the app');
assert_true($clearHosts->extras() === ['other.test'], 'server domain delete drops the matching hosts extra');
$listedAfterClear = $clearHosts->listedDomains($afterClear, null);
assert_true(
    count($listedAfterClear) === 1 && ($listedAfterClear[0]['domain_name'] ?? '') === 'other.test',
    'listedDomains hides a domain cleared from both sources',
);
$restored = $clearEnv->assignDomain('SERVER_NAME1', 'app1.test');
assert_true(($restored['DOMAIN_NAME'] ?? '') === 'app1.test', 'assignDomain restores DOMAIN_NAME');
assert_true(($clearEnv->assignDomain('SERVER_NAME1', 'other.test')['DOMAIN_NAME'] ?? '') === 'app1.test', 'assignDomain does not replace a different domain');
$clearHosts->ensureExtra('app1.test');
assert_true(in_array('app1.test', $clearHosts->extras(), true), 'ensureExtra puts a hosts name back');

assert_true(HostsSync::normalizeWriteToken('DEADBEEFcafe') === 'deadbeefcafe', 'normalizeWriteToken lowercases hex');
assert_true(HostsSync::normalizeWriteToken('not a token!') === '', 'normalizeWriteToken rejects junk');
assert_true(HostsSync::normalizeWriteToken('abcd') === '', 'normalizeWriteToken rejects short token');

$hosts->request(true, 'solo.test', 'deadbeefcafebabe');
$sync = json_decode((string) file_get_contents($hostsTmp . '/hosts.sync'), true);
assert_true(is_array($sync), 'hosts.sync is json');
assert_true(($sync['request_id'] ?? '') === 'deadbeefcafebabe', 'request stores write token as request_id');
assert_true(($sync['force_admin'] ?? false) === true, 'request force_admin');
assert_true(($sync['focus_domain'] ?? '') === 'solo.test', 'request focus_domain');

$hosts->request(false, '', 'bad token');
$sync2 = json_decode((string) file_get_contents($hostsTmp . '/hosts.sync'), true);
assert_true(($sync2['request_id'] ?? 'bad token') !== 'bad token', 'junk token not stored');
assert_true(preg_match('/^[a-f0-9]{16}$/', (string) ($sync2['request_id'] ?? '')) === 1, 'generated request_id is 16 hex');

assert_true($hosts->validateDomain('solo.test') === null, 'solo.test valid');
assert_true($hosts->validateDomain('solo.local') === null, 'solo.local valid');
assert_true($hosts->validateDomain('api.solo.test') === null, 'subdomain.test valid');
assert_true($hosts->validateDomain('solo.com') === null, 'custom tld .com valid');
assert_true($hosts->validateDomain('shop.lan') === null, 'custom tld .lan valid');
assert_true(($hosts->validateDomain('solo')['key'] ?? '') === 'validation.local_domain', 'reject missing tld');
assert_true(($hosts->validateDomain('.test')['key'] ?? '') === 'validation.local_domain', 'reject empty name');

use Manager\Models\SslCertificates;

$sslRoot = sys_get_temp_dir() . '/mgr-ssl-' . bin2hex(random_bytes(4));
mkdir($sslRoot, 0775, true);
$ssl = new SslCertificates($sslRoot);

assert_true(SslCertificates::isEnabled([]) === false, 'ssl default off');
assert_true(SslCertificates::isEnabled(['SSL_ENABLED' => true]) === true, 'ssl enabled true');
assert_true(SslCertificates::mode(['SSL_ENABLED' => true, 'SSL_MODE' => 'generated']) === 'generated', 'ssl mode generated');

$ssl->generate('my-app', 'my-app.test');
assert_true($ssl->filesPresent('my-app'), 'generate writes cert and key');
$certPem = (string) file_get_contents($ssl->directoryFor('my-app') . '/cert.pem');
$parsed = openssl_x509_parse($certPem);
$san = (string) ($parsed['extensions']['subjectAltName'] ?? '');
assert_true(str_contains($san, 'DNS:my-app.test'), 'generated SAN has domain');
assert_true($ssl->namesMatch('my-app', 'my-app.test'), 'names match generated domain');
assert_true($ssl->namesMatch('my-app', 'other.test') === false, 'names mismatch other domain');

$ssl->generate('my-app', 'renamed.test');
assert_true($ssl->namesMatch('my-app', 'renamed.test'), 'regenerate updates SAN');

$pairCert = (string) file_get_contents($ssl->directoryFor('my-app') . '/cert.pem');
$pairKey = (string) file_get_contents($ssl->directoryFor('my-app') . '/key.pem');
$ssl->writeUploaded('uploaded-app', $pairCert, $pairKey);
assert_true($ssl->filesPresent('uploaded-app'), 'upload writes files');

try {
    $ssl->writeUploaded('bad', 'not-a-cert', $pairKey);
    assert_true(false, 'non-PEM cert should throw');
} catch (HttpException $e) {
    assert_true($e->status() === 422, 'non-PEM cert is 422');
    assert_true(isset($e->fields()['ssl_certificate']), 'error on ssl_certificate');
}

try {
    $ssl->writeUploaded('bad', $pairCert, '');
    assert_true(false, 'missing key should throw');
} catch (HttpException $e) {
    assert_true(isset($e->fields()['ssl_private_key']), 'error on ssl_private_key');
}

$ssl->generate('old-app', 'old.test');
$ssl->persist(
    ['APP_NAME' => 'old-app', 'DOMAIN_NAME' => 'old.test', 'SSL_ENABLED' => true, 'SSL_MODE' => 'generated'],
    ['APP_NAME' => 'new-app', 'DOMAIN_NAME' => 'old.test', 'SSL_ENABLED' => true, 'SSL_MODE' => 'generated'],
);
assert_true($ssl->filesPresent('new-app'), 'persist renames app dir');
assert_true($ssl->filesPresent('old-app') === false, 'old app dir gone');

$ssl->deleteApp('new-app');
assert_true($ssl->filesPresent('new-app') === false, 'deleteApp removes dir');

$enriched = $ssl->enrich([
    'APP_NAME' => 'uploaded-app',
    'DOMAIN_NAME' => 'renamed.test',
    'SSL_ENABLED' => true,
    'SSL_MODE' => 'uploaded',
]);
assert_true(($enriched['ssl_enabled'] ?? null) === true, 'enrich ssl_enabled');
assert_true(($enriched['ssl_mode'] ?? '') === 'uploaded', 'enrich ssl_mode');
assert_true(($enriched['ssl_files_present'] ?? false) === true, 'enrich files present');
assert_true(($enriched['ssl_names_match'] ?? true) === true, 'enrich names match uploaded cert');
assert_true(!isset($enriched['ssl_private_key']), 'enrich omits private key');

$tmpEnv = sys_get_temp_dir() . '/mgr-ssl-env-' . bin2hex(random_bytes(4)) . '.json';
file_put_contents($tmpEnv, "{}\n");
$envSsl = new EnvConfig($tmpEnv);
$vOff = $envSsl->validate([
    'app_name' => 'app-one',
    'domain_name' => 'app-one.test',
    'server_path' => '/var/www/source/app-one/public',
    'php_version' => 'php-8.5',
], []);
assert_true(($vOff['server']['SSL_ENABLED'] ?? true) === false, 'validate default ssl off');
assert_true(!isset($vOff['server']['SSL_MODE']), 'no ssl mode when off');

$vOn = $envSsl->validate([
    'app_name' => 'app-one',
    'domain_name' => 'app-one.test',
    'server_path' => '/var/www/source/app-one/public',
    'php_version' => 'php-8.5',
    'ssl_enabled' => true,
], []);
assert_true($vOn['errors'] === [] && $vOn['server']['SSL_ENABLED'] === true, 'ssl_enabled on');
assert_true(($vOn['server']['SSL_MODE'] ?? '') === 'generated', 'default mode generated');

$vUp = $envSsl->validate([
    'app_name' => 'app-one',
    'domain_name' => 'app-one.test',
    'server_path' => '/var/www/source/app-one/public',
    'php_version' => 'php-8.5',
    'ssl_enabled' => true,
    'ssl_certificate' => 'x',
    'ssl_private_key' => 'y',
], []);
assert_true(($vUp['server']['SSL_MODE'] ?? '') === 'uploaded', 'both pems set uploaded mode');

$vOne = $envSsl->validate([
    'app_name' => 'app-one',
    'domain_name' => 'app-one.test',
    'server_path' => '/var/www/source/app-one/public',
    'php_version' => 'php-8.5',
    'ssl_enabled' => true,
    'ssl_certificate' => 'x',
], []);
assert_true(isset($vOne['errors']['ssl_private_key']), 'one pem requires key');

$existing = ['SERVER_NAME1' => $vOn['server']];
$vKeep = $envSsl->validate([
    'app_name' => 'app-one',
    'domain_name' => 'app-one.test',
    'server_path' => '/var/www/source/app-one/public',
    'php_version' => 'php-8.5',
    'enabled' => false,
], $existing, 'SERVER_NAME1');
assert_true($vKeep['server']['SSL_ENABLED'] === true, 'omitted ssl_enabled preserves previous');
assert_true(($vKeep['server']['SSL_MODE'] ?? '') === 'generated', 'omitted mode preserves generated');

// WEB_SERVER: nginx is the default and not stored; apache is kept when omitted; anything else is rejected.
$webBase = [
    'app_name' => 'app-one',
    'domain_name' => 'app-one.test',
    'server_path' => '/var/www/source/app-one/public',
    'php_version' => 'php-8.5',
];
assert_true(!isset($envSsl->validate($webBase, [])['server']['WEB_SERVER']), 'web server defaults to nginx');
$vApache = $envSsl->validate($webBase + ['web_server' => 'Apache'], []);
assert_true($vApache['errors'] === [] && ($vApache['server']['WEB_SERVER'] ?? '') === 'apache', 'web server apache');
$vApacheKeep = $envSsl->validate($webBase, ['SERVER_NAME1' => $vApache['server']], 'SERVER_NAME1');
assert_true(($vApacheKeep['server']['WEB_SERVER'] ?? '') === 'apache', 'omitted web_server keeps apache');
assert_true(!isset($envSsl->validate($webBase + ['web_server' => 'nginx'], ['SERVER_NAME1' => $vApache['server']], 'SERVER_NAME1')['server']['WEB_SERVER']), 'web_server nginx clears apache');
assert_true(isset($envSsl->validate($webBase + ['web_server' => 'iis'], [])['errors']['web_server']), 'unknown web server rejected');
assert_true(in_array('apache', $envSsl->requiredProfiles([$vApache['server']]), true), 'apache site needs apache profile');

// Apache vhost save: existing apache/sites/*.conf only, then a reload trigger.
$apacheTmp = sys_get_temp_dir() . '/mgr-apache-' . bin2hex(random_bytes(4));
mkdir($apacheTmp . '/apache/sites', 0775, true);
file_put_contents($apacheTmp . '/apache/sites/app-one.conf', "old");
$apacheCfg = new Manager\Models\ApacheConfig($apacheTmp, $apacheTmp . '/runtime');
$apacheCfg->saveVhost('app-one.conf', "new");
assert_true(file_get_contents($apacheTmp . '/apache/sites/app-one.conf') === 'new', 'apache vhost saved');
assert_true(is_string($apacheCfg->details()['ip'] ?? null), 'apache details carry container ip');
assert_true(is_file($apacheTmp . '/runtime/apache.reload'), 'apache vhost save requests reload');
assert_true($composerError(fn () => $apacheCfg->saveVhost('../httpd.conf', 'x')) === 'apache.vhost_invalid_name', 'apache vhost path rejected');
assert_true($composerError(fn () => $apacheCfg->saveVhost('missing.conf', 'x')) === 'apache.vhost_missing', 'apache vhost must exist');
unlink($apacheTmp . '/runtime/apache.reload');
$apacheCfg->resetVhost('app-one.conf');
assert_true(!is_file($apacheTmp . '/apache/sites/app-one.conf') && is_file($apacheTmp . '/runtime/apache.reload'), 'apache vhost reset deletes and reloads');

// Site readiness: how an HTTP probe maps to the dialog step.
$ready = new Manager\Models\SiteReadiness();
assert_true($ready->httpStep(['status' => 200, 'state' => 'up'], 'ok')['state'] === 'ok', 'readiness http 200 ok');
assert_true($ready->httpStep(['status' => null, 'state' => 'error'], 'ok')['state'] === 'wait', 'readiness unreachable waits');
assert_true($ready->httpStep(['status' => 502, 'state' => 'down'], 'error')['state'] === 'wait', 'readiness 502 waits for php');
assert_true($ready->httpStep(['status' => 502, 'state' => 'down'], 'ok')['message_key'] === 'readiness.http_gateway', 'readiness 502 with php up');
assert_true($ready->httpStep(['status' => 500, 'state' => 'down'], 'ok')['message_key'] === 'readiness.http_app_error', 'readiness 500 is app error');
assert_true($ready->httpStep(['status' => 404, 'state' => 'down'], 'ok')['state'] === 'warn', 'readiness 404 warns only');

// Access rules: IPs/CIDR validated before they reach Nginx/Apache config; per-site fields in env.json.
[$accIps, $accBad] = Manager\Models\AccessConfig::normalizeIps("203.0.113.7\n198.51.100.0/24, 2001:DB8::/32\n203.0.113.7");
assert_true($accIps === ['203.0.113.7', '198.51.100.0/24', '2001:db8::/32'] && $accBad === [], 'access ips normalized');
[, $accBad] = Manager\Models\AccessConfig::normalizeIps(['1.2.3.4/33', 'bad;ip', '999.1.1.1', '::1/129']);
assert_true(count($accBad) === 4, 'access invalid ips rejected');
assert_true(Manager\Models\AccessConfig::normalizeRate('') === 0 && Manager\Models\AccessConfig::normalizeRate('2.5') === null && Manager\Models\AccessConfig::normalizeRate(10001) === null, 'access rate validated');
$vAcc = $envSsl->validate($webBase + ['rate_limit' => 5, 'blocked_ips' => "10.0.0.1\n10.1.0.0/16"], []);
assert_true($vAcc['errors'] === [] && $vAcc['server']['RATE_LIMIT'] === 5 && $vAcc['server']['BLOCKED_IPS'] === ['10.0.0.1', '10.1.0.0/16'], 'site access rules stored');
$vAccKeep = $envSsl->validate($webBase, ['SERVER_NAME1' => $vAcc['server']], 'SERVER_NAME1');
assert_true(($vAccKeep['server']['RATE_LIMIT'] ?? 0) === 5 && ($vAccKeep['server']['BLOCKED_IPS'] ?? []) === ['10.0.0.1', '10.1.0.0/16'], 'omitted access rules kept');
$vAccOff = $envSsl->validate($webBase + ['rate_limit' => 0, 'blocked_ips' => ''], ['SERVER_NAME1' => $vAcc['server']], 'SERVER_NAME1');
assert_true(!isset($vAccOff['server']['RATE_LIMIT']) && !isset($vAccOff['server']['BLOCKED_IPS']), 'access rules cleared');
assert_true(isset($envSsl->validate($webBase + ['blocked_ips' => 'x$(id)'], [])['errors']['blocked_ips']), 'site blocked ip injection rejected');

// Add-site form: framework guessed from marker files, first match wins.
$markerDir = sys_get_temp_dir() . '/mp-markers-' . getmypid();
@mkdir($markerDir . '/bin', 0777, true);
touch($markerDir . '/index.php');
$plainGuess = Manager\Models\SourceLogs::frameworkFromMarkers($markerDir)['framework'];
touch($markerDir . '/bin/console');
$symfonyGuess = Manager\Models\SourceLogs::frameworkFromMarkers($markerDir)['framework'];
touch($markerDir . '/artisan');
$laravelGuess = Manager\Models\SourceLogs::frameworkFromMarkers($markerDir);
assert_true($plainGuess === 'plain' && $symfonyGuess === 'symfony' && $laravelGuess === ['framework' => 'laravel', 'marker' => 'artisan'], 'framework guessed from markers');
assert_true(Manager\Models\SourceLogs::frameworkFromMarkers($markerDir . '/missing')['framework'] === '', 'no marker no guess');
array_map('unlink', [$markerDir . '/index.php', $markerDir . '/bin/console', $markerDir . '/artisan']);
rmdir($markerDir . '/bin');
rmdir($markerDir);

// Site IPs: the stack network's address wins over other networks.
assert_true(Manager\Support\DockerLiveState::stackIp(['bridge' => ['IPAddress' => '172.17.0.2'], 'web_app-network' => ['IPAddress' => '172.18.0.5']]) === '172.18.0.5' && Manager\Support\DockerLiveState::stackIp(['bridge' => ['IPAddress' => '172.17.0.2']]) === '172.17.0.2' && Manager\Support\DockerLiveState::stackIp([]) === '', 'stack ip picked');

// Tunnel: the public URL is the last trycloudflare link cloudflared logs.
assert_true(Manager\Models\SiteTunnel::urlFromLogs("INF Requesting new quick Tunnel\nINF |  https://calm-river-12ab.trycloudflare.com  |\n") === 'https://calm-river-12ab.trycloudflare.com', 'tunnel url parsed');
assert_true(Manager\Models\SiteTunnel::urlFromLogs("ERR failed to request quick Tunnel: https://api.trycloudflare.com/tunnel") === '', 'tunnel api url ignored');
assert_true(Manager\Models\SiteTunnel::dnsPublished('{"Status":0,"Answer":[{"type":1,"data":"104.16.231.132"}]}'), 'tunnel dns answer means published');
assert_true(!Manager\Models\SiteTunnel::dnsPublished('{"Status":3,"Question":[{"type":1}]}'), 'tunnel dns nxdomain means not yet');
assert_true(Manager\Models\SiteTunnel::dnsPublished(false), 'tunnel dns check unreachable does not hold the link back');
assert_true(Manager\Models\SiteTunnel::upstreamOf(['Labels' => ['devcove.upstream' => 'apache_container']]) === 'apache_container', 'tunnel upstream from label');
assert_true(Manager\Models\SiteTunnel::upstreamOf(['Cmd' => ['tunnel', '--url', 'http://apache_container:80']]) === 'apache_container' && Manager\Models\SiteTunnel::upstreamOf(['Command' => 'cloudflared tunnel --url http://nginx_container:80']) === 'nginx_container', 'tunnel upstream from command');

// Config import: valid new sites are added, duplicates and unknown PHP versions skipped.
$appOne = $envSsl->validate($webBase, [])['server'];
$phpVersions = Manager\Models\PhpVersionCatalog::versions();
$transfer = Manager\Models\ConfigTransfer::mergeServers([
    'format' => 'devcove-config',
    'servers' => [
        $appOne,
        ['APP_NAME' => 'app-two', 'DOMAIN_NAME' => 'app-two.test', 'SERVER_PATH' => '/var/www/source/app-two/public', 'CONTAINER_PHP_VERSION' => $appOne['CONTAINER_PHP_VERSION'], 'RATE_LIMIT' => 3, 'SSL_ENABLED' => true, 'SSL_MODE' => 'uploaded'],
        ['APP_NAME' => 'app-three', 'DOMAIN_NAME' => 'app-three.test', 'SERVER_PATH' => '/var/www/source/x', 'CONTAINER_PHP_VERSION' => 'php-0.1-gone'],
    ],
], ['SERVER_NAME1' => $appOne], $envSsl, $phpVersions);
assert_true(count($transfer['added']) === 1 && $transfer['added'][0]['APP_NAME'] === 'app-two' && $transfer['added'][0]['RATE_LIMIT'] === 3, 'import adds new site');
assert_true(($transfer['added'][0]['SSL_MODE'] ?? '') === 'generated', 'imported ssl site gets a local cert');
assert_true(array_column($transfer['skipped'], 'reason') === ['validation.duplicate_app', 'validation.php_version'], 'import skips duplicate and unknown php');
$badTransfer = false;
try {
    Manager\Models\ConfigTransfer::mergeServers(['servers' => []], [], $envSsl, $phpVersions);
} catch (HttpException $e) {
    $badTransfer = $e->getMessage() === 'transfer.invalid_file';
}
assert_true($badTransfer, 'import rejects other files');

// Stats history: one point per step, null CPU skipped, old points and gone containers dropped.
$hist = Manager\Models\ContainerStats::appendHistory([], ['a' => ['cpu_percent' => 1.5, 'mem_bytes' => 10, 'mem_limit' => 0]], 1000);
$hist = Manager\Models\ContainerStats::appendHistory($hist, ['a' => ['cpu_percent' => 2.0, 'mem_bytes' => 11, 'mem_limit' => 0]], 1005);
assert_true($hist['a'] === [[1000, 1.5, 10]], 'history throttled');
$hist = Manager\Models\ContainerStats::appendHistory($hist, ['a' => ['cpu_percent' => null, 'mem_bytes' => 11, 'mem_limit' => 0], 'b' => ['cpu_percent' => 3.0, 'mem_bytes' => 5, 'mem_limit' => 0]], 1020);
assert_true(count($hist['a']) === 1 && $hist['b'] === [[1020, 3.0, 5]], 'history skips null cpu');
$hist = Manager\Models\ContainerStats::appendHistory($hist, [], 1000 + 3601);
assert_true(!isset($hist['a']) && isset($hist['b']), 'history expires old points');

// Remote environments (user-defined names): URL shape, names, target, omitted fields keep previous values.
$remoteBase = [
    'app_name' => 'app-one',
    'domain_name' => 'app-one.test',
    'server_path' => '/var/www/source/app-one/public',
    'php_version' => 'php-8.5',
];
$vRemote = $envSsl->validate($remoteBase + [
    'remotes' => [
        ['name' => 'Staging', 'url' => 'HTTPS://Staging.Example.com/'],
        ['name' => 'uat-2', 'url' => 'http://uat.example.com:8080'],
        ['name' => '', 'url' => ''],
    ],
    'target' => 'staging',
], []);
assert_true($vRemote['errors'] === [], 'remotes valid');
assert_true(($vRemote['server']['REMOTES'] ?? []) === ['staging' => 'https://staging.example.com', 'uat-2' => 'http://uat.example.com:8080'], 'remotes normalized, blank row dropped');
assert_true(($vRemote['server']['TARGET'] ?? '') === 'staging', 'remote target saved');
foreach (['https://x.com/api', 'ftp://x.com', 'https://x.com; evil', 'https://x.com:80{'] as $badUrl) {
    $vBad = $envSsl->validate($remoteBase + ['remotes' => [['name' => 'dev', 'url' => $badUrl]]], []);
    assert_true(isset($vBad['errors']['remotes']), 'remote url rejected: ' . $badUrl);
}
foreach (['local', 'a b', 'x;y', str_repeat('a', 21)] as $badName) {
    $vBad = $envSsl->validate($remoteBase + ['remotes' => [['name' => $badName, 'url' => 'https://x.com']]], []);
    assert_true(isset($vBad['errors']['remotes']), 'remote name rejected: ' . $badName);
}
$vDup = $envSsl->validate($remoteBase + ['remotes' => [['name' => 'dev', 'url' => 'https://a.com'], ['name' => 'DEV', 'url' => 'https://b.com']]], []);
assert_true(isset($vDup['errors']['remotes']), 'duplicate remote name rejected');
$vGone = $envSsl->validate($remoteBase + ['remotes' => [], 'target' => 'staging'], []);
assert_true($vGone['errors'] === [] && !isset($vGone['server']['TARGET']), 'target of a removed remote falls back to local');
$vKeepRemote = $envSsl->validate($remoteBase, ['SERVER_NAME1' => $vRemote['server']], 'SERVER_NAME1');
assert_true(($vKeepRemote['server']['TARGET'] ?? '') === 'staging'
    && ($vKeepRemote['server']['REMOTES']['uat-2'] ?? '') === 'http://uat.example.com:8080', 'omitted remote fields preserved');
$vSwitch = $envSsl->validate($remoteBase + ['target' => 'uat-2'], ['SERVER_NAME1' => $vRemote['server']], 'SERVER_NAME1');
assert_true(($vSwitch['server']['TARGET'] ?? '') === 'uat-2', 'switch target keeps stored remotes');

$proj = sys_get_temp_dir() . '/mgr-ssl-ctrl-' . bin2hex(random_bytes(4));
mkdir($proj, 0775, true);
file_put_contents($proj . '/env.json', "{}\n");
$envC = new EnvConfig($proj . '/env.json');
$sslC = new SslCertificates($proj);
$validated = $envC->validate([
    'app_name' => 'ctrl-app',
    'domain_name' => 'ctrl.test',
    'server_path' => '/var/www/source/ctrl-app/public',
    'php_version' => 'php-8.5',
    'ssl_enabled' => true,
], []);
$sslC->persist([], $validated['server']);
$envC->save(['SERVER_NAME1' => $validated['server']]);
assert_true($sslC->filesPresent('ctrl-app'), 'controller persist generates files');
$sslC->deleteApp('ctrl-app');
assert_true(!$sslC->filesPresent('ctrl-app'), 'deleteApp after destroy');

use Manager\Models\PhpSnippetRunner;

assert_true(
    PhpSnippetRunner::normalizeCode('echo 1;') === "<?php\necho 1;",
    'snippet prepends php tag',
);
assert_true(
    PhpSnippetRunner::normalizeCode("<?php\necho 1;") === "<?php\necho 1;",
    'snippet keeps php tag',
);
assert_true(
    PhpSnippetRunner::normalizeCode('<?= 2 ?>') === '<?= 2 ?>',
    'snippet keeps short echo tag',
);
assert_true(
    PhpSnippetRunner::normalizeCode("\xEF\xBB\xBFecho 1;") === "<?php\necho 1;",
    'snippet strips bom then prepends',
);

$frameOut = chr(1) . "\0\0\0" . pack('N', 5) . 'hello';
$frameErr = chr(2) . "\0\0\0" . pack('N', 3) . 'err';
[$muxOut, $muxErr, $muxRest] = DockerExec::splitMultiplexed($frameOut . $frameErr);
assert_true($muxOut === 'hello', 'multiplex stdout');
assert_true($muxErr === 'err', 'multiplex stderr');
assert_true($muxRest === '', 'multiplex remainder empty');

$partial = chr(1) . "\0\0\0" . pack('N', 10) . 'abc';
[$pOut, $pErr, $pRest] = DockerExec::splitMultiplexed($partial);
assert_true($pOut === '' && $pErr === '' && $pRest === $partial, 'incomplete multiplex frame stays remainder');

use Manager\Models\PhpScratchPad;

$scratchDir = sys_get_temp_dir() . '/php-scratch-' . bin2hex(random_bytes(4));
$pad = new PhpScratchPad($scratchDir);
$empty = $pad->read('php-8.5');
assert_true($empty['code'] === PhpScratchPad::DEFAULT_CODE, 'scratch default code');
assert_true($empty['result'] === null, 'scratch default result');
assert_true(count($empty['sessions']) === 1, 'scratch default one session');
assert_true(PhpScratchPad::isValidId((string) $empty['id']), 'scratch default session id');
$written = $pad->write('php-8.5', "<?php echo 1;\n");
assert_true($written['code'] === "<?php echo 1;\n", 'scratch write code');
assert_true($written['updated_at'] !== '', 'scratch updated_at');
$reread = $pad->read('php-8.5');
assert_true($reread['code'] === "<?php echo 1;\n", 'scratch reread code');
$withOut = $pad->write('php-8.5', "<?php echo 1;\n", [
    'stdout' => "1\n",
    'stderr' => '',
    'exit_code' => 0,
    'timed_out' => false,
    'truncated' => false,
    'duration_ms' => 12,
    'php_version' => 'PHP 8.5',
]);
assert_true(($withOut['result']['stdout'] ?? '') === "1\n", 'scratch stores result');
$keep = $pad->write('php-8.5', "<?php echo 2;\n");
assert_true($keep['code'] === "<?php echo 2;\n", 'scratch updates code');
assert_true(($keep['result']['stdout'] ?? '') === "1\n", 'scratch preserves last result');
$created = $pad->create('php-8.5', 'Helpers');
assert_true($created['name'] === 'Helpers', 'scratch create name');
assert_true(count($created['sessions']) === 2, 'scratch create second session');
assert_true($created['code'] === PhpScratchPad::DEFAULT_CODE, 'scratch create default code');
$firstId = $keep['id'];
$secondId = $created['id'];
$renamed = $pad->rename('php-8.5', $secondId, '  Utils  ');
assert_true($renamed['name'] === 'Utils', 'scratch rename');
$pad->write('php-8.5', "<?php echo 'b';\n", null, true, $secondId);
$activated = $pad->activate('php-8.5', $firstId);
assert_true($activated['id'] === $firstId, 'scratch activate first');
assert_true($activated['code'] === "<?php echo 2;\n", 'scratch activate keeps first code');
$deleted = $pad->delete('php-8.5', $firstId);
assert_true($deleted['id'] === $secondId, 'scratch delete switches to remaining');
assert_true(count($deleted['sessions']) === 1, 'scratch delete leaves one');
$imported = $pad->import('php-8.5', [
    ['name' => 'Utils', 'code' => "<?php echo 'i';\n"],
    ['name' => 'Bad'],
    'junk',
]);
assert_true(count($imported['sessions']) === 2, 'scratch import skips invalid items');
assert_true($imported['name'] === 'Utils (2)', 'scratch import dedupes names');
assert_true($imported['code'] === "<?php echo 'i';\n", 'scratch import activates first imported');
try {
    $pad->import('php-8.5', [['name' => 'x']]);
    assert_true(false, 'scratch import rejects empty');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.session_import_invalid', 'scratch import rejects empty');
}
try {
    $pad->import('php-8.5', array_fill(0, PhpScratchPad::MAX_SESSIONS, ['code' => '<?php']));
    assert_true(false, 'scratch import enforces limit');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.session_limit', 'scratch import enforces limit');
}
$legacyDir = sys_get_temp_dir() . '/php-scratch-legacy-' . bin2hex(random_bytes(4));
mkdir($legacyDir, 0775, true);
file_put_contents($legacyDir . '/php-8.5.json', json_encode([
    'service' => 'php-8.5',
    'code' => "<?php echo 'legacy';\n",
    'result' => ['stdout' => "legacy\n", 'stderr' => '', 'exit_code' => 0],
    'updated_at' => '2026-08-25T00:00:00+00:00',
], JSON_THROW_ON_ERROR));
$legacyPad = new PhpScratchPad($legacyDir);
$migrated = $legacyPad->read('php-8.5');
assert_true($migrated['code'] === "<?php echo 'legacy';\n", 'scratch migrates legacy code');
assert_true(($migrated['result']['stdout'] ?? '') === "legacy\n", 'scratch migrates legacy result');
assert_true(count($migrated['sessions']) === 1, 'scratch migrates to one session');
$migratedAgain = $legacyPad->read('php-8.5');
assert_true($migratedAgain['id'] === $migrated['id'], 'scratch migration keeps session id');
try {
    $pad->read('../evil');
    assert_true(false, 'scratch rejects invalid service');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.invalid_service', 'scratch rejects invalid service');
}
try {
    $pad->rename('php-8.5', 'ffffffffffff', 'Nope');
    assert_true(false, 'scratch rejects missing session');
} catch (\Manager\Http\HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.session_not_found', 'scratch rejects missing session');
}

$manifestBase = sys_get_temp_dir() . '/ext-manifest-' . bin2hex(random_bytes(4));
mkdir($manifestBase, 0775, true);
ExtensionManifest::add($manifestBase, 'php-8.5', 'redis');
ExtensionManifest::add($manifestBase, 'php-8.5', 'imagick');
ExtensionManifest::add($manifestBase, 'php-8.5', 'Redis');
assert_true(ExtensionManifest::extensions($manifestBase, 'php-8.5') === ['redis', 'imagick'], 'manifest keeps install order once');
ExtensionManifest::remove($manifestBase, 'php-8.5', 'redis');
assert_true(ExtensionManifest::extensions($manifestBase, 'php-8.5') === ['imagick'], 'manifest removes uninstalled extension');
ExtensionManifest::add($manifestBase, 'php-8.5', 'mongodb');
ExtensionManifest::fail($manifestBase, 'php-8.5', 'mongodb');
assert_true(ExtensionManifest::firstMissing($manifestBase, 'php-8.5', ['imagick']) === null, 'manifest skips loaded and failed extensions');
ExtensionManifest::forgetFailure($manifestBase, 'php-8.5', 'mongodb');
assert_true(ExtensionManifest::firstMissing($manifestBase, 'php-8.5', ['imagick']) === 'mongodb', 'explicit retry clears a failed extension');

$seedBase = sys_get_temp_dir() . '/ext-seed-' . bin2hex(random_bytes(4));
mkdir($seedBase, 0775, true);
$shippedBaseline = PhpExtensionCatalog::imageBaseline('php-8.5');
assert_true(in_array('redis', $shippedBaseline, true), 'php 8 image baseline includes redis');
assert_true(!in_array('pdo_pgsql', $shippedBaseline, true), 'shipped php 8 baseline omits pdo_pgsql');
assert_true(!in_array('redis', PhpExtensionCatalog::imageBaseline('php-7.4'), true), 'php 7.4 image baseline omits redis');
ExtensionManifest::seedFromModules($seedBase, 'php-8.5', ['core', 'json', 'redis', 'imagick'], $shippedBaseline);
assert_true(ExtensionManifest::extensions($seedBase, 'php-8.5') === ['imagick'], 'seed keeps imagick and skips redis');
ExtensionManifest::add($seedBase, 'php-8.5', 'redis');
ExtensionManifest::add($seedBase, 'php-8.5', 'opcache');
ExtensionManifest::seedFromModules($seedBase, 'php-8.5', ['imagick'], $shippedBaseline);
assert_true(ExtensionManifest::extensions($seedBase, 'php-8.5') === ['imagick'], 'seed drops image extensions already in the manifest');
$generatedRoot = sys_get_temp_dir() . '/ext-generated-' . bin2hex(random_bytes(4));
mkdir($generatedRoot . '/compose', 0775, true);
file_put_contents($generatedRoot . '/compose/php-8.6.yml', "services:\n  php-8.6:\n    build:\n      dockerfile: generated/php-8.6.Dockerfile\n");
$generatedBaseline = PhpExtensionCatalog::imageBaseline('php-8.6', $generatedRoot);
assert_true(in_array('pdo_pgsql', $generatedBaseline, true) && in_array('pgsql', $generatedBaseline, true), 'generated image baseline includes pgsql');
ExtensionManifest::seedFromModules($seedBase, 'php-8.6', ['pdo_pgsql', 'imagick'], $generatedBaseline);
assert_true(ExtensionManifest::extensions($seedBase, 'php-8.6') === ['imagick'], 'seed skips pdo_pgsql baked into a generated image');
ExtensionManifest::add($seedBase, 'php-8.5', 'mongodb');
ExtensionManifest::fail($seedBase, 'php-8.5', 'mongodb');
$failedRows = ExtensionManifest::savedRows($seedBase, 'php-8.5', ['imagick'], true);
$failedByName = [];
foreach ($failedRows as $row) {
    $failedByName[$row['name']] = $row['state'];
}
assert_true(($failedByName['mongodb'] ?? '') === 'failed', 'saved list keeps a failed extension that is not loaded');
assert_true(($failedByName['imagick'] ?? '') === 'loaded', 'saved list marks a loaded extension');
ExtensionManifest::ensure($seedBase, 'php-8.5', 'swoole');
$pendingRows = ExtensionManifest::savedRows($seedBase, 'php-8.5', ['imagick'], true);
$pendingByName = [];
foreach ($pendingRows as $row) {
    $pendingByName[$row['name']] = $row['state'];
}
assert_true(($pendingByName['swoole'] ?? '') === 'pending', 'saved list marks an extension that still needs install');
$stoppedRows = ExtensionManifest::savedRows($seedBase, 'php-8.6', ['imagick'], false);
assert_true($stoppedRows[0]['state'] === 'saved', 'stopped container shows a saved extension');
$catalog = PhpExtensionCatalog::entries('php-8.5', [], '', ['swoole']);
$catalogNames = array_column($catalog, 'name');
assert_true(in_array('swoole', $catalogNames, true), 'manifest names stay in the extension table before they load');

$replayBase = sys_get_temp_dir() . '/ext-replay-' . bin2hex(random_bytes(4));
mkdir($replayBase, 0775, true);
ExtensionManifest::add($replayBase, 'php-8.5', 'redis');
ExtensionManifest::add($replayBase, 'php-8.5', 'imagick');
ExtensionManifest::add($replayBase, 'php-8.5', 'mongodb');
ExtensionManifest::fail($replayBase, 'php-8.5', 'mongodb');
$replayStarted = [];
$replayJobs = new ExtensionJobs(
    static function (string $container, string $action, string $extension) use (&$replayStarted): string {
        $replayStarted[] = $extension;

        return 'exec-' . $extension;
    },
    static fn (string $id): array => ['Running' => true, 'ExitCode' => 0],
);
$replay = new ExtensionReplay($replayJobs, static fn (string $container): array => ['redis']);
$replay->kick($replayBase, 'php-8.5', 'php85_container');
$replay->kick($replayBase, 'php-8.5', 'php85_container');
assert_true($replayStarted === ['imagick'], 'replay queues one missing extension and skips a busy service');

$chainBase = sys_get_temp_dir() . '/ext-chain-' . bin2hex(random_bytes(4));
mkdir($chainBase, 0775, true);
ExtensionManifest::add($chainBase, 'php-8.5', 'redis');
ExtensionManifest::add($chainBase, 'php-8.5', 'imagick');
ExtensionManifest::add($chainBase, 'php-8.5', 'mongodb');
$chainStarted = [];
$chainJobs = new ExtensionJobs(
    static function (string $container, string $action, string $extension) use (&$chainStarted): string {
        $chainStarted[] = $extension;

        return 'exec-' . $extension;
    },
    static fn (string $id): array => ['Running' => false, 'ExitCode' => 0],
);
$chain = new ExtensionReplay($chainJobs, static function (string $container) use (&$chainStarted): array {
    return array_merge(['redis'], $chainStarted);
});
$chainJobs->setReplay($chain);
$chain->kick($chainBase, 'php-8.5', 'php85_container');
$chainJobs->reconcileService($chainBase, 'php-8.5');
assert_true($chainStarted === ['imagick', 'mongodb'], 'finished replay install queues the next extension');

$reloadBase = sys_get_temp_dir() . '/ext-reload-' . bin2hex(random_bytes(4));
mkdir($reloadBase . '/status', 0775, true);
$reloadCalls = [];
$reloadJobs = new ExtensionJobs(
    static fn (string $container, string $action, string $extension): string => 'exec-reload',
    static fn (string $id): array => ['Running' => false, 'ExitCode' => 0],
    static function (string $container) use (&$reloadCalls): bool {
        $reloadCalls[] = $container;

        return true;
    },
);
$reloadJobs->begin($reloadBase, 'php-8.5', 'install-ext', 'imagick', 'php85_container');
$reloadJobs->reconcileService($reloadBase, 'php-8.5');
assert_true($reloadCalls === ['php85_container'], 'successful extension install reloads php-fpm once');
$reloadFailCalls = [];
$reloadFailBase = sys_get_temp_dir() . '/ext-reload-fail-' . bin2hex(random_bytes(4));
mkdir($reloadFailBase . '/status', 0775, true);
$reloadFailJobs = new ExtensionJobs(
    static fn (string $container, string $action, string $extension): string => 'exec-reload-fail',
    static fn (string $id): array => ['Running' => false, 'ExitCode' => 1],
    static function (string $container) use (&$reloadFailCalls): bool {
        $reloadFailCalls[] = $container;

        return false;
    },
);
$reloadFailJobs->begin($reloadFailBase, 'php-8.5', 'uninstall-ext', 'imagick', 'php85_container');
$reloadFailJobs->reconcileService($reloadFailBase, 'php-8.5');
assert_true($reloadFailCalls === [], 'failed extension command does not reload php-fpm');
$reloadLogCalls = [];
$reloadLogBase = sys_get_temp_dir() . '/ext-reload-log-' . bin2hex(random_bytes(4));
mkdir($reloadLogBase . '/status', 0775, true);
$reloadLogJobs = new ExtensionJobs(
    static fn (string $container, string $action, string $extension): string => 'exec-reload-log',
    static fn (string $id): array => ['Running' => false, 'ExitCode' => 0],
    static function (string $container) use (&$reloadLogCalls): bool {
        $reloadLogCalls[] = $container;

        return false;
    },
);
$reloadLogJobs->begin($reloadLogBase, 'php-8.5', 'install-ext', 'imagick', 'php85_container');
$reloadLogJobs->reconcileService($reloadLogBase, 'php-8.5');
assert_true($reloadLogCalls === ['php85_container'], 'reload is still attempted when the signal fails');
assert_true(
    str_contains((string) file_get_contents($reloadLogBase . '/status/php-8.5.last-install.log'), 'php-fpm reload failed'),
    'a failed php-fpm reload is written to the extension log',
);

$phpTmp = sys_get_temp_dir() . '/php-runtime-' . bin2hex(random_bytes(4));
mkdir($phpTmp . '/requests', 0775, true);
mkdir($phpTmp . '/status', 0775, true);

$repoRoot = dirname(__DIR__, 4);
if (!is_dir($repoRoot . '/compose')) {
    $repoRoot = '/var/host-project';
}
$phpRuntime = new PhpRuntime($phpTmp, $jobs, $extensions, $repoRoot);
$phpCreate = $phpRuntime->request('php-8.5', 'create');
assert_true(strlen($phpCreate) === 32, 'php create request id');
assert_true($phpRuntime->hasBlockingRequests('php-8.5'), 'php create blocks');
assert_true((glob($phpTmp . '/requests/*.json') ?: []) === [], 'php request wrote no files');
try {
    $phpRuntime->request('php-8.4', 'create');
    assert_true(false, 'second compose must be busy');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.busy', 'php compose lock is exclusive');
}
$extId = $phpRuntime->request('php-8.4', 'install-ext', 'redis');
assert_true(strlen($extId) === 32, 'extension on another service is allowed');
try {
    $phpRuntime->request('php-8.5', 'install-ext', 'redis');
    assert_true(false, 'extension on compose target must be busy');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'php_controller.busy', 'extension blocked by compose on same service');
}
$staleBase = sys_get_temp_dir() . '/stale-lock-' . bin2hex(random_bytes(4));
mkdir($staleBase . '/status', 0775, true);
$stalePath = JobLock::path($staleBase, JobLock::COMPOSE);
file_put_contents($stalePath, json_encode([
    'service' => 'mysql',
    'action' => 'create',
    'request_id' => str_repeat('a', 32),
    'container_id' => '',
    'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 30),
]) . "\n");
$staleJobs = new ComposeJobs(static fn (): string => 'helper-test');
$staleJobs->reconcile($staleBase);
assert_true(!is_file($stalePath), 'lock without container id older than 15s is removed');

$supervisorTmp = sys_get_temp_dir() . '/supervisor-runtime-' . bin2hex(random_bytes(4));
mkdir($supervisorTmp . '/status', 0775, true);
$supervisorRuntime = new SupervisorRuntime($supervisorTmp, $repoRoot, $jobs);
$supervisorCreate = $supervisorRuntime->request('supervisor-8.5', 'create');
assert_true(strlen($supervisorCreate) === 32, 'supervisor create request id');
assert_true((glob($supervisorTmp . '/requests/*.json') ?: []) === [], 'supervisor request wrote no files');

$nginxTmp = sys_get_temp_dir() . '/nginx-mgmt-' . bin2hex(random_bytes(4));
mkdir($nginxTmp . '/requests', 0775, true);
mkdir($nginxTmp . '/status', 0775, true);
file_put_contents($nginxTmp . '/requests/aaa__nginx__start.json', "{}\n");
$nginxBusyDown = new NginxManagement($nginxTmp, '', '', $jobs);
$nginxStatusDown = $nginxBusyDown->status();
assert_true(($nginxStatusDown['state'] ?? '') !== 'busy', 'nginx not busy from a leftover request file');
assert_true(is_string($nginxStatusDown['ip'] ?? null), 'nginx status carries container ip');
@unlink($nginxTmp . '/requests/aaa__nginx__start.json');
assert_true((glob($nginxTmp . '/requests/*.json') ?: []) === [], 'nginx request wrote no files');

$envFile = $nginxTmp . '/.env';
file_put_contents($envFile, "HOSTS_FILE=/etc/hosts\nNGINX_HTTP_PORT=80");
assert_true(\Manager\Support\ComposeEnv::get('HOSTS_FILE', $envFile) === '/etc/hosts', 'compose env reads key');
assert_true(\Manager\Support\ComposeEnv::get('MISSING', $envFile) === null, 'compose env missing key');
\Manager\Support\ComposeEnv::set(['NGINX_HTTP_PORT' => '8081', 'NGINX_SCALE' => '1'], $envFile);
assert_true(
    file_get_contents($envFile) === "HOSTS_FILE=/etc/hosts\nNGINX_HTTP_PORT=8081\nNGINX_SCALE=1\n",
    'compose env replaces in place and appends'
);
$nginxPorts = new NginxManagement($nginxTmp, '', '', $jobs, $envFile);
assert_true($nginxPorts->ports() === ['http_port' => 8081, 'https_port' => 443], 'nginx ports from env with default');
foreach ([[0, 443], [80, 80], ['80', 443], [80, 70000]] as [$badHttp, $badHttps]) {
    try {
        $nginxPorts->updatePorts($badHttp, $badHttps);
        assert_true(false, 'nginx rejects ports ' . json_encode([$badHttp, $badHttps]));
    } catch (HttpException $e) {
        assert_true($e->errorKey() === 'ports.invalid', 'nginx rejects ports ' . json_encode([$badHttp, $badHttps]));
    }
}
assert_true($nginxPorts->updatePorts(8000, 8443) === '', 'nginx ports saved without recreate when not created');
assert_true($nginxPorts->ports() === ['http_port' => 8000, 'https_port' => 8443], 'nginx ports persisted');

use Manager\Support\HostPorts;

foreach ([[8080, 443, 'manager'], [8000, 3306, 'mysql']] as [$cHttp, $cHttps, $cOwner]) {
    try {
        $nginxPorts->updatePorts($cHttp, $cHttps);
        assert_true(false, 'nginx port conflict with ' . $cOwner);
    } catch (HttpException $e) {
        assert_true(
            $e->errorKey() === 'ports.conflict' && ($e->parameters()['service'] ?? '') === $cOwner,
            'nginx port conflict with ' . $cOwner
        );
    }
}
assert_true(HostPorts::read('mysql', $envFile) === ['main' => 3306], 'host ports default when unset');
HostPorts::save('mysql', ['main' => 13306], $envFile);
assert_true(HostPorts::read('mysql', $envFile) === ['main' => 13306], 'host ports saved');
try {
    HostPorts::save('postgres', ['main' => 13306], $envFile);
    assert_true(false, 'host ports reject port used by another service');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'ports.conflict', 'host ports reject port used by another service');
}
try {
    HostPorts::save('rabbitmq', ['amqp' => 5672], $envFile);
    assert_true(false, 'host ports require every key');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'ports.invalid', 'host ports require every key');
}
// Nginx and Apache may share 80/443 (only one runs then); other services still conflict with them.
HostPorts::save('nginx', ['http' => 80, 'https' => 443], $envFile);
HostPorts::save('apache', ['http' => 80, 'https' => 443], $envFile);
assert_true(HostPorts::read('apache', $envFile) === ['http' => 80, 'https' => 443], 'apache may share ports with nginx');
try {
    HostPorts::save('mailpit', ['smtp' => 1025, 'web' => 80], $envFile);
    assert_true(false, 'web server port conflicts with other services');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'ports.conflict', 'web server port conflicts with other services');
}
$repoComposeDir = $repoRoot . '/compose';
foreach (array_keys(HostPorts::MAP) as $portService) {
    if ($portService === 'nginx') {
        continue;
    }
    assert_true(
        HostPorts::configurable($portService, $repoComposeDir . '/' . $portService . '.yml'),
        'compose/' . $portService . '.yml interpolates its host port variables'
    );
}
assert_true(HostPorts::configurable('nginx', $repoRoot . '/docker-compose.yml'), 'docker-compose.yml interpolates nginx ports');
$handEdited = $nginxTmp . '/redis.yml';
file_put_contents($handEdited, "services:\n  redis:\n    ports:\n      - \"6379:6379\"\n");
assert_true(!HostPorts::configurable('redis', $handEdited), 'hand-edited compose file is not port configurable');
$infraPorts = new \Manager\Models\InfraRuntime($nginxTmp, $jobs);
try {
    $infraPorts->updatePorts('redis', ['main' => 16379], $envFile, $handEdited);
    assert_true(false, 'infra ports refuse non-configurable compose file');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'ports.not_configurable', 'infra ports refuse non-configurable compose file');
}
assert_true(
    $infraPorts->updatePorts('redis', ['main' => 16379], $envFile, $repoComposeDir . '/redis.yml') === '',
    'infra ports saved without recreate when not created'
);
assert_true(HostPorts::read('redis', $envFile) === ['main' => 16379], 'infra ports persisted');

file_put_contents($infraTmp . '/requests/ccc__mysql__start.json', "{}\n");
$infraBusyDown = new InfraRuntime($infraTmp, $jobs);
$downStatuses = $infraBusyDown->statuses();
assert_true(($downStatuses['mysql']['state'] ?? '') !== 'busy', 'mysql not busy overlay when daemon down');

file_put_contents($phpTmp . '/requests/ddd__php-8.5__start.json', "{}\n");
$cleanPhp = sys_get_temp_dir() . '/php-clean-' . bin2hex(random_bytes(4));
mkdir($cleanPhp . '/requests', 0775, true);
mkdir($cleanPhp . '/status', 0775, true);
file_put_contents($cleanPhp . '/requests/ddd__php-8.5__start.json', "{}\n");
$cleanRuntime = new PhpRuntime($cleanPhp, $jobs, $extensions, $repoRoot);
$phpStatusesDown = $cleanRuntime->statuses();
assert_true(($phpStatusesDown['php-8.5']['state'] ?? '') !== 'busy', 'leftover request file does not mark PHP busy');

$dcDefaults = DockerConnection::defaults();
assert_true($dcDefaults['mode'] === DockerConnection::MODE_LOCAL, 'docker connection default mode local');
assert_true($dcDefaults['tcp']['port'] === 2376, 'docker connection default tcp port');
assert_true($dcDefaults['ssh']['port'] === 22, 'docker connection default ssh port');
assert_true($dcDefaults['remote_project_path'] === '', 'docker connection default remote path empty');

$dcNormalized = DockerConnection::normalize([
    'mode' => 'bogus',
    'tcp' => ['host' => '  example.com ', 'port' => 99999, 'tls' => false],
    'ssh' => ['user' => ' u ', 'host' => ' h ', 'port' => 0],
    'remote_project_path' => '/tmp/project/',
]);
assert_true($dcNormalized['mode'] === DockerConnection::MODE_LOCAL, 'normalize falls back to local');
assert_true($dcNormalized['tcp']['host'] === 'example.com', 'normalize trims tcp host');
assert_true($dcNormalized['tcp']['port'] === 65535, 'normalize clamps tcp port high');
assert_true($dcNormalized['tcp']['tls'] === false, 'normalize keeps tls false');
assert_true($dcNormalized['ssh']['user'] === 'u', 'normalize trims ssh user');
assert_true($dcNormalized['ssh']['port'] === 1, 'normalize clamps ssh port low');
assert_true($dcNormalized['remote_project_path'] === '/tmp/project', 'normalize trims remote trailing slash');

$dcLocal = new DockerConnection(static fn (): array => DockerConnection::defaults());
$dcLocal->validate(DockerConnection::defaults());
assert_true(true, 'validate accepts local defaults');

try {
    $dcLocal->validate(DockerConnection::normalize([
        'mode' => DockerConnection::MODE_TCP,
        'tcp' => ['host' => '', 'port' => 2376, 'tls' => false],
        'remote_project_path' => '/remote/project',
    ]));
    assert_true(false, 'validate tcp must require host');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'docker_connection.tcp_host_required', 'tcp host required key');
}

try {
    $dcLocal->validate(DockerConnection::normalize([
        'mode' => DockerConnection::MODE_TCP,
        'tcp' => ['host' => 'docker.example', 'port' => 2376, 'tls' => true, 'ca' => '', 'cert' => '', 'key' => ''],
        'remote_project_path' => '/remote/project',
    ]));
    assert_true(false, 'validate tcp tls must require files');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'docker_connection.tls_files_required', 'tls files required key');
}

try {
    $dcLocal->validate(DockerConnection::normalize([
        'mode' => DockerConnection::MODE_SSH,
        'ssh' => ['user' => '', 'host' => 'remote', 'port' => 22, 'identity_file' => ''],
        'remote_project_path' => '/remote/project',
    ]));
    assert_true(false, 'validate ssh must require user/host');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'docker_connection.ssh_required', 'ssh required key');
}

try {
    $dcLocal->validate(DockerConnection::normalize([
        'mode' => DockerConnection::MODE_TCP,
        'tcp' => ['host' => 'docker.example', 'port' => 2375, 'tls' => false],
        'remote_project_path' => '',
    ]));
    assert_true(false, 'validate remote must require project path');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'docker_connection.remote_project_required', 'remote project required key');
}

$dcTlsDir = sys_get_temp_dir() . '/docker-tls-' . bin2hex(random_bytes(4));
mkdir($dcTlsDir, 0775, true);
$dcCa = $dcTlsDir . '/ca.pem';
$dcCert = $dcTlsDir . '/cert.pem';
$dcKey = $dcTlsDir . '/key.pem';
file_put_contents($dcCa, "ca\n");
file_put_contents($dcCert, "cert\n");
file_put_contents($dcKey, "key\n");
$dcId = $dcTlsDir . '/id_ed25519';
file_put_contents($dcId, "key\n");

$dcTcpOk = DockerConnection::normalize([
    'mode' => DockerConnection::MODE_TCP,
    'tcp' => ['host' => 'docker.example', 'port' => 2376, 'tls' => true, 'ca' => $dcCa, 'cert' => $dcCert, 'key' => $dcKey],
    'remote_project_path' => '/opt/web',
]);
$dcLocal->validate($dcTcpOk);
assert_true(true, 'validate accepts complete tcp_tls');
assert_true(DockerConnection::labelFor($dcTcpOk) === 'tcp://docker.example:2376', 'tcp label');
assert_true(DockerConnection::projectPathFor($dcTcpOk) === '/opt/web', 'tcp project path');

$dcSshOk = DockerConnection::normalize([
    'mode' => DockerConnection::MODE_SSH,
    'ssh' => ['user' => 'deploy', 'host' => 'builder', 'port' => 2222, 'identity_file' => $dcId],
    'remote_project_path' => '/opt/web',
]);
$dcLocal->validate($dcSshOk);
assert_true(true, 'validate accepts complete ssh');
assert_true(DockerConnection::labelFor($dcSshOk) === 'ssh://deploy@builder:2222', 'ssh label');
assert_true(DockerConnection::projectPathFor(DockerConnection::defaults()) === null, 'local project path null');

$dcRuntime = sys_get_temp_dir() . '/docker-conn-rt-' . bin2hex(random_bytes(4));
$dcPhpRt = sys_get_temp_dir() . '/docker-conn-php-' . bin2hex(random_bytes(4));
mkdir($dcRuntime, 0775, true);
mkdir($dcPhpRt, 0775, true);
$prevRuntime = getenv('MANAGER_RUNTIME_PATH');
$prevPhpCtrl = getenv('MANAGER_PHP_CONTROLLER_PATH');
putenv('MANAGER_RUNTIME_PATH=' . $dcRuntime);
putenv('MANAGER_PHP_CONTROLLER_PATH=' . $dcPhpRt);
$savedCfg = null;
$dcSaveModel = new DockerConnection(
    function () use (&$savedCfg): array {
        return $savedCfg ?? DockerConnection::defaults();
    },
    function (array $cfg) use (&$savedCfg): void {
        $savedCfg = $cfg;
    },
);
$saved = $dcSaveModel->save([
    'mode' => DockerConnection::MODE_TCP,
    'tcp' => ['host' => 'docker.example', 'port' => 2376, 'tls' => true, 'ca' => $dcCa, 'cert' => $dcCert, 'key' => $dcKey],
    'remote_project_path' => '/opt/web',
]);
assert_true($saved['mode'] === DockerConnection::MODE_TCP, 'save returns tcp mode');
assert_true($saved['updated_at'] !== '', 'save sets updated_at');
assert_true(is_string($savedCfg) === false && is_array($savedCfg), 'save invoked saver');
$dcEnvFile = $dcPhpRt . '/docker.env';
assert_true(is_file($dcEnvFile), 'save wrote docker.env');
$dcEnvBody = (string) file_get_contents($dcEnvFile);
assert_true(str_contains($dcEnvBody, 'DOCKER_HOST=tcp://docker.example:2376'), 'docker.env DOCKER_HOST');
assert_true(str_contains($dcEnvBody, 'DOCKER_TLS_VERIFY=1'), 'docker.env TLS verify');
assert_true(str_contains($dcEnvBody, 'DOCKER_CERT_PATH=' . $dcTlsDir), 'docker.env cert path');
assert_true(str_contains($dcEnvBody, 'HOST_PROJECT_PATH=/opt/web'), 'docker.env remote project path');
assert_true(
    DockerExec::daemonBindPath('D:\\Project\\Docker\\devcove') === '/run/desktop/mnt/host/d/Project/Docker/devcove',
    'windows backslash bind path'
);
assert_true(
    DockerExec::daemonBindPath('D:/Project/Docker/devcove') === '/run/desktop/mnt/host/d/Project/Docker/devcove',
    'windows slash bind path'
);
assert_true(
    DockerExec::daemonBindPath('/Users/me/devcove') === '/Users/me/devcove',
    'macos bind path unchanged'
);
assert_true(
    DockerExec::daemonBindPath('/opt/web') === '/opt/web',
    'linux bind path unchanged'
);
assert_true(!str_contains($dcEnvBody, 'DOCKER_TLS_VERIFY=0'), 'tls docker.env does not use verify=0');

$dcSaveModel->save(['mode' => DockerConnection::MODE_LOCAL]);
$localEnv = (string) file_get_contents($dcEnvFile);
assert_true(str_contains($localEnv, 'DOCKER_HOST=unix:///var/run/docker.sock'), 'local docker.env host');
assert_true(!preg_match('/^DOCKER_TLS_VERIFY=/m', $localEnv), 'local docker.env does not set DOCKER_TLS_VERIFY');
assert_true(str_contains($localEnv, 'unset DOCKER_TLS_VERIFY'), 'local docker.env unsets TLS verify');
assert_true(str_contains($localEnv, 'unset DOCKER_CERT_PATH'), 'local docker.env unsets cert path');

$dcSaveModel->save([
    'mode' => DockerConnection::MODE_TCP,
    'tcp' => ['host' => 'docker.example', 'port' => 2375, 'tls' => false],
    'remote_project_path' => '/opt/web',
]);
$plainTcpEnv = (string) file_get_contents($dcEnvFile);
assert_true(str_contains($plainTcpEnv, 'DOCKER_HOST=tcp://docker.example:2375'), 'plain tcp docker.env host');
assert_true(!preg_match('/^DOCKER_TLS_VERIFY=/m', $plainTcpEnv), 'plain tcp does not set DOCKER_TLS_VERIFY');
assert_true(str_contains($plainTcpEnv, 'unset DOCKER_TLS_VERIFY'), 'plain tcp unsets TLS verify');

if (DockerLiveState::available()) {
    DockerLiveState::resetCache();
    $staleBusy = DockerLiveState::apply([
        'state' => 'busy',
        'message_key' => 'php_controller.action_failed',
        'updated_at' => '2020-01-01T00:00:00Z',
    ], 'mailpit_container_missing_for_test', 'php_controller.status_refreshed');
    assert_true(($staleBusy['state'] ?? '') === 'not_created', 'stale busy follows live not_created');
    assert_true(($staleBusy['updated_at'] ?? '') === '2020-01-01T00:00:00Z', 'live override keeps updated_at stable for SSE fingerprints');
}

$controllerScript = dirname(__DIR__, 4) . '/scripts/php/php-controller.sh';
if (!is_file($controllerScript)) {
    $controllerScript = '/var/host-project/scripts/php/php-controller.sh';
}
assert_true(is_file($controllerScript), 'php-controller script readable');
$controllerBody = (string) file_get_contents($controllerScript);
assert_true(preg_match('/\nwrite_status\(\) \{.*?\n\}/s', $controllerBody, $writeStatusMatch) === 1, 'write_status function found');
$probeDir = sys_get_temp_dir() . '/write-status-probe-' . bin2hex(random_bytes(4));
mkdir($probeDir, 0775, true);
$probe = $probeDir . '/probe.sh';
file_put_contents($probe, "#!/bin/sh\nset -u\nSTATUS_DIR=" . escapeshellarg($probeDir) . "\n" . $writeStatusMatch[0] . "\nstate=\"\"\nwrite_status mailpit busy php_controller.processing abcdef\n[ -z \"\$state\" ]\n");
chmod($probe, 0755);
exec($probe, $probeOut, $probeCode);
assert_true($probeCode === 0, 'write_status does not clobber caller state');
$probeStatus = json_decode((string) file_get_contents($probeDir . '/mailpit.json'), true);
assert_true(is_array($probeStatus) && ($probeStatus['state'] ?? '') === 'busy', 'write_status still records busy');
$dcStatus = $dcSaveModel->status(false);
assert_true(($dcStatus['effective']['mode'] ?? '') === DockerConnection::MODE_TCP, 'status effective mode');
assert_true(array_key_exists('reachable', $dcStatus) && $dcStatus['reachable'] === null, 'status without probe leaves reachable null');
if ($prevRuntime === false) {
    putenv('MANAGER_RUNTIME_PATH');
} else {
    putenv('MANAGER_RUNTIME_PATH=' . $prevRuntime);
}
if ($prevPhpCtrl === false) {
    putenv('MANAGER_PHP_CONTROLLER_PATH');
} else {
    putenv('MANAGER_PHP_CONTROLLER_PATH=' . $prevPhpCtrl);
}

$routes = require dirname(__DIR__) . '/routes.php';
$phpControllerRouteKeys = [];
$dockerConnectionRouteKeys = [];
foreach ($routes as $route) {
    if (($route[1] ?? '') === '/php-controller'
        || str_starts_with((string) ($route[1] ?? ''), '/php-controller/')) {
        $phpControllerRouteKeys[] = ($route[0] ?? '') . ' ' . ($route[1] ?? '');
    }
    if (($route[1] ?? '') === '/docker-connection'
        || str_starts_with((string) ($route[1] ?? ''), '/docker-connection/')) {
        $dockerConnectionRouteKeys[] = ($route[0] ?? '') . ' ' . ($route[1] ?? '');
    }
}
assert_true($phpControllerRouteKeys === [], 'daemon php-controller routes removed');
assert_true(in_array('GET /docker-connection', $dockerConnectionRouteKeys, true), 'GET /docker-connection route registered');
assert_true(in_array('PUT /docker-connection', $dockerConnectionRouteKeys, true), 'PUT /docker-connection route registered');
assert_true(in_array('POST /docker-connection/test', $dockerConnectionRouteKeys, true), 'POST /docker-connection/test route registered');

$bootCtrl = new class extends \Manager\Controllers\Controller {
    public function payload(): array
    {
        return $this->bootstrapPayload();
    }
};
$boot = $bootCtrl->payload();
assert_true(!isset($boot['php_controller_daemon']), 'bootstrap has no php-controller daemon');

use Manager\Models\SourceLogs;

assert_true(SourceLogs::normalizeRelative('storage/logs') === 'storage/logs', 'log path keeps relative dir');
assert_true(SourceLogs::normalizeRelative('/storage/logs/') === 'storage/logs', 'log path trims slashes');
assert_true(SourceLogs::normalizeRelative('../secret') === null, 'log path rejects traversal');
assert_true(SourceLogs::normalizeRelative('storage//logs') === null, 'log path rejects empty segment');
assert_true(SourceLogs::detectFramework('/var/www/source/shop/public') === 'laravel', 'detect laravel from public');
assert_true(SourceLogs::detectFramework('/var/www/source/shop/web') === 'yii', 'detect yii from web');
assert_true(SourceLogs::detectFramework('/var/www/source/shop/webroot') === 'cakephp', 'detect cakephp from webroot');
assert_true(SourceLogs::detectFramework('/var/www/source/shop') === 'plain', 'detect plain project root');
assert_true(SourceLogs::frameworkOf(['SERVER_PATH' => '/var/www/source/shop/public']) === 'laravel', 'old source guesses laravel');
assert_true(
    SourceLogs::effectiveRelative(['SERVER_PATH' => '/var/www/source/shop/public']) === 'storage/logs',
    'old source uses laravel preset',
);
assert_true(
    SourceLogs::effectiveRelative([
        'SERVER_PATH' => '/var/www/source/shop/public',
        'FRAMEWORK' => 'symfony',
        'LOG_PATH' => 'var/log/custom.log',
    ]) === 'var/log/custom.log',
    'log path override wins',
);

$sourceRoot = sys_get_temp_dir() . '/mgr-source-logs-' . bin2hex(random_bytes(4));
$appDir = $sourceRoot . '/server/source/shop';
mkdir($appDir . '/storage/logs', 0775, true);
file_put_contents($appDir . '/storage/logs/laravel.log', "hello log\nline two\n");
file_put_contents($appDir . '/storage/logs/queue.log', "queue\n");
$outside = sys_get_temp_dir() . '/mgr-source-logs-out-' . bin2hex(random_bytes(4));
mkdir($outside, 0775, true);
file_put_contents($outside . '/secret.log', "secret\n");
symlink($outside . '/secret.log', $appDir . '/storage/logs/secret.log');
$envFile = $sourceRoot . '/env.json';
$shop = [
    'APP_NAME' => 'shop',
    'DOMAIN_NAME' => 'shop.test',
    'SERVER_PATH' => '/var/www/source/shop/public',
    'CONTAINER_PHP_VERSION' => 'php8.5_container',
    'ENABLED' => true,
    'SSL_ENABLED' => false,
];
file_put_contents($envFile, json_encode(['SERVER_NAME2' => $shop], JSON_THROW_ON_ERROR));
$sourceLogs = new SourceLogs($sourceRoot, new EnvConfig($envFile));
assert_true(
    $sourceLogs->hostProjectDir('/var/www/source/shop/public') === $appDir,
    'host path maps container source dir',
);
$described = $sourceLogs->describe('SERVER_NAME2', $shop);
assert_true($described['framework'] === 'laravel', 'missing framework detects laravel');
assert_true($described['framework_stored'] === false, 'detected framework is not stored');
assert_true($described['kind'] === 'directory', 'laravel preset is a directory');
assert_true(count($described['files']) === 2, 'symlink outside project is skipped');
$names = array_column($described['files'], 'name');
assert_true(in_array('laravel.log', $names, true) && !in_array('secret.log', $names, true), 'only inside log files');
$read = $sourceLogs->read('SERVER_NAME2', 'laravel.log', 50);
assert_true(str_contains((string) ($read['log']['content'] ?? ''), 'hello log'), 'tail reads laravel.log');
file_put_contents($appDir . '/storage/logs/laravel.log', str_repeat("big line\n", (int) (SourceLogs::EDIT_MAX_BYTES / 9) + 2));
try {
    $sourceLogs->read('SERVER_NAME2', 'laravel.log', 50, true);
    assert_true(false, 'full read rejects a log over the edit limit');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'source_logs.too_large', 'huge log is too large to edit');
}
assert_true(str_contains((string) ($sourceLogs->read('SERVER_NAME2', 'laravel.log', 50)['log']['content'] ?? ''), 'big line'), 'tail still reads a huge log');
$cleared = $sourceLogs->clear('SERVER_NAME2', 'laravel.log');
assert_true(($cleared['log']['content'] ?? 'x') === '', 'clear truncates log file');
assert_true(is_file($appDir . '/storage/logs/laravel.log'), 'clear keeps the file');
$written = $sourceLogs->write('SERVER_NAME2', 'laravel.log', "edited line\n");
assert_true(($written['log']['content'] ?? '') === "edited line\n", 'write replaces log contents');
assert_true(($written['log']['full'] ?? false) === true, 'write returns the full file');
$deleted = $sourceLogs->delete('SERVER_NAME2', 'laravel.log');
assert_true(!is_file($appDir . '/storage/logs/laravel.log'), 'delete removes the log file');
$left = array_column($deleted['source']['files'] ?? [], 'name');
assert_true(!in_array('laravel.log', $left, true) && in_array('queue.log', $left, true), 'delete drops only that file');
try {
    $sourceLogs->delete('SERVER_NAME2', 'secret.log');
    assert_true(false, 'delete rejects file outside the list');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'source_logs.file_missing', 'outside log file is missing');
}
try {
    $sourceLogs->saveConfig('SERVER_NAME2', 'custom', '../etc/passwd');
    assert_true(false, 'save rejects traversal');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'validation.failed', 'traversal is validation failed');
    assert_true(isset($e->fields()['log_path']), 'traversal error on log_path');
}
try {
    $sourceLogs->saveConfig('SERVER_NAME2', 'custom', '');
    assert_true(false, 'custom framework requires a path');
} catch (HttpException $e) {
    assert_true(isset($e->fields()['log_path']), 'empty custom path is required');
}
$saved = $sourceLogs->saveConfig('SERVER_NAME2', 'symfony', 'var/log');
assert_true($saved['framework'] === 'symfony' && $saved['log_path'] === 'var/log', 'save stores framework and path');
$storedServers = json_decode((string) file_get_contents($envFile), true);
assert_true(($storedServers['SERVER_NAME2']['FRAMEWORK'] ?? '') === 'symfony', 'env keeps FRAMEWORK');
assert_true(($storedServers['SERVER_NAME2']['LOG_PATH'] ?? '') === 'var/log', 'env keeps LOG_PATH');

$envKeep = new EnvConfig($envFile);
$kept = $envKeep->validate([
    'app_name' => 'shop',
    'domain_name' => 'shop.test',
    'server_path' => '/var/www/source/shop/public',
    'php_version' => 'php-8.5',
    'enabled' => true,
], ['SERVER_NAME2' => $storedServers['SERVER_NAME2']], 'SERVER_NAME2');
assert_true(($kept['server']['FRAMEWORK'] ?? '') === 'symfony', 'validate keeps FRAMEWORK');
assert_true(($kept['server']['LOG_PATH'] ?? '') === 'var/log', 'validate keeps LOG_PATH');
$clearedPath = $envKeep->validate([
    'app_name' => 'shop',
    'domain_name' => 'shop.test',
    'server_path' => '/var/www/source/shop/public',
    'php_version' => 'php-8.5',
    'framework' => 'laravel',
    'log_path' => '',
], ['SERVER_NAME2' => $storedServers['SERVER_NAME2']], 'SERVER_NAME2');
assert_true(($clearedPath['server']['FRAMEWORK'] ?? '') === 'laravel', 'validate stores framework');
assert_true(!isset($clearedPath['server']['LOG_PATH']), 'empty log_path clears override');

$hasSourceLogs = false;
foreach ($routes as $route) {
    if (($route[0] ?? null) === 'GET' && ($route[1] ?? null) === '/sources/logs') {
        $hasSourceLogs = true;
        break;
    }
}
assert_true($hasSourceLogs, 'GET /sources/logs route registered');

$hasLogStream = false;
foreach ($routes as $route) {
    if (($route[0] ?? null) === 'GET' && str_contains((string) ($route[1] ?? ''), '/logs/stream')) {
        $hasLogStream = true;
        break;
    }
}
assert_true($hasLogStream, 'GET source log stream route registered');

$hasSupervisorStream = false;
foreach ($routes as $route) {
    if (
        ($route[0] ?? null) === 'GET'
        && str_contains((string) ($route[1] ?? ''), '/supervisor/')
        && str_ends_with((string) ($route[1] ?? ''), '/logs/stream')
    ) {
        $hasSupervisorStream = true;
        break;
    }
}
assert_true($hasSupervisorStream, 'GET supervisor log stream route registered');

$supRoot = sys_get_temp_dir() . '/mgr-sup-' . bin2hex(random_bytes(4));
mkdir($supRoot . '/compose', 0775, true);
mkdir($supRoot . '/logs/supervisor-8.5', 0775, true);
file_put_contents($supRoot . '/compose/php-8.5.yml', "name: test\n");
file_put_contents($supRoot . '/logs/supervisor-8.5/supervisord.log', "ready\n");
$supervisorLogs = new SupervisorRuntime($supRoot, $supRoot);
$supervisorLogPath = $supervisorLogs->resolveLogPath('supervisor-8.5', 'supervisord.log');
assert_true(str_ends_with($supervisorLogPath, '/supervisord.log'), 'supervisor log path resolves');
try {
    $supervisorLogs->resolveLogPath('supervisor-8.5', '../compose/php-8.5.yml');
    assert_true(false, 'supervisor log rejects traversal');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'supervisor.invalid_log', 'supervisor log rejects traversal');
}

$followFile = sys_get_temp_dir() . '/mgr-follow-' . bin2hex(random_bytes(4)) . '.log';
file_put_contents($followFile, "one\n");
$followLogs = new SourceLogs();
$followStat = stat($followFile);
$followInode = (int) ($followStat['ino'] ?? 0);
$followOffset = (int) ($followStat['size'] ?? 0);
$idle = $followLogs->readFollowChunk($followFile, $followOffset, $followInode);
assert_true(($idle['event'] ?? '') === 'append' && ($idle['content'] ?? 'x') === '', 'follow idle sends no bytes');
file_put_contents($followFile, "two\n", FILE_APPEND);
$appended = $followLogs->readFollowChunk($followFile, $followOffset, $followInode);
assert_true(($appended['content'] ?? '') === "two\n", 'follow appends new bytes');
file_put_contents($followFile, 'x');
$reset = $followLogs->readFollowChunk($followFile, 100, $followInode);
assert_true(($reset['event'] ?? '') === 'reset' && ($reset['content'] ?? '') === 'x', 'follow reset after truncate');
unlink($followFile);
$gone = $followLogs->readFollowChunk($followFile, 0, $followInode);
assert_true(($gone['event'] ?? '') === 'gone', 'follow ends when file disappears');

$rewriteDir = sys_get_temp_dir() . '/compose-rewrite-' . bin2hex(random_bytes(4));
mkdir($rewriteDir, 0775, true);
file_put_contents($rewriteDir . '/in.yml', <<<'YAML'
services:
  demo:
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock:ro
      - ./scripts:/scripts:ro
      - .:/var/host-project
      - ${SOURCE_DIR:-./server/source}:/var/www/source
YAML);
$rewriteScript = <<<'SH'
host_project="$1"
in_file="$2"
repl=$(printf '%s' "$host_project" | sed -e 's/[\\&|]/\\&/g')
sed \
  -e "s|- \\./|- ${repl}/|g" \
  -e "s|- \\.:|- ${repl}:|g" \
  -e "s|:-\\./|:-${repl}/|g" \
  "$in_file"
SH;
$rewriteOut = [];
$rewriteCode = 0;
exec('sh -c ' . escapeshellarg($rewriteScript) . ' sh ' . escapeshellarg('/opt/project') . ' ' . escapeshellarg($rewriteDir . '/in.yml'), $rewriteOut, $rewriteCode);
$rewritten = implode("\n", $rewriteOut);
assert_true($rewriteCode === 0, 'compose path rewrite runs');
assert_true(str_contains($rewritten, '- /opt/project/scripts:/scripts:ro'), 'compose rewrite keeps list marker for ./');
assert_true(str_contains($rewritten, '- /opt/project:/var/host-project'), 'compose rewrite keeps list marker for .:');
assert_true(!preg_match('/^ {6}\//m', $rewritten), 'compose rewrite does not drop the dash');
assert_true(str_contains($rewritten, '- ${SOURCE_DIR:-/opt/project/server/source}:/var/www/source'), 'compose rewrite makes the SOURCE_DIR fallback a host path');
$rewriteSources = array_values(array_unique(array_filter([
    dirname(__DIR__, 4) . '/scripts/php/php-controller.sh',
    '/var/host-project/scripts/php/php-controller.sh',
    dirname(__DIR__) . '/Support/DockerExec.php',
], 'is_file')));
foreach ($rewriteSources as $rewriteSource) {
    $rewriteBody = (string) file_get_contents($rewriteSource);
    assert_true(str_contains($rewriteBody, 's|- \\\\./|- ${repl}/|'), basename($rewriteSource) . ' rewrite keeps list marker');
    assert_true(!str_contains($rewriteBody, 's|- \\\\./|${repl}/|'), basename($rewriteSource) . ' rewrite does not drop the dash');
    assert_true(str_contains($rewriteBody, 's|:-\\\\./|:-${repl}/|'), basename($rewriteSource) . ' rewrite covers ${VAR:-./…} fallbacks');
}

$statsBody = [
    'cpu_stats' => ['cpu_usage' => ['total_usage' => 3_000], 'system_cpu_usage' => 20_000, 'online_cpus' => 4],
    'memory_stats' => ['usage' => 500, 'limit' => 2000, 'stats' => ['inactive_file' => 100]],
];
$first = ContainerStats::compute($statsBody, null);
assert_true($first['stats']['cpu_percent'] === null, 'first stats poll has no cpu percent');
assert_true($first['stats']['mem_bytes'] === 400, 'memory excludes page cache');
assert_true($first['stats']['mem_limit'] === 2000, 'memory limit passes through');
$second = ContainerStats::compute($statsBody, ['cpu' => 2_000, 'system' => 10_000]);
assert_true($second['stats']['cpu_percent'] === 40.0, 'cpu percent from delta times cpus');

$ini = "memory_limit = 256M\n";
$xdebug = new PhpXdebug();
$on = $xdebug->render($ini, true, 9003);
assert_true(str_starts_with($on, "memory_limit = 256M\n"), 'keeps existing ini');
assert_true(str_contains($on, 'zend_extension=xdebug'), 'enables the zend extension');
assert_true(str_contains($on, 'xdebug.client_port=9003'), 'writes the client port');
assert_true(str_contains($on, 'xdebug.client_host=host.docker.internal'), 'IDE on the host');
assert_true(str_contains($on, 'xdebug.mode=debug'), 'debug mode');
$off = $xdebug->render($on, false, 9003);
assert_true(!str_contains($off, 'zend_extension=xdebug'), 'disable removes the block');
assert_true(str_starts_with($off, "memory_limit = 256M\n"), 'disable keeps the rest');
$again = $xdebug->render($on, true, 9004);
assert_true(substr_count($again, 'manager-xdebug-begin') === 1, 'one block only');
assert_true($xdebug->parse($again)['client_port'] === 9004, 'parse reads the port');
$badPort = false;
try {
    $xdebug->render($ini, true, 9000);
} catch (HttpException $e) {
    $badPort = $e->errorKey() === 'xdebug.invalid_port';
}
assert_true($badPort, 'reject FPM port 9000');

$trustRoot = sys_get_temp_dir() . '/mgr-ssl-trust-' . bin2hex(random_bytes(4));
mkdir($trustRoot . '/runtime', 0775, true);
$trustOut = (new SslTrust())->request($trustRoot, 'my-app', 'my-app.test');
assert_true(str_starts_with($trustOut['url'], 'devcove-ssl://issue?'), 'protocol url');
assert_true(is_file($trustRoot . '/runtime/ssl.trust'), 'request file written');
$trustRaw = json_decode((string) file_get_contents($trustRoot . '/runtime/ssl.trust'), true);
assert_true($trustRaw['app_name'] === 'my-app' && $trustRaw['domain_name'] === 'my-app.test', 'payload');
assert_true(hash_equals($trustRaw['token'], $trustOut['token']), 'token matches url');

$siteCron = new SiteCron();
$cronBody = $siteCron->render('abc123abc123', '/var/www/source/shop', 'php artisan schedule:run', 1);
assert_true(str_contains($cronBody, '[program:cron_abc123abc123]'), 'program name');
assert_true(str_contains($cronBody, 'directory=/var/www/source/shop'), 'directory');
assert_true(str_contains($cronBody, 'php artisan schedule:run'), 'command');
assert_true(str_contains($cronBody, 'sleep 60'), 'one minute is 60 seconds');
assert_true(str_contains($cronBody, '; manager-cron minutes=1'), 'marker keeps the interval');
$cronParsed = $siteCron->parse($cronBody);
assert_true($cronParsed['minutes'] === 1 && $cronParsed['command'] === 'php artisan schedule:run', 'parse round trip');
$badCron = false;
try {
    $siteCron->assertCommand('php artisan schedule:run; rm -rf /');
} catch (HttpException $e) {
    $badCron = $e->errorKey() === 'cron.invalid_command';
}
assert_true($badCron, 'reject shell separators');

$health = new SiteHealth();
assert_true($health->classifyHttp(200, 12, null)['state'] === 'up', '200 is up');
assert_true($health->classifyHttp(500, 4, null)['state'] === 'down', '500 is down');
assert_true($health->classifyHttp(0, 0, 'timeout')['state'] === 'error', 'transport error');
$containers = [
    ['name' => 'mysql_container', 'state' => 'running', 'ports' => [3306]],
    ['name' => 'other', 'state' => 'exited', 'ports' => [5432]],
];
assert_true($health->conflicts($containers, 'mysql_container', [3306]) === [], 'own running container is not a conflict');
$blocked = $health->conflicts($containers, 'postgres_container', [3306, 5432]);
assert_true(count($blocked) === 1 && $blocked[0]['port'] === 3306 && $blocked[0]['holder'] === 'mysql_container', 'other running publisher conflicts');

$dnsReject = static function (array $records): string {
    try {
        DnsRecords::validate($records, ['test', 'local']);
    } catch (HttpException $e) {
        return $e->errorKey();
    }
    return '';
};
$dnsOk = DnsRecords::validate([
    ['name' => ' API.Partner.com ', 'target' => 'mock_container'],
    ['name' => 'pay.partner.com', 'target' => '10.9.8.7'],
], ['test', 'local']);
assert_true($dnsOk[0] === ['name' => 'api.partner.com', 'target' => 'mock_container'], 'dns record normalized');
$dnsConf = DnsRecords::render($dnsOk);
assert_true(str_contains($dnsConf, "rewrite name exact api.partner.com. mock_container. answer auto\n"), 'dns container target renders rewrite');
assert_true(str_contains($dnsConf, "hosts {\n    10.9.8.7 pay.partner.com\n    fallthrough\n}"), 'dns ip target renders hosts');
assert_true(!str_contains(DnsRecords::render([]), 'hosts'), 'dns empty render has no hosts block');
assert_true($dnsReject([['name' => 'a.com } evil {', 'target' => 'x']]) === 'dns.record.invalid_name', 'dns rejects corefile injection in name');
assert_true($dnsReject([['name' => 'a.com', 'target' => "x\nhosts"]]) === 'dns.record.invalid_target', 'dns rejects corefile injection in target');
assert_true($dnsReject([['name' => 'site.test', 'target' => 'x']]) === 'dns.record.site_tld', 'dns rejects site tld name');
assert_true($dnsReject([['name' => 'a.com', 'target' => 'mock.test']]) === 'dns.record.invalid_target', 'dns rejects site domain target');
assert_true($dnsReject([['name' => 'localhost', 'target' => 'x']]) === 'dns.record.invalid_name', 'dns rejects single label name');
assert_true($dnsReject([['name' => 'a.com', 'target' => 'x'], ['name' => 'A.com', 'target' => 'y']]) === 'dns.record.duplicate', 'dns rejects duplicate');
assert_true($dnsReject(array_fill(0, 201, ['name' => 'a.com', 'target' => 'x'])) === 'dns.record.too_many', 'dns caps record count');

$wildDir = sys_get_temp_dir() . '/hosts-wildcard-' . bin2hex(random_bytes(4));
mkdir($wildDir, 0775, true);
$wildHosts = new HostsSync($wildDir);
assert_true($wildHosts->wildcardTlds() === [] && !$wildHosts->coveredByWildcard('a.test'), 'no wildcard marker covers nothing');
file_put_contents($wildDir . '/hosts.wildcard.json', '{"tlds":["test",""]}');
assert_true($wildHosts->wildcardTlds() === ['test'], 'wildcard marker drops empty tlds');
assert_true($wildHosts->coveredByWildcard('A.Test') && !$wildHosts->coveredByWildcard('a.local') && !$wildHosts->coveredByWildcard('test'), 'wildcard covers by last label only');
$wildStates = array_column($wildHosts->listedDomains(['SERVER_NAME1' => ['DOMAIN_NAME' => 'a.test'], 'SERVER_NAME2' => ['DOMAIN_NAME' => 'b.local']], null), 'hosts_state', 'domain_name');
assert_true($wildStates === ['a.test' => 'wildcard', 'b.local' => 'unknown'], 'wildcard domains listed as wildcard');

$wildRecs = DnsRecords::validate([
    ['name' => '*.partner.com', 'target' => 'mock_container'],
    ['name' => '*.mock.org', 'target' => '10.9.8.7'],
    ['name' => '*.v6.org', 'target' => 'fd00::7'],
], ['test']);
$wildConf = DnsRecords::render($wildRecs);
assert_true(str_contains($wildConf, 'rewrite name regex ^(.+)\.partner\.com\.$ mock_container. answer auto'), 'dns wildcard container renders regex rewrite');
assert_true(str_contains($wildConf, "template IN A mock.org {\n    match \"^(.+)\\.mock\\.org\\.$\"\n    answer \"{{ .Name }} 60 IN A 10.9.8.7\"\n    fallthrough\n}"), 'dns wildcard ipv4 renders A template');
assert_true(str_contains($wildConf, "template IN AAAA mock.org {\n    match \"^(.+)\\.mock\\.org\\.$\"\n    rcode NOERROR"), 'dns wildcard ipv4 blanks AAAA');
assert_true(str_contains($wildConf, 'IN AAAA fd00::7') && str_contains($wildConf, "template IN A v6.org {\n    match \"^(.+)\\.v6\\.org\\.$\"\n    rcode NOERROR"), 'dns wildcard ipv6 answers AAAA, blanks A');
assert_true($dnsReject([['name' => '*.com', 'target' => 'x']]) === 'dns.record.invalid_name', 'dns rejects wildcard over a whole tld');
assert_true($dnsReject([['name' => '*.site.test', 'target' => 'x']]) === 'dns.record.site_tld', 'dns rejects wildcard under site tld');
assert_true($dnsReject([['name' => 'a.*.com', 'target' => 'x']]) === 'dns.record.invalid_name', 'dns rejects mid-name wildcard');

$dnsCfgDir = sys_get_temp_dir() . '/dns-config-' . bin2hex(random_bytes(4));
$dnsCfg = new DnsConfig($dnsCfgDir);
$dnsCustom = $dnsCfg->syncSites(['a.test', 'shop.posapp', 'foo.com', 'bad domain', 'nodot'], ['test', 'local']);
assert_true($dnsCustom === ['shop.posapp', 'foo.com'], 'dns sites: only valid custom-tld domains');
assert_true($dnsCfg->customSiteDomains() === ['shop.posapp', 'foo.com'], 'dns sites: read back');
assert_true(str_contains((string) file_get_contents($dnsCfgDir . '/coredns/sites.conf'), "rewrite name exact foo.com. nginx_container. answer auto\n"), 'dns sites: exact rule, not whole tld');
assert_true(!$dnsCfg->queryLog(), 'dns query log off by default');
$dnsCfg->setQueryLog(true);
assert_true($dnsCfg->queryLog(), 'dns query log on');
$dnsCfg->setQueryLog(false);
assert_true(!$dnsCfg->queryLog(), 'dns query log off again');

$runSitePath = sys_get_temp_dir() . '/run-site-' . bin2hex(random_bytes(4)) . '.json';
file_put_contents($runSitePath, json_encode([
    'SERVER_NAME1' => ['CONTAINER_PHP_VERSION' => 'php83_container', 'SERVER_PATH' => '/var/www/source/shop/public'],
    'SERVER_NAME2' => ['CONTAINER_PHP_VERSION' => 'php74_container', 'SERVER_PATH' => '/var/www/source/old/public'],
]));
$runSiteEnv = new EnvConfig($runSitePath);
$runSiteError = static function (string $key) use ($runSiteEnv): string {
    try {
        PhpSnippetRunner::siteServer($key, 'php83_container', $runSiteEnv);
        return '';
    } catch (HttpException $e) {
        return $e->errorKey();
    }
};
assert_true(PhpSnippetRunner::siteServer('SERVER_NAME1', 'php83_container', $runSiteEnv)['SERVER_PATH'] === '/var/www/source/shop/public', 'run site: same container ok');
assert_true($runSiteError('SERVER_NAME2') === 'php_controller.run_site_other_php', 'run site: other php container rejected');
assert_true($runSiteError('SERVER_NAME9') === 'error.server_missing', 'run site: unknown site rejected');
assert_true($runSiteError('../x') === 'error.server_missing', 'run site: bad key rejected');
@unlink($runSitePath);

assert_true(HostsSync::normalizeProxyUrl(' HTTP://LocalHost:3000/ ') === 'http://localhost:3000', 'proxy url: normalized');
assert_true(HostsSync::normalizeProxyUrl('') === '', 'proxy url: empty clears');
assert_true(HostsSync::normalizeProxyUrl('http://localhost:3000/api') === null, 'proxy url: path rejected');
assert_true(HostsSync::normalizeProxyUrl('http://x;evil') === null, 'proxy url: nginx syntax rejected');
$proxyDir = sys_get_temp_dir() . '/hosts-proxy-' . bin2hex(random_bytes(4));
mkdir($proxyDir, 0775, true);
$proxyHosts = new HostsSync($proxyDir);
$proxyHosts->saveProxy('app.test', 'http://localhost:3000');
$proxyHosts->saveProxy('web.test', 'https://dev.example.com');
assert_true($proxyHosts->proxies() === ['app.test' => 'http://localhost:3000', 'web.test' => 'https://dev.example.com'], 'proxy: saved');
$proxyHosts->saveProxy('app.test', '');
assert_true($proxyHosts->proxies() === ['web.test' => 'https://dev.example.com'], 'proxy: cleared');

$convert = new DataConvert();
$convertError = static function (string $op, string $input) use ($convert): string {
    try {
        $convert->convert($op, $input);
        return '';
    } catch (HttpException $e) {
        return $e->errorKey();
    }
};
assert_true($convert->convert('json-php', '{"id":12345678901234567890,"tags":["a","b"],"ok":true,"n":null,"f":1.5}') === "[\n    'id' => '12345678901234567890',\n    'tags' => [\n        'a',\n        'b',\n    ],\n    'ok' => true,\n    'n' => null,\n    'f' => 1.5,\n]", 'data convert: json to php');
assert_true($convert->convert('php-json', "['id' => 12345678901234567890, 'list' => [1, -2, 0x1F, .5,], \"q\\\"x\\n\" => TRUE, 'n' => null]") === '{"id":12345678901234567890,"list":[1,-2,31,0.5],"q\\"x\\n":true,"n":null}', 'data convert: php to json keeps big ints');
assert_true($convert->convert('php-json', "return array(5 => 'a', 'b');") === '{"5":"a","6":"b"}', 'data convert: php implicit keys follow max int key');
assert_true($convert->convert('php-json', "\$data = ['x', 'y', /* c */ 'z'];") === '["x","y","z"]', 'data convert: php list with comment');
assert_true($convert->convert('php-json', "['a' => 1, 'a' => 2]") === '{"a":2}', 'data convert: php duplicate key last wins');
assert_true($convertError('php-json', "['a' => strtoupper('x')]") === 'data_tools.convert_failed', 'data convert: function call rejected');
assert_true($convertError('php-json', '["$x"]') === 'data_tools.convert_failed', 'data convert: interpolation rejected');
assert_true($convert->convert('json-serialize', '{"a":[1,"x"]}') === 'a:1:{s:1:"a";a:2:{i:0;i:1;i:1;s:1:"x";}}', 'data convert: json to serialize');
assert_true($convert->convert('serialize-json', 'a:1:{s:1:"a";a:2:{i:0;i:1;i:1;s:1:"x";}}') === "{\n    \"a\": [\n        1,\n        \"x\"\n    ]\n}", 'data convert: serialize to json');
assert_true(str_contains($convert->convert('serialize-json', 'O:8:"App\\User":1:{s:4:"name";s:2:"An";}'), '"__class": "App\\\\User"'), 'data convert: object becomes tagged array, not instantiated');
assert_true($convertError('serialize-json', 'a:1:{broken') === 'data_tools.convert_failed', 'data convert: bad serialize rejected');
assert_true($convert->convert('serialize-json', 'b:0;') === 'false', 'data convert: serialized false ok');
assert_true($convertError('nope', '') === 'data_tools.unknown_op', 'data convert: unknown op rejected');
$xsd = '<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema"><xs:element name="total" type="xs:integer"/></xs:schema>';
assert_true(json_decode($convert->convert('xml-xsd', '<total>45000</total>', $xsd), true)['valid'] === true, 'data convert: xsd valid');
$xsdBad = json_decode($convert->convert('xml-xsd', '<total>abc</total>', $xsd), true);
assert_true($xsdBad['valid'] === false && $xsdBad['errors'][0]['line'] === 1, 'data convert: xsd errors with line');
assert_true($convertError('xml-xsd', '<total>', $xsd) === 'data_tools.convert_failed', 'data convert: broken xml rejected');
$xxe = '<!DOCTYPE t [<!ENTITY x SYSTEM "file:///etc/passwd">]><total>&x;</total>';
assert_true(!str_contains($convert->convert('xml-xsd', $xxe, $xsd), 'root:'), 'data convert: xsd does not expand external entities');
$regex = json_decode($convert->convert('regex', 'SP01=45000, SP02=9', json_encode(['pattern' => '/(?<sku>SP\d+)=(\d+)(x)?/'])), true);
assert_true($regex['count'] === 2 && $regex['matches'][1] === ['match' => 'SP02=9', 'offset' => 12, 'groups' => ['sku' => 'SP02', 1 => 'SP02', 2 => '9', 3 => null]], 'data convert: regex match with named groups');
assert_true(json_decode($convert->convert('regex', 'a1b22', json_encode(['pattern' => '/\d+/', 'mode' => 'replace', 'replacement' => '[$0]'])), true) === ['count' => 2, 'output' => 'a[1]b[22]'], 'data convert: regex replace');
try {
    $convert->convert('regex', 'x', json_encode(['pattern' => '/(/']));
    $regexError = '';
} catch (HttpException $e) {
    $regexError = $e->errorKey();
}
assert_true($regexError === 'data_tools.convert_failed', 'data convert: bad pattern becomes an error, not a warning');
assert_true(json_decode($convert->convert('hash', 'abc'), true)['md5'] === '900150983cd24fb0d6963f7d28e17f72', 'data convert: md5');

// Centralized Activity Log checks
$fakeCred = 'demo' . '_val_' . '1234';
assert_true(
    ActivitySanitizer::redactString('mysql://root:' . $fakeCred . '@db:3306/app') === 'mysql://root:[REDACTED]@db:3306/app',
    'activity sanitizer: redacts URL credentials',
);
$fakeBearer = implode('.', ['hdrSample', 'bodySample', 'sigSample']);
assert_true(
    ActivitySanitizer::redactString('Authorization: Bearer ' . $fakeBearer) === 'Authorization: Bearer [REDACTED]',
    'activity sanitizer: redacts bearer tokens',
);
$kvSample = 'DB_PASSWORD=' . $fakeCred . "\n" . 'API_TOKEN=tok_' . $fakeCred;
assert_true(
    !str_contains(ActivitySanitizer::redactString($kvSample), $fakeCred),
    'activity sanitizer: redacts key=value secrets',
);
$dash = str_repeat('-', 5);
$pemSample = $dash . 'BEGIN RSA PRIVATE KEY' . $dash . "\nplaceholderBody\n" . $dash . 'END RSA PRIVATE KEY' . $dash;
assert_true(
    ActivitySanitizer::redactString($pemSample) === '[REDACTED_KEY]',
    'activity sanitizer: redacts PEM private keys',
);
$safeParams = ActivitySanitizer::sanitizeParameters([
    'service' => 'php-8.3',
    'password' => $fakeCred,
    'ssh_key' => 'placeholder',
    'nested' => ['ignored'],
    'count' => 3,
]);
assert_true(
    $safeParams === ['service' => 'php-8.3', 'password' => '[REDACTED]', 'ssh_key' => '[REDACTED]', 'count' => 3],
    'activity sanitizer: keeps safe scalars and masks sensitive keys',
);

assert_true(
    ActivityClassifier::classify(new Request('GET', '/servers', [], [], []), Response::json([])) === null,
    'activity classifier: ignores GET requests',
);
assert_true(
    ActivityClassifier::classify(new Request('POST', '/terminal/sessions/abcdef0123456789/input', [], [], []), Response::json([])) === null,
    'activity classifier: ignores terminal input',
);
assert_true(
    ActivityClassifier::classify(new Request('PUT', '/php-controllers/php-8.3/scratch', [], [], []), Response::json([])) === null,
    'activity classifier: ignores scratch autosave',
);
assert_true(
    ActivityClassifier::classify(new Request('DELETE', '/activity-logs', [], [], []), Response::json([])) === null,
    'activity classifier: ignores activity log endpoint itself',
);
$wsSvc = ActivityClassifier::classify(new Request('POST', '/workspaces/ws_a4c58120d4aa/services/redis/stop', [], [], []), Response::json([]));
assert_true(($wsSvc['action'] ?? '') === 'workspace.service_stop' && $wsSvc['target'] === 'redis' && $wsSvc['category'] === 'container', 'activity: classifies workspace per-service control');
$envSave = ActivityClassifier::classify(
    new Request('PUT', '/sites/SERVER_NAME1/env/.env', [], [], ['content' => 'DB_PASSWORD=' . $fakeCred]),
    Response::json(['message_key' => 'site_tools.env_saved']),
);
assert_true(
    is_array($envSave)
        && $envSave['category'] === 'config'
        && $envSave['action'] === 'site.env.save'
        && $envSave['target'] === 'SERVER_NAME1/.env'
        && $envSave['status'] === 'success'
        && !str_contains(json_encode($envSave), $fakeCred),
    'activity classifier: logs env save metadata without secret body',
);
$extInstall = ActivityClassifier::classify(
    new Request('POST', '/php-controllers/php-8.3/extensions/redis/install', [], [], []),
    Response::json(['request_id' => 'reqext0011223344', 'message_key' => 'php_controller.action_requested']),
);
assert_true(
    is_array($extInstall)
        && $extInstall['category'] === 'extension'
        && $extInstall['action'] === 'extension.install'
        && $extInstall['target'] === 'php-8.3:redis'
        && $extInstall['status'] === 'running'
        && $extInstall['request_id'] === 'reqext0011223344'
        && ($extInstall['action_log_ref']['slot'] ?? '') === 'extension_install_log',
    'activity classifier: marks async extension install running with action_log_ref',
);
$failedReq = ActivityClassifier::classify(
    new Request('POST', '/servers', [], [], ['domain_name' => 'bad.test']),
    Response::error('validation.failed', 422),
);
assert_true(
    is_array($failedReq) && $failedReq['status'] === 'failed' && $failedReq['http_status'] === 422 && $failedReq['message_key'] === 'validation.failed',
    'activity classifier: records failed responses with error key',
);

$actTmp = sys_get_temp_dir() . '/devcove-act-test-' . bin2hex(random_bytes(4));
$actCtrl = $actTmp . '/ctrl';
mkdir($actCtrl . '/status', 0775, true);
$actLog = new ActivityLog($actTmp, $actCtrl);

// Job record followed by HTTP response with same request_id merges cleanly into one entry.
$actLog->record([
    'category' => 'extension',
    'action' => 'extension.install',
    'target' => 'php-8.3:redis',
    'status' => 'running',
    'request_id' => 'reqmerge11223344',
    'method' => 'JOB',
    'path' => '/php-controllers/php-8.3/extensions/redis/install',
    'message_key' => 'php_controller.processing',
    'action_log_ref' => ['kind' => 'php', 'key' => 'php-8.3', 'slot' => 'extension_install_log'],
]);
$actLog->record([
    'category' => 'extension',
    'action' => 'extension.install',
    'target' => 'php-8.3:redis',
    'status' => 'running',
    'request_id' => 'reqmerge11223344',
    'method' => 'POST',
    'path' => '/php-controllers/php-8.3/extensions/redis/install',
    'http_status' => 200,
    'message_key' => 'php_controller.action_requested',
]);
$actLog->record([
    'category' => 'config',
    'action' => 'site.update',
    'target' => 'app.test',
    'status' => 'success',
    'request_id' => 'reqsite00001111',
    'method' => 'PUT',
    'path' => '/servers/SERVER_NAME1',
    'http_status' => 200,
    'message_key' => 'flash.updated',
]);
$listAll = $actLog->list();
assert_true(
    $listAll['stored_total'] === 2 && $listAll['counts']['running'] === 1 && $listAll['counts']['success'] === 1,
    'activity log: deduplicates by request_id and computes status counts',
);

// Reconcile running entry from existing php-controller status file + hydrate redacted action log.
file_put_contents($actCtrl . '/status/php-8.3.json', json_encode([
    'service' => 'php-8.3',
    'state' => 'running',
    'message_key' => 'php_controller.action_success',
    'request_id' => 'reqmerge11223344',
    'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
]) . "\n");
file_put_contents($actCtrl . '/status/php-8.3.last-install.log', "Installing redis...\nMYSQL_PASSWORD=leakme\nDone\n");

$reconciled = $actLog->list(['category' => 'extension']);
assert_true(
    count($reconciled['entries']) === 1
        && $reconciled['entries'][0]['status'] === 'success'
        && $reconciled['entries'][0]['method'] === 'POST',
    'activity log: reconciles running background entry from php-controller status file',
);
$detail = $actLog->detail($reconciled['entries'][0]['id']);
assert_true(
    is_array($detail)
        && is_array($detail['action_log'])
        && str_contains($detail['action_log']['content'], 'Installing redis...')
        && !str_contains($detail['action_log']['content'], 'leakme'),
    'activity log: hydrates linked action log on demand and redacts secrets',
);

$searchHit = $actLog->list(['q' => 'app.test']);
assert_true(count($searchHit['entries']) === 1 && $searchHit['entries'][0]['action'] === 'site.update', 'activity log: search filter matches target');

// Retention cap
for ($i = 0; $i < ActivityLog::MAX_ENTRIES + 15; $i++) {
    $actLog->record([
        'category' => 'container',
        'action' => 'container.restart',
        'target' => 'php-8.3',
        'status' => 'success',
        'request_id' => 'cap' . str_pad((string) $i, 8, '0', STR_PAD_LEFT),
        'method' => 'POST',
        'path' => '/php-controllers/php-8.3/restart',
    ]);
}
$capped = $actLog->list();
assert_true($capped['stored_total'] === ActivityLog::MAX_ENTRIES, 'activity log: enforces MAX_ENTRIES retention cap');
assert_true($actLog->clear() === ActivityLog::MAX_ENTRIES && $actLog->list()['stored_total'] === 0, 'activity log: clear removes stored entries');

foreach (glob($actCtrl . '/status/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($actCtrl . '/status');
@rmdir($actCtrl);
foreach (glob($actTmp . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($actTmp);

// Roadmap Full Suite checks: ConfigHistory, DoctorReport, PhpExtensionBuildConfig, WorkspaceStore, ProjectWizard
$rmTmp = sys_get_temp_dir() . '/devcove-roadmap-' . bin2hex(random_bytes(4));
mkdir($rmTmp . '/runtime', 0775, true);
mkdir($rmTmp . '/project/configs/php8.3', 0775, true);
mkdir($rmTmp . '/project/compose', 0775, true);
mkdir($rmTmp . '/project/docker_files', 0775, true);
mkdir($rmTmp . '/project/nginx/templates', 0775, true);
mkdir($rmTmp . '/project/server/source', 0775, true);
mkdir($rmTmp . '/project/configs/supervisor.d/php8.3', 0775, true);
file_put_contents($rmTmp . '/project/env.json', "{}\n");
file_put_contents(
    $rmTmp . '/project/compose/php-8.3.yml',
    "services:\n  php-8.3:\n    build:\n      context: ./docker_files\n      dockerfile: php8.3.Dockerfile\n    container_name: php8.3_container\n",
);
file_put_contents(
    $rmTmp . '/project/docker_files/php8.3.Dockerfile',
    "FROM php:8.3-fpm-alpine\n# user custom comment\nRUN echo custom\nEXPOSE 9000\nCMD [\"php-fpm\"]\n",
);

// 1. ConfigHistory: snapshot, external edit detection, secret redaction in diff, validation, rollback & concurrency guard
$iniPath = $rmTmp . '/project/configs/php8.3/php.ini';
$iniV1 = "memory_limit = 256M\n";
$iniV2 = "memory_limit = 512M\n";
file_put_contents($iniPath, $iniV2);
$cfgHist = new ConfigHistory($rmTmp . '/runtime', $rmTmp . '/project', $rmTmp . '/project/env.json');
$snap = $cfgHist->snapshotBeforeSave('php_ini', 'configs/php8.3/php.ini', $iniV1, $iniV2, 'save');
assert_true(is_array($snap) && $snap['id'] !== '', 'config history: records snapshot before save');
$histList = $cfgHist->list('php_ini');
assert_true(count($histList['targets']) === 1 && $histList['targets'][0]['external_modified'] === false, 'config history: tracks file cleanly');

// Simulate external modification outside Manager
file_put_contents($iniPath, "memory_limit = 1024M\n");
$histListExt = $cfgHist->list('php_ini');
assert_true($histListExt['targets'][0]['external_modified'] === true, 'config history: detects external edit outside Manager');

$diffRes = $cfgHist->diff('php_ini:configs/php8.3/php.ini', $snap['id']);
assert_true($diffRes['valid'] === true && str_contains($diffRes['snapshot_content'], '256M') && str_contains($diffRes['current_content'], '1024M'), 'config history: diff compares snapshot vs current');

// Concurrent hash mismatch rejected
try {
    $cfgHist->restore('php_ini:configs/php8.3/php.ini', $snap['id'], false, 'wronghash');
    assert_true(false, 'config history: rejects concurrent hash mismatch');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'config_history.concurrent_change', 'config history: rejects concurrent hash mismatch');
}

// Valid restore writes snapshot back and keeps pre_rollback snapshot
$restored = $cfgHist->restore('php_ini:configs/php8.3/php.ini', $snap['id'], false, $diffRes['current_hash']);
assert_true($restored['applied'] === false && file_get_contents($iniPath) === $iniV1, 'config history: restores valid snapshot without auto-restart');
assert_true(count($cfgHist->list('php_ini')['targets'][0]['revisions']) === 2, 'config history: preserves pre_rollback snapshot');

// Invalid nginx snapshot rejected before replacing working file
assert_true($cfgHist->validateContent('nginx', 'nginx/templates/a.template', "server {\n  listen 80;\n") !== null, 'config history: rejects unbalanced nginx braces');
assert_true($cfgHist->validateContent('sites', 'env.json', '{broken json') !== null, 'config history: rejects invalid env.json');

// 2. DoctorReport: root-cause chain + redacted report export
$diag502 = DoctorReport::diagnoseSite([
    'source_exists' => true,
    'docroot_exists' => true,
    'web_running' => true,
    'web_config_ok' => true,
    'php_running' => false,
    'php_fpm_reachable' => null,
    'dns_state' => 'synced',
    'http_status' => 502,
    'http_state' => 'down',
    'web_server' => 'nginx',
    'php_service' => 'php-8.3',
    'domain' => 'shop.test',
]);
assert_true(
    $diag502['diagnosis_key'] === 'doctor.cause_502_php_stopped' && ($diag502['remedy']['type'] ?? '') === 'start_php',
    'doctor: identifies 502 caused by stopped PHP container and recommends start_php',
);
$diagMissingDoc = DoctorReport::diagnoseSite([
    'source_exists' => true,
    'docroot_exists' => false,
    'web_running' => true,
    'web_config_ok' => true,
    'php_running' => true,
    'php_fpm_reachable' => true,
    'dns_state' => 'synced',
    'http_status' => 404,
    'http_state' => 'down',
    'web_server' => 'nginx',
    'php_service' => 'php-8.3',
    'domain' => 'shop.test',
]);
assert_true($diagMissingDoc['diagnosis_key'] === 'doctor.cause_docroot_missing', 'doctor: distinguishes missing document root');

file_put_contents($rmTmp . '/project/env.json', json_encode([
    'SERVER_NAME1' => [
        'APP_NAME' => 'shop',
        'DOMAIN_NAME' => 'shop.test',
        'SERVER_PATH' => '/var/www/source/shop/public',
        'CONTAINER_PHP_VERSION' => 'php8.3_container',
    ],
]) . "\n");
$doctor = new DoctorReport(
    $rmTmp . '/project',
    $rmTmp . '/runtime',
    $rmTmp . '/project/env.json',
    static fn (string $h, int $p, float $t): array => ['ok' => false, 'ms' => 12, 'error' => 'MYSQL_PASSWORD=secret_xyz refused'],
    static fn (string $d, ?string $u): array => ['status' => 502, 'ms' => 4, 'state' => 'down'],
    static fn (string $c): string => $c === 'nginx_container' || $c === 'mysql_container' ? 'running' : 'stopped',
);
$exported = $doctor->exportRedacted();
assert_true(
    $exported['redacted'] === true
        && count($exported['sites']) === 1
        && !str_contains(json_encode($exported), 'secret_xyz'),
    'doctor: exports redacted diagnostic report with site chain',
);

// 3. PhpExtensionBuildConfig: preserves user Dockerfile lines, rejects incompatible extensions, persists managed block
$extBuild = new PhpExtensionBuildConfig($rmTmp . '/project');
$incompatPreview = $extBuild->preview('php-8.3', ['mcrypt']);
assert_true($incompatPreview['valid'] === false && isset($incompatPreview['errors']['mcrypt']), 'build ext: rejects removed mcrypt extension');
$opcache85 = PhpExtensionBuildConfig::incompatibilityReason('php-8.5', 'opcache', 'alpine');
assert_true($opcache85 !== null, 'build ext: rejects opcache on PHP 8.5+');
$opcache86 = PhpExtensionBuildConfig::incompatibilityReason('php-8.6', 'opcache', 'alpine');
assert_true($opcache86 !== null, 'build ext: rejects opcache on PHP 8.6+');
$df86Block = PhpExtensionBuildConfig::applyManagedBlock(
    "FROM public.ecr.aws/docker/library/php:8.6-fpm-alpine\n\nEXPOSE 9000\n",
    ['intl', 'xdebug'],
    'php-8.6',
    'alpine',
);
assert_true(
    str_contains($df86Block, 'pie install -n xdebug/xdebug')
        && str_contains($df86Block, 'docker-php-ext-install -j"$(nproc)" intl')
        && !str_contains($df86Block, 'pecl install'),
    'build ext: PHP 8.6 managed block uses PIE instead of pecl',
);
$savedBuild = $extBuild->save('php-8.3', ['intl', 'bcmath']);
$dfText = (string) file_get_contents($rmTmp . '/project/docker_files/php8.3.Dockerfile');
assert_true(
    $savedBuild['valid'] === true
        && str_contains($dfText, '# user custom comment')
        && str_contains($dfText, 'RUN echo custom')
        && PhpExtensionBuildConfig::parseManagedExtensions($dfText) === ['bcmath', 'intl'],
    'build ext: writes managed block while preserving custom Dockerfile lines',
);

// 4. WorkspaceStore: dependency order start/stop + protects shared service in use by another active workspace
$wsStates = [
    'mysql_container' => 'stopped',
    'redis_container' => 'stopped',
    'php8.3_container' => 'stopped',
    'php8.2_container' => 'stopped',
    'nginx_container' => 'stopped',
];
$wsOps = [];
$wsStore = new WorkspaceStore(
    $rmTmp . '/runtime',
    $rmTmp . '/project',
    $rmTmp . '/project/env.json',
    static function (string $c) use (&$wsStates): string {
        return $wsStates[$c] ?? 'not_created';
    },
    static function (string $c, string $act) use (&$wsStates, &$wsOps): string {
        $wsOps[] = $act . ':' . $c;
        $wsStates[$c] = $act === 'start' ? 'running' : 'stopped';
        return $wsStates[$c];
    },
);
$wsA = $wsStore->create([
    'name' => 'Shop A',
    'php_services' => ['php-8.3'],
    'infra_services' => ['mysql', 'redis'],
    'include_nginx' => true,
]);
$wsB = $wsStore->create([
    'name' => 'Blog B',
    'php_services' => ['php-8.2'],
    'infra_services' => ['mysql'],
    'include_nginx' => true,
]);
$startA = $wsStore->runAction($wsA['id'], 'start');
assert_true(
    $startA['run']['status'] === 'success'
        && $wsOps === ['start:mysql_container', 'start:redis_container', 'start:php8.3_container', 'start:nginx_container'],
    'workspace: starts services in dependency order (infra -> php -> nginx)',
);
$wsStore->runAction($wsB['id'], 'start');
$wsOps = [];
$stopA = $wsStore->runAction($wsA['id'], 'stop');
assert_true(
    $wsStates['mysql_container'] === 'running'
        && $wsStates['nginx_container'] === 'running'
        && $wsStates['php8.3_container'] === 'stopped'
        && $wsStates['redis_container'] === 'stopped'
        && $stopA['run']['skipped'] === 2,
    'workspace: stopping A keeps shared mysql & nginx running while B is active',
);
$wsStore->delete($wsA['id']);
assert_true(count($wsStore->list()) === 1 && $wsStates['mysql_container'] === 'running', 'workspace: delete removes only config, never containers');
$wsPlan = array_column($wsStore->planSteps(['id' => 'x', 'infra_services' => ['mysql', 'redis'], 'shared_services' => ['redis']], $wsStore->list(), 'stop'), null, 'service');
assert_true(
    $wsPlan['mysql']['skip_reason'] === 'shared_in_use' && $wsPlan['redis']['skip_reason'] === '' && $wsPlan['redis']['shared'] === false,
    'workspace: only use by another active workspace protects a service; legacy shared_services is ignored',
);
$wsStates['mysql_container'] = $wsStates['php8.2_container'] = $wsStates['nginx_container'] = 'stopped';
$wsC = $wsStore->create(['name' => 'Tool C', 'infra_services' => ['mysql'], 'include_nginx' => false]);
$wsStore->runAction($wsC['id'], 'start');
$stopC = $wsStore->runAction($wsC['id'], 'stop');
assert_true(
    $wsStates['mysql_container'] === 'stopped' && $stopC['run']['skipped'] === 0 && $stopC['run']['total'] === 1,
    'workspace: a workspace whose containers were stopped elsewhere no longer protects shared services',
);
$wsListed = array_column($wsStore->list(), null, 'name');
assert_true($wsListed['Blog B']['active'] === false && $wsListed['Blog B']['status'] === 'stopped', 'workspace: list reports live status, not the stored flag');
$wsStore->controlService($wsC['id'], 'mysql', 'start');
assert_true($wsStates['mysql_container'] === 'running', 'workspace: controls one member service');
try {
    $wsStore->controlService($wsC['id'], 'redis', 'start');
    assert_true(false, 'workspace: rejects non-member service');
} catch (HttpException $e) {
    assert_true($e->getMessage() === 'workspaces.not_member', 'workspace: rejects non-member service');
}
$wsEnv = WorkspaceStore::servicesFromEnv("DB_CONNECTION=mysql\nDB_HOST=mysql_container\nREDIS_HOST=127.0.0.1\nQUEUE_CONNECTION=database\nMAIL_HOST=\"mailpit_container\"\n");
assert_true($wsEnv === ['infra' => ['mysql', 'mailpit'], 'queue' => true], 'workspace: env suggests mysql + mailpit, worker for a database queue, ignores localhost redis');
$wsEnv = WorkspaceStore::servicesFromEnv("DB_CONNECTION=pgsql\nDB_HOST=postgres_container\nCACHE_STORE=redis\nREDIS_URL=redis://redis_container:6379\nQUEUE_CONNECTION=sync\n");
assert_true($wsEnv === ['infra' => ['postgres', 'redis'], 'queue' => false], 'workspace: env suggests postgres + redis, no worker for sync queue');
$wsEnv = WorkspaceStore::servicesFromEnv("DB_CONNECTION=mysql\nDB_HOST=103.98.160.57\nRABBITMQ_HOST=10.0.0.5\n");
assert_true($wsEnv['infra'] === [], 'workspace: remote DB/RabbitMQ hosts suggest no local containers');

// 5. ProjectWizard: plan preview, non-destructive apply, never overwrites .env, confirmed cleanup
file_put_contents($rmTmp . '/project/env.json', "{}\n");
$wizard = new ProjectWizard($rmTmp . '/project', $rmTmp . '/runtime', $rmTmp . '/project/env.json');
$wizPlan = $wizard->plan([
    'preset' => 'laravel',
    'app_name' => 'demo-app',
    'domain_name' => 'demo-app.test',
    'folder' => 'demo-app',
    'php_service' => 'php-8.3',
    'database' => 'mysql',
    'db_name' => 'demo_app',
    'use_redis' => true,
    'create_env' => true,
    'enable_worker' => true,
    'download_source' => true,
]);
assert_true(
    $wizPlan['valid'] === true
        && $wizPlan['requires_network'] === true
        && str_contains($wizPlan['env_preview'], 'APP_KEY=')
        && str_contains($wizPlan['env_preview'], 'DB_HOST=mysql_container')
        && str_contains($wizPlan['scaffold_command'], 'mv .env /tmp/.devcove-env')
        && str_contains($wizPlan['scaffold_command'], 'php artisan key:generate')
        && str_contains($wizPlan['scaffold_command'], 'php artisan migrate --force')
        && in_array('database', array_column($wizPlan['steps'], 'id'), true),
    'wizard: plans laravel setup with network flag, database step, env preview, and .env-safe scaffold command',
);

// Fresh Laravel apply generates a valid base64 APP_KEY immediately
$freshLaravel = $wizard->apply([
    'preset' => 'laravel',
    'app_name' => 'fresh-laravel',
    'domain_name' => 'fresh-laravel.test',
    'folder' => 'fresh-laravel',
    'php_service' => 'php-8.3',
    'database' => 'mysql',
    'create_env' => true,
    'enable_worker' => false,
    'download_source' => false,
], false);
$freshLaravelEnv = (string) @file_get_contents($rmTmp . '/project/server/source/fresh-laravel/.env');
assert_true(
    $freshLaravel['status'] === 'success'
        && preg_match('/^APP_KEY=base64:[A-Za-z0-9+\/=]{40,}$/m', $freshLaravelEnv) === 1,
    'wizard: laravel .env includes a generated base64 APP_KEY',
);
$wizard->cleanup($freshLaravel['created_resources']);

// Pre-existing .env must never be overwritten
mkdir($rmTmp . '/project/server/source/existing-app', 0775, true);
file_put_contents($rmTmp . '/project/server/source/existing-app/.env', "KEEP_ME=1\n");
$existingApply = $wizard->apply([
    'preset' => 'laravel',
    'app_name' => 'existing-app',
    'domain_name' => 'existing-app.test',
    'folder' => 'existing-app',
    'php_service' => 'php-8.3',
    'database' => 'mysql',
    'create_env' => true,
    'enable_worker' => false,
    'download_source' => true,
], false);
assert_true(
    $existingApply['status'] === 'success'
        && file_get_contents($rmTmp . '/project/server/source/existing-app/.env') === "KEEP_ME=1\n"
        && $existingApply['created_resources']['created_env_file'] === null,
    'wizard: never overwrites existing .env or non-empty source directory',
);

// Fresh project apply + explicit cleanup
$freshApply = $wizard->apply([
    'preset' => 'symfony',
    'app_name' => 'fresh-sym',
    'domain_name' => 'fresh-sym.test',
    'folder' => 'fresh-sym',
    'php_service' => 'php-8.3',
    'database' => 'postgres',
    'create_env' => true,
    'enable_worker' => true,
    'download_source' => false,
], false);
assert_true(
    $freshApply['status'] === 'success'
        && is_file($rmTmp . '/project/server/source/fresh-sym/.env')
        && is_file($rmTmp . '/project/configs/supervisor.d/php8.3/fresh-sym-worker.conf'),
    'wizard: creates .env and supervisor worker config for fresh project',
);
$cleaned = $wizard->cleanup($freshApply['created_resources']);
assert_true(
    !is_file($rmTmp . '/project/server/source/fresh-sym/.env')
        && !is_file($rmTmp . '/project/configs/supervisor.d/php8.3/fresh-sym-worker.conf')
        && !is_dir($rmTmp . '/project/server/source/fresh-sym')
        && count($cleaned['cleaned']) >= 3,
    'wizard: confirmed cleanup removes only wizard-created resources',
);

// 6. ProjectCatalog: list linked + orphan folders, framework markers, confirm guard, safe delete
$projTmp = sys_get_temp_dir() . '/proj-catalog-' . bin2hex(random_bytes(4));
mkdir($projTmp . '/project/server/source/shop-demo/public', 0775, true);
mkdir($projTmp . '/project/server/source/orphan-lib', 0775, true);
mkdir($projTmp . '/project/configs/supervisor.d/php8.3', 0775, true);
mkdir($projTmp . '/runtime', 0775, true);
file_put_contents($projTmp . '/project/server/source/shop-demo/artisan', "#!/usr/bin/env php\n");
file_put_contents($projTmp . '/project/server/source/shop-demo/.env', "APP_NAME=ShopDemo\n");
file_put_contents($projTmp . '/project/server/source/orphan-lib/index.php', "<?php echo 'hi';\n");
file_put_contents($projTmp . '/project/configs/supervisor.d/php8.3/shop-demo-worker.conf', "[program:shop-demo]\n");
file_put_contents($projTmp . '/project/env.json', json_encode([
    'SERVER_NAME1' => [
        'APP_NAME' => 'shop-demo',
        'DOMAIN_NAME' => 'shop-demo.test',
        'SERVER_PATH' => '/var/www/source/shop-demo/public',
        'CONTAINER_PHP_VERSION' => 'php8.3_container',
        'SSL_ENABLED' => true,
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$projCatalog = new ProjectCatalog($projTmp . '/project', $projTmp . '/runtime', $projTmp . '/project/env.json');
$projListed = array_column($projCatalog->list(), null, 'folder');
assert_true(
    isset($projListed['shop-demo'], $projListed['orphan-lib'])
        && $projCatalog->displaySourceRoot() === './server/source'
        && $projListed['shop-demo']['path'] === './server/source/shop-demo'
        && $projListed['shop-demo']['framework'] === 'laravel'
        && $projListed['shop-demo']['has_env'] === true
        && $projListed['shop-demo']['orphan'] === false
        && $projListed['shop-demo']['size_bytes'] === null
        && $projListed['shop-demo']['size_stale'] === true
        && count($projListed['shop-demo']['sites']) === 1
        && $projListed['orphan-lib']['orphan'] === true
        && $projListed['orphan-lib']['framework'] === 'php',
    'projects: catalog lists linked laravel project and orphan php folder without blocking size walk',
);
file_put_contents($projTmp . '/project/.env', "SOURCE_DIR=D:/Workspace/sites/\n");
$projCustomListed = array_column($projCatalog->list(), null, 'folder');
assert_true(
    $projCatalog->displaySourceRoot() === 'D:/Workspace/sites'
        && ($projCustomListed['shop-demo']['path'] ?? '') === 'D:/Workspace/sites/shop-demo',
    'projects: displaySourceRoot and project paths reflect SOURCE_DIR from .env',
);
@unlink($projTmp . '/project/.env');
$projSized = $projCatalog->measureSize('shop-demo');
$projListedAfterSize = array_column($projCatalog->list(), null, 'folder');
assert_true(
    $projSized['size_bytes'] > 0
        && $projSized['size_stale'] === false
        && $projListedAfterSize['shop-demo']['size_bytes'] === $projSized['size_bytes']
        && $projListedAfterSize['shop-demo']['size_stale'] === false,
    'projects: measureSize computes and caches folder disk usage for subsequent fast list calls',
);
try {
    $projCatalog->delete('shop-demo', ['confirm_name' => 'wrong-name', 'delete_files' => true], false);
    assert_true(false, 'projects: delete rejects mismatched confirm_name');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'projects.confirm_mismatch', 'projects: delete rejects mismatched confirm_name');
}
try {
    $projCatalog->delete('../etc', ['confirm_name' => '../etc', 'delete_files' => true], false);
    assert_true(false, 'projects: delete rejects traversal folder');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'projects.invalid_folder', 'projects: delete rejects traversal folder');
}
$projDeleted = $projCatalog->delete('shop-demo', [
    'confirm_name' => 'shop-demo',
    'delete_files' => true,
    'delete_sites' => true,
    'delete_workers' => true,
], false);
assert_true(
    $projDeleted['files_deleted'] === true
        && $projDeleted['sites_removed'] === ['shop-demo.test']
        && !is_dir($projTmp . '/project/server/source/shop-demo')
        && (new EnvConfig($projTmp . '/project/env.json'))->allOrEmpty() === []
        && is_dir($projTmp . '/project/server/source/orphan-lib'),
    'projects: confirmed delete removes source dir and linked site while leaving other folders intact',
);

echo "All checks passed\n";
