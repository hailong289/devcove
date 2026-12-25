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
use Manager\Models\ComposeFileParser;
use Manager\Models\Labs\MysqlReplicationLab;

function assert_true(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: $msg\n");
        exit(1);
    }
    echo "OK: $msg\n";
}

// --- MySQL replication: definition + compose ---
$lab = new MysqlReplicationLab();
$def = $lab->definition();
assert_true($def['id'] === 'mysql-replication' && $def['version'] === 1, 'mysql lab: id/version');
assert_true(array_column($def['nodes'], 'host_port') === [33101, 33102, 33103], 'mysql lab: fixed ports');
assert_true(array_column($def['nodes'], 'container') === ['lab-mysql-replication-primary', 'lab-mysql-replication-replica1', 'lab-mysql-replication-replica2'], 'mysql lab: prefixed containers');
assert_true(array_column($def['steps'], 'key') === ['build', 'write_primary', 'write_replica', 'stop_primary'], 'mysql lab: steps');
$yaml = $lab->composeYaml();
$services = ComposeFileParser::services($yaml);
assert_true(count($services) === 3, 'mysql lab: 3 services');
foreach ($services as $s) {
    assert_true($s['profile'] === 'lab-mysql-replication' && str_starts_with((string) $s['container'], 'lab-mysql-replication-'), 'mysql lab: profile+prefix ' . $s['name']);
}
assert_true(substr_count($yaml, 'restart: "no"') === 3, 'mysql lab: restart no');
assert_true(str_contains($yaml, '--server-id=1') && str_contains($yaml, '--server-id=2') && str_contains($yaml, '--server-id=3'), 'mysql lab: unique server ids');
assert_true(str_contains($yaml, '"33101:3306"') && str_contains($yaml, 'name: lab-mysql-replication-primary-data'), 'mysql lab: port + named volume');
assert_true(!preg_match('/^\s+(name: )?mysql-data\b/m', $yaml), 'mysql lab: never core volume');

echo "All checks passed\n";
