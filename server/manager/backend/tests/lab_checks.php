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
use Manager\Models\ComposeInclude;
use Manager\Models\InfraCompose;
use Manager\Models\LabRuntime;
use Manager\Support\JobLock;
use Manager\Models\Labs\MongoShardingLab;
use Manager\Models\Labs\MysqlReplicationLab;
use Manager\Models\Labs\PostgresReplicationLab;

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

// --- MySQL replication: setup, actions, steps ---
$calls = [];
$replies = [];
$fakeExec = static function (string $c, array $cmd) use (&$calls, &$replies): array {
    $calls[] = [$c, implode(' ', $cmd)];
    foreach ($replies as $needle => $reply) {
        if (str_contains(implode(' ', $cmd), $needle)) {
            return $reply;
        }
    }

    return ['stdout' => '', 'stderr' => '', 'exit_code' => 0];
};
$st = MysqlReplicationLab::parseReplicaStatus("Replica_IO_Running: Yes\nReplica_SQL_Running: Yes\nSeconds_Behind_Source: 0\n");
assert_true($st === ['io' => true, 'sql' => true, 'behind' => 0], 'mysql lab: parse replica status');
assert_true(MysqlReplicationLab::parseReplicaStatus('')['io'] === false, 'mysql lab: empty status = not replicating');
assert_true(MysqlReplicationLab::parseReplicaStatus("Replica_IO_Running: No\nSeconds_Behind_Source: NULL\n")['behind'] === null, 'mysql lab: NULL lag');

$lab->setup($fakeExec);
$sqlAll = implode("\n", array_column($calls, 1));
assert_true(str_contains($sqlAll, 'CREATE USER IF NOT EXISTS') && str_contains($sqlAll, 'SOURCE_AUTO_POSITION=1') && str_contains($sqlAll, 'super_read_only'), 'mysql lab: setup sql idempotent');
assert_true(in_array('lab-mysql-replication-replica2', array_column($calls, 0), true), 'mysql lab: setup wires replica2');
$calls = [];
$replies = ['SHOW REPLICA STATUS' => ['stdout' => "Replica_IO_Running: Yes\nReplica_SQL_Running: Yes\nSeconds_Behind_Source: 0\n", 'stderr' => '', 'exit_code' => 0]];
assert_true($lab->setup($fakeExec) === true, 'mysql lab: setup reports wired when replicas run');
assert_true(!str_contains(implode("\n", array_column($calls, 1)), 'CHANGE REPLICATION SOURCE'), 'mysql lab: setup does not re-point running replicas');
$statusCalls = array_filter(array_column($calls, 1), static fn ($c) => str_contains($c, 'SHOW REPLICA STATUS'));
assert_true($statusCalls !== [] && !array_filter($statusCalls, static fn ($c) => str_contains($c, ' -N ')), 'mysql lab: replica status keeps column names (no -N with \\G)');
$replies = [];

$down = $lab->runAction('write_row', [], static fn () => ['stdout' => '', 'stderr' => "ERROR 2002 (HY000): Can't connect to local MySQL server", 'exit_code' => 1]);
assert_true($down === ['ok' => false, 'key' => 'labs.result.node_down', 'params' => ['node' => 'primary']], 'mysql lab: write to stopped primary = node_down');

$rej = $lab->runAction('write_replica', [], static fn () => ['stdout' => '', 'stderr' => "mysql: [Warning] Using a password on the command line interface can be insecure.\nERROR 1290 (HY000): The MySQL server is running with the --super-read-only option", 'exit_code' => 1]);
assert_true(!str_contains($rej['params']['error'], 'Warning') && str_starts_with($rej['params']['error'], 'ERROR 1290'), 'mysql lab: password warning stripped from error text');
assert_true($rej['ok'] === true && $rej['key'] === 'labs.mysql.result.replica_rejected', 'mysql lab: replica rejects writes (expected outcome = ok)');

$replies = ['LAST_INSERT_ID' => ['stdout' => "42\n", 'stderr' => '', 'exit_code' => 0], 'WHERE id=42' => ['stdout' => "1\n", 'stderr' => '', 'exit_code' => 0]];
$w = $lab->runAction('write_row', [], $fakeExec);
assert_true($w['ok'] && $w['key'] === 'labs.mysql.result.replicated' && $w['params']['id'] === 42 && is_int($w['params']['lag_ms']['replica1']), 'mysql lab: write_row measures lag per replica');
$calls = [];
$lab->runAction('write_rows', ['count' => 999999], $fakeExec);
assert_true(str_contains(implode("\n", array_column($calls, 1)), '10000'), 'mysql lab: write_rows clamps count');
$replies = [];

try {
    $lab->runAction('stop_node', ['node' => '../etc'], $fakeExec);
    assert_true(false, 'mysql lab: bad node rejected');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.invalid_node', 'mysql lab: bad node rejected');
}
try {
    $lab->runAction('rm_rf', [], $fakeExec);
    assert_true(false, 'mysql lab: unknown action');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.invalid_action', 'mysql lab: unknown action');
}
try {
    $lab->runAction('pause_replication', ['node' => 'primary'], $fakeExec);
    assert_true(false, 'mysql lab: pause on primary rejected');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.invalid_node', 'mysql lab: pause on primary rejected');
}

$replies = ['SHOW REPLICA STATUS' => ['stdout' => "Replica_IO_Running: Yes\nReplica_SQL_Running: Yes\nSeconds_Behind_Source: 1\n", 'stderr' => '', 'exit_code' => 0], 'COUNT(*)' => ['stdout' => "7\n", 'stderr' => '', 'exit_code' => 0]];
$allRunning = ['lab-mysql-replication-primary' => 'running', 'lab-mysql-replication-replica1' => 'running', 'lab-mysql-replication-replica2' => 'running'];
$topo = $lab->topology($fakeExec, $allRunning);
assert_true($topo['healthy'] === true && $topo['nodes'][1]['metrics']['behind'] === 1 && $topo['nodes'][0]['metrics']['rows'] === 7, 'mysql lab: topology healthy with metrics');
$topo = $lab->topology($fakeExec, ['lab-mysql-replication-primary' => 'exited'] + $allRunning);
assert_true($topo['healthy'] === false && $topo['nodes'][0]['state'] === 'exited' && $topo['nodes'][0]['metrics']['rows'] === null, 'mysql lab: stopped node = unhealthy, no exec');
$replies = [];

$healthy = ['healthy' => true, 'nodes' => []];
assert_true($lab->completesStep(0, '', [], $healthy), 'mysql lab: step build done when healthy');
assert_true(!$lab->completesStep(0, '', [], ['healthy' => false, 'nodes' => []]), 'mysql lab: build not done when unhealthy');
assert_true($lab->completesStep(1, 'write_row', ['ok' => true, 'key' => 'labs.mysql.result.replicated', 'params' => []], $healthy), 'mysql lab: write_primary done');
assert_true(!$lab->completesStep(1, 'write_row', ['ok' => false, 'key' => 'labs.result.node_down', 'params' => []], $healthy), 'mysql lab: failed write does not finish step');
assert_true(!$lab->completesStep(3, 'stop_node', ['ok' => true, 'key' => 'labs.result.node_stopped', 'params' => ['node' => 'primary']], $healthy), 'mysql lab: stop alone does not finish step 4');
assert_true($lab->completesStep(3, 'start_node', ['ok' => true, 'key' => 'labs.result.node_started', 'params' => ['node' => 'primary']], $healthy), 'mysql lab: restart+healthy finishes step 4');

// --- MongoDB sharding ---
$mongo = new MongoShardingLab();
$mdef = $mongo->definition();
assert_true($mdef['id'] === 'mongo-sharding' && $mdef['version'] === 1, 'mongo lab: id/version');
assert_true(array_column($mdef['nodes'], 'key') === ['router', 'config', 'shard-a', 'shard-b'] && array_column($mdef['nodes'], 'host_port') === [33201, 33202, 33203, 33204], 'mongo lab: nodes + fixed ports');
assert_true(array_column($mdef['steps'], 'key') === ['build', 'insert_users', 'find_user', 'stop_shard'], 'mongo lab: steps');
$myaml = $mongo->composeYaml();
$msvc = ComposeFileParser::services($myaml);
assert_true(count($msvc) === 4 && count(array_filter($msvc, static fn ($s) => $s['profile'] === 'lab-mongo-sharding' && str_starts_with((string) $s['container'], 'lab-mongo-sharding-'))) === 4, 'mongo lab: 4 prefixed services');
assert_true(substr_count($myaml, 'restart: "no"') === 4, 'mongo lab: restart no');
assert_true(str_contains($myaml, '"--configsvr","--replSet","cfg"') && str_contains($myaml, '"--shardsvr","--replSet","shA"') && str_contains($myaml, '"--shardsvr","--replSet","shB"') && str_contains($myaml, '"mongos","--configdb","cfg/lab-mongo-sharding-config:27017"'), 'mongo lab: roles in commands');

$calls = [];
$replies = ['rs.status().ok' => ['stdout' => "1\n", 'stderr' => '', 'exit_code' => 0], 'listShards' => ['stdout' => "2\n", 'stderr' => '', 'exit_code' => 0]];
assert_true($mongo->setup($fakeExec) === true, 'mongo lab: setup true when 2 shards listed');
assert_true(!str_contains(implode("\n", array_column($calls, 1)), 'rs.initiate'), 'mongo lab: no re-initiate when replica sets exist');
$calls = [];
$replies = [];
assert_true($mongo->setup($fakeExec) === false, 'mongo lab: setup false until shards listed');
$initiated = array_filter($calls, static fn ($c) => str_contains($c[1], 'rs.initiate'));
assert_true(count($initiated) === 3, 'mongo lab: initiates config + 2 shards');

$calls = [];
$mongo->runAction('insert_users', ['count' => 999999], $fakeExec);
assert_true(str_contains(implode("\n", array_column($calls, 1)), '10000'), 'mongo lab: insert clamps count');
$mdown = $mongo->runAction('find_user', [], static fn () => ['stdout' => '', 'stderr' => 'MongoNetworkError: connect ECONNREFUSED 127.0.0.1:27017', 'exit_code' => 1]);
assert_true($mdown === ['ok' => false, 'key' => 'labs.result.node_down', 'params' => ['node' => 'router']], 'mongo lab: router down = node_down');

$replies = ['explain()' => ['stdout' => '{"t":["shA"],"s":["shA","shB"],"found":1}' . "\n", 'stderr' => '', 'exit_code' => 0]];
$f = $mongo->runAction('find_user', ['userId' => 5], $fakeExec);
assert_true($f['ok'] && $f['key'] === 'labs.mongo.result.targeted' && $f['params']['shards'] === ['shA'] && $f['params']['scatter_shards'] === ['shA', 'shB'] && $f['params']['userId'] === 5, 'mongo lab: find_user reports targeted vs scatter');
$replies = [];

$healthy = ['healthy' => true, 'nodes' => []];
assert_true($mongo->completesStep(3, 'start_node', ['ok' => true, 'key' => 'labs.result.node_started', 'params' => ['node' => 'shard-b']], $healthy), 'mongo lab: restart shard-b finishes step 4');
assert_true(!$mongo->completesStep(3, 'start_node', ['ok' => true, 'key' => 'labs.result.node_started', 'params' => ['node' => 'shard-a']], $healthy), 'mongo lab: wrong node does not finish step 4');

// --- Postgres replication ---
$pg = new PostgresReplicationLab();
$pdef = $pg->definition();
assert_true($pdef['id'] === 'postgres-replication' && $pdef['version'] === 1, 'pg lab: id/version');
assert_true(array_column($pdef['nodes'], 'host_port') === [33301, 33302, 33303] && array_column($pdef['nodes'], 'container') === ['lab-postgres-replication-primary', 'lab-postgres-replication-replica1', 'lab-postgres-replication-replica2'], 'pg lab: nodes + ports');
assert_true(array_column($pdef['steps'], 'key') === ['build', 'write_primary', 'write_replica', 'stop_primary'], 'pg lab: steps');
$pyaml = $pg->composeYaml();
$psvc = ComposeFileParser::services($pyaml);
assert_true(count($psvc) === 3 && count(array_filter($psvc, static fn ($s) => $s['profile'] === 'lab-postgres-replication')) === 3, 'pg lab: 3 services in profile');
assert_true(substr_count($pyaml, 'restart: "no"') === 3, 'pg lab: restart no');
assert_true(str_contains($pyaml, 'wal_level=replica') && str_contains($pyaml, 'hot_standby=on'), 'pg lab: primary wal settings');
assert_true(substr_count($pyaml, 'pg_basebackup') === 2 && substr_count($pyaml, ' -R -X stream') === 2, 'pg lab: replicas bootstrap from primary');
assert_true(str_contains($pyaml, 'name: lab-postgres-replication-replica2-data'), 'pg lab: named volumes');

$calls = [];
$replies = [];
$pg->setup($fakeExec);
$pgAll = implode("\n", array_column($calls, 1));
assert_true(str_contains($pgAll, "rolname = 'repl'") && str_contains($pgAll, 'pg_reload_conf()') && str_contains($pgAll, 'grep -q'), 'pg lab: setup idempotent sql + hba');
$pg->setup($fakeExec);
assert_true(true, 'pg lab: setup re-runs without throwing');
$replies = ['pg_stat_wal_receiver' => ['stdout' => "streaming\n", 'stderr' => '', 'exit_code' => 0]];
assert_true($pg->setup($fakeExec) === true, 'pg lab: setup true when both replicas stream');
$replies = [];

$pdown = $pg->runAction('write_row', [], static fn () => ['stdout' => '', 'stderr' => 'psql: error: could not connect to server: Connection refused', 'exit_code' => 2]);
assert_true($pdown === ['ok' => false, 'key' => 'labs.result.node_down', 'params' => ['node' => 'primary']], 'pg lab: stopped primary = node_down');
$prej = $pg->runAction('write_replica', [], static fn () => ['stdout' => '', 'stderr' => 'ERROR:  cannot execute INSERT in a read-only transaction', 'exit_code' => 1]);
assert_true($prej['ok'] === true && $prej['key'] === 'labs.postgres.result.replica_rejected', 'pg lab: replica rejects writes');
$calls = [];
$pg->runAction('write_rows', ['count' => 999999], $fakeExec);
assert_true(str_contains(implode("\n", array_column($calls, 1)), '10000'), 'pg lab: write_rows clamps count');

$healthy = ['healthy' => true, 'nodes' => []];
assert_true($pg->completesStep(0, '', [], $healthy) && $pg->completesStep(2, 'write_replica', $prej, $healthy), 'pg lab: build + write_replica steps');
assert_true($pg->completesStep(3, 'start_node', ['ok' => true, 'key' => 'labs.result.node_started', 'params' => ['node' => 'primary']], $healthy), 'pg lab: restart primary finishes step 4');
assert_true(!$pg->completesStep(3, 'start_node', ['ok' => true, 'key' => 'labs.result.node_started', 'params' => ['node' => 'primary']], ['healthy' => false, 'nodes' => []]), 'pg lab: step 4 waits for replicas');

// --- LabRuntime ---
$tmp = sys_get_temp_dir() . '/labs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/runtime/status', 0777, true);
mkdir($tmp . '/project/compose', 0777, true);
file_put_contents($tmp . '/project/docker-compose.yml', "include:\n  - path: compose/redis.yml\n    project_directory: .\n");
$dockerLog = [];
$ports = [];
$live = [];
$busy = false;
$docker = static function (string $op, array $a) use (&$dockerLog, &$ports, &$live, &$busy) {
    $dockerLog[] = $op . ':' . implode(',', $a);

    return match ($op) {
        'published_ports' => $ports,
        'live_states' => $live,
        'compose_busy' => $busy,
        'request_compose' => 'req123',
        default => true,
    };
};
$replies = [];
$rt = new LabRuntime($tmp . '/runtime', $tmp . '/project', $fakeExec, $docker);
assert_true(array_keys(LabRuntime::drivers()) === ['mysql-replication', 'postgres-replication', 'mongo-sharding'], 'labs: three drivers in card order');
assert_true($rt->list()['active'] === null && count($rt->list()['labs']) === 3 && $rt->list()['labs'][0]['status'] === 'not_built', 'labs: empty list');

try {
    $rt->build('nope');
    assert_true(false, 'labs: unknown lab');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.not_found' && $e->status() === 404, 'labs: unknown lab 404');
}

$ports = [33102];
try {
    $rt->build('mysql-replication');
    assert_true(false, 'labs: port conflict');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.port_in_use' && !is_file($tmp . '/project/compose/lab-mysql-replication.yml') && $rt->list()['active'] === null, 'labs: port conflict refuses and writes nothing');
}
$ports = [];

assert_true($rt->build('mysql-replication') === 'req123', 'labs: build returns request id');
assert_true(is_file($tmp . '/project/compose/lab-mysql-replication.yml') && (new ComposeInclude($tmp . '/project'))->isIncluded('lab-mysql-replication.yml'), 'labs: build writes + includes compose file');
try {
    $rt->build('mongo-sharding');
    assert_true(false, 'labs: one lab at a time');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.other_lab_active', 'labs: one lab at a time');
}

$busy = true;
assert_true($rt->show('mysql-replication')['status'] === 'building', 'labs: building while compose job runs');
try {
    $rt->delete('mysql-replication');
    assert_true(false, 'labs: delete while building');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.busy', 'labs: delete refused while build running');
}
$busy = false;

$live = ['lab-mysql-replication-primary' => 'running'];
assert_true($rt->show('mysql-replication')['status'] === 'partial', 'labs: missing containers = partial');
assert_true($rt->show('mysql-replication')['topology']['nodes'][0]['state'] === 'running' && $rt->show('mysql-replication')['topology']['nodes'][1]['state'] === 'missing', 'labs: partial lab still reports per-node topology');

// running + wired: setup happens, step 0 completes on poll
$live = ['lab-mysql-replication-primary' => 'running', 'lab-mysql-replication-replica1' => 'running', 'lab-mysql-replication-replica2' => 'running'];
$replies = ['SHOW REPLICA STATUS' => ['stdout' => "Replica_IO_Running: Yes\nReplica_SQL_Running: Yes\nSeconds_Behind_Source: 0\n", 'stderr' => '', 'exit_code' => 0]];
$shown = $rt->show('mysql-replication');
assert_true($shown['status'] === 'running' && $shown['setup_done'] === true && $shown['step'] === 1 && $shown['topology']['healthy'] === true, 'labs: running lab sets up and completes build step');

$dockerLog = [];
$act = $rt->action('mysql-replication', 'stop_node', ['node' => 'primary']);
assert_true(in_array('stop:lab-mysql-replication-primary', $dockerLog, true) && $act['result']['key'] === 'labs.result.node_stopped', 'labs: stop_node stops the container');
try {
    $rt->action('mysql-replication', 'stop_node', ['node' => 'mysql_container']);
    assert_true(false, 'labs: action node validated');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.invalid_node', 'labs: action node validated before docker');
}
JobLock::exclusiveCreate(JobLock::path($tmp . '/runtime', 'lab-action.json'), ['started_at' => gmdate('Y-m-d\TH:i:s\Z')]);
try {
    $rt->action('mysql-replication', 'write_row', []);
    assert_true(false, 'labs: action lock');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.busy', 'labs: concurrent action refused');
}
JobLock::release(JobLock::path($tmp . '/runtime', 'lab-action.json'));

// step 4 completes on a later poll once healthy again
$state = json_decode((string) file_get_contents($tmp . '/runtime/status/labs.json'), true);
$state['step'] = 3;
file_put_contents($tmp . '/runtime/status/labs.json', json_encode($state));
$live['lab-mysql-replication-primary'] = 'running';
$replies['SHOW REPLICA STATUS'] = ['stdout' => "Replica_IO_Running: Connecting\nReplica_SQL_Running: Yes\n", 'stderr' => '', 'exit_code' => 0];
assert_true($rt->action('mysql-replication', 'start_node', ['node' => 'primary'])['step'] === 3, 'labs: step 4 not done while replicas reconnect');
$replies['SHOW REPLICA STATUS'] = ['stdout' => "Replica_IO_Running: Yes\nReplica_SQL_Running: Yes\nSeconds_Behind_Source: 0\n", 'stderr' => '', 'exit_code' => 0];
assert_true($rt->show('mysql-replication')['step'] === 4, 'labs: step 4 completes on next poll');
$rt->resetGuide('mysql-replication');
assert_true($rt->show('mysql-replication')['step'] === 1, 'labs: reset guide back to step after build');

$state = json_decode((string) file_get_contents($tmp . '/runtime/status/labs.json'), true);
$state['version'] = 0;
file_put_contents($tmp . '/runtime/status/labs.json', json_encode($state));
$before = file_get_contents($tmp . '/project/compose/lab-mysql-replication.yml');
assert_true($rt->show('mysql-replication')['outdated'] === true && file_get_contents($tmp . '/project/compose/lab-mysql-replication.yml') === $before, 'labs: outdated flagged, file untouched');
$replies = [];

$dockerLog = [];
$rt->delete('mysql-replication');
$log = implode("\n", $dockerLog);
assert_true(substr_count($log, 'remove_container:lab-mysql-replication-') === 3 && substr_count($log, 'remove_volume:lab-mysql-replication-') === 3, 'labs: delete removes only prefixed containers and volumes');
assert_true(!str_contains($log, 'mysql_container') && !str_contains($log, ':mysql-data'), 'labs: delete never touches core');
assert_true(!is_file($tmp . '/project/compose/lab-mysql-replication.yml') && !(new ComposeInclude($tmp . '/project'))->isIncluded('lab-mysql-replication.yml') && $rt->list()['active'] === null, 'labs: delete clears file, include and state');
$dockerLog = [];
$rt->delete('mysql-replication');
assert_true($dockerLog === [], 'labs: delete is idempotent');
try {
    $rt->action('mysql-replication', 'write_row', []);
    assert_true(false, 'labs: action needs built lab');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.not_built', 'labs: action needs built lab');
}

$ic = new InfraCompose($tmp . '/project');
assert_true($ic->isHiddenInServicesList('lab-mysql-replication.yml') && $ic->isProtectedFile('lab-mongo-sharding.yml') && !$ic->isHiddenInServicesList('label.yml') && !$ic->isHiddenInServicesList('lab-mine.yml') && !$ic->isProtectedFile('lab-mine.yml'), 'labs: lab files hidden and protected in Services');


// --- Final review fixes ---
$notRunning = static fn () => ['stdout' => '', 'stderr' => 'container not running', 'exit_code' => 125];
assert_true($lab->runAction('write_rows', ['count' => 5], $notRunning)['key'] === 'labs.result.node_down', 'fix: mysql exec on stopped container = node_down');
assert_true($pg->runAction('write_rows', ['count' => 5], $notRunning)['key'] === 'labs.result.node_down', 'fix: pg exec on stopped container = node_down');
assert_true($mongo->runAction('insert_users', ['count' => 5], $notRunning)['key'] === 'labs.result.node_down', 'fix: mongo exec on stopped container = node_down');

$live = ['lab-mysql-replication-primary' => 'running', 'lab-mysql-replication-replica1' => 'running', 'lab-mysql-replication-replica2' => 'running'];
$replies = ['SHOW REPLICA STATUS' => ['stdout' => "Replica_IO_Running: Yes\nReplica_SQL_Running: Yes\nSeconds_Behind_Source: 0\n", 'stderr' => '', 'exit_code' => 0]];
$rt->build('mysql-replication');
$statePath = $tmp . '/runtime/status/labs.json';
file_put_contents($statePath, json_encode(['lab' => 'mysql-replication', 'version' => 1, 'step' => 3, 'setup_done' => true, 'last_action' => 'start_node', 'last_result' => ['ok' => true, 'key' => 'labs.result.node_started', 'params' => ['node' => 'primary']]]));
$lockPath = JobLock::path($tmp . '/runtime', 'lab-action.json');
JobLock::exclusiveCreate($lockPath, ['started_at' => gmdate('Y-m-d\TH:i:s\Z')]);
$before = file_get_contents($statePath);
$polled = $rt->show('mysql-replication');
assert_true(file_get_contents($statePath) === $before && $polled['step'] === 3, 'fix: show() does not write state while an action holds the lock');
JobLock::release($lockPath);

file_put_contents($statePath, json_encode(['lab' => 'mysql-replication', 'version' => 1, 'step' => 1, 'setup_done' => true]));
JobLock::exclusiveCreate($lockPath, ['started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 600)]);
$r = $rt->action('mysql-replication', 'stop_node', ['node' => 'replica2']);
assert_true($r['result']['key'] === 'labs.result.node_stopped' && !is_file($lockPath), 'fix: stale action lock (>120s) is reclaimed');
JobLock::exclusiveCreate($lockPath, ['started_at' => gmdate('Y-m-d\TH:i:s\Z')]);
try {
    $rt->action('mysql-replication', 'write_row', []);
    assert_true(false, 'fix: fresh lock still busy');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.busy', 'fix: fresh lock still busy');
}
JobLock::release($lockPath);

$mtimeBefore = filemtime($statePath);
clearstatcache();
$stateBefore = file_get_contents($statePath);
$rt->show('mysql-replication');
$rt->show('mysql-replication');
assert_true(file_get_contents($statePath) === $stateBefore, 'fix: idle polling does not rewrite unchanged state');

$failRemove = static function (string $op, array $a) use ($docker) {
    return $op === 'remove_container' ? false : $docker($op, $a);
};
$rtFail = new LabRuntime($tmp . '/runtime', $tmp . '/project', $fakeExec, $failRemove);
try {
    $rtFail->delete('mysql-replication');
    assert_true(false, 'fix: delete aborts on removal failure');
} catch (HttpException $e) {
    assert_true($e->errorKey() === 'labs.delete_failed' && $rt->list()['active'] === 'mysql-replication' && is_file($tmp . '/project/compose/lab-mysql-replication.yml'), 'fix: failed removal keeps state and compose file');
}
$rt->delete('mysql-replication');
$replies = [];

echo "All checks passed\n";
