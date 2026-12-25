<?php

declare(strict_types=1);

namespace Manager\Models\Labs;

use Manager\Http\HttpException;

final class MysqlReplicationLab extends ReplicationLab
{
    public const ID = 'mysql-replication';

    protected const DEFAULT_VERSION = '8.0';

    protected const VERSIONS = ['8.0', '8.4'];

    /** Binary log + GTID settings every node runs with; the server recipe prints the same ones as my.cnf lines. */
    private const SERVER_FLAGS = ['log-bin' => 'mysql-bin', 'gtid-mode' => 'ON', 'enforce-gtid-consistency' => 'ON'];

    protected function id(): string
    {
        return self::ID;
    }

    protected function imageName(): string
    {
        return 'mysql';
    }

    protected function primaryPort(): int
    {
        return 33101;
    }

    public function definition(): array
    {
        return [
            'id' => self::ID,
            'version' => 1,
            'difficulty' => 'easy',
            'steps' => [
                ['key' => 'build', 'actions' => []],
                ['key' => 'write_primary', 'actions' => ['write_row']],
                ['key' => 'write_replica', 'actions' => ['write_replica']],
                ['key' => 'stop_primary', 'actions' => ['stop_node:primary', 'start_node:primary']],
            ],
            'free_actions' => ['write_rows', 'stop_node', 'start_node', 'pause_replication', 'resume_replication'],
        ] + $this->replicationDefinition(3306, 100, 400, 'mysql://root:root@127.0.0.1:%d/lab');
    }

    public function composeYaml(): string
    {
        $services = [];
        $serverId = 1;
        foreach ($this->ports() as $key => $port) {
            $services[] = [
                'key' => $key,
                'image' => $this->image(),
                'port' => $port,
                'internal_port' => 3306,
                'data_path' => '/var/lib/mysql',
                'environment' => ['MYSQL_ROOT_PASSWORD' => 'root'],
                // super_read_only is set by setup(): enabling it at boot breaks the image's init scripts.
                'command' => ['--server-id=' . $serverId++, ...array_map(static fn (string $k, string $v): string => "--{$k}={$v}", array_keys(self::SERVER_FLAGS), self::SERVER_FLAGS)],
            ];
        }

        return $this->renderCompose($services);
    }

    public function setup(callable $exec): bool
    {
        $primary = $this->sql($exec, 'primary', self::replUserSql('%', 'lab') . ' '
            . 'CREATE DATABASE IF NOT EXISTS lab; '
            . 'CREATE TABLE IF NOT EXISTS lab.events (id BIGINT AUTO_INCREMENT PRIMARY KEY, note VARCHAR(64), created_at TIMESTAMP(3) DEFAULT CURRENT_TIMESTAMP(3))');
        if ($primary['exit_code'] !== 0) {
            return false;
        }

        $wired = true;
        foreach ($this->replicaKeys() as $replica) {
            $status = $this->replicaStatus($exec, $replica);
            if (!$status['io'] || !$status['sql']) {
                // Short connect retry so replicas re-attach within seconds after the primary restarts.
                $this->sql($exec, $replica, 'STOP REPLICA; ' . self::changeSourceSql($this->container('primary'), 'lab', ', SOURCE_CONNECT_RETRY=2') . ' START REPLICA');
                $status = $this->replicaStatus($exec, $replica);
            }
            $this->sql($exec, $replica, 'SET GLOBAL super_read_only=ON');
            $wired = $wired && $status['io'] && $status['sql'];
        }

        return $wired;
    }

    public function recipe(): array
    {
        $cnf = static fn (int $serverId, array $extra): string => "[mysqld]\nserver-id = {$serverId}\n"
            . implode('', array_map(static fn (string $k, string $v): string => "{$k} = {$v}\n", array_keys($extra), $extra));
        $restart = ['lang' => 'bash', 'code' => 'sudo systemctl restart mysql'];
        $file = '/etc/mysql/mysql.conf.d/mysqld.cnf';
        $replicaCnf = [];
        foreach ($this->replicaKeys() as $i => $key) {
            $replicaCnf[] = ['lang' => 'ini', 'file' => $file . '  (' . $key . ')', 'code' => $cnf($i + 2, self::SERVER_FLAGS + ['read_only' => 'ON', 'super_read_only' => 'ON'])];
        }

        return [
            ['key' => 'config_primary', 'node' => 'primary', 'blocks' => [
                ['lang' => 'ini', 'file' => $file, 'code' => $cnf(1, self::SERVER_FLAGS + ['bind-address' => '0.0.0.0'])],
                $restart,
            ]],
            ['key' => 'repl_user', 'node' => 'primary', 'blocks' => [['lang' => 'sql', 'code' => self::replUserSql('<REPLICA_IP>', '<STRONG_PASSWORD>')]]],
            ['key' => 'config_replica', 'node' => 'replica', 'blocks' => [...$replicaCnf, $restart]],
            ['key' => 'copy_data', 'node' => 'replica', 'blocks' => [['lang' => 'bash', 'code' => "mysqldump -h <PRIMARY_IP> -u root -p --all-databases --single-transaction \\\n  --triggers --routines --events --set-gtid-purged=ON > primary.sql\nmysql -u root -p < primary.sql"]]],
            ['key' => 'start_replica', 'node' => 'replica', 'blocks' => [['lang' => 'sql', 'code' => self::changeSourceSql('<PRIMARY_IP>', '<STRONG_PASSWORD>', ', SOURCE_SSL=1') . "\nSTART REPLICA;"]]],
            ['key' => 'verify', 'node' => 'replica', 'blocks' => [['lang' => 'sql', 'code' => "SHOW REPLICA STATUS\\G\n-- Replica_IO_Running: Yes, Replica_SQL_Running: Yes"]]],
        ];
    }

    private static function replUserSql(string $host, string $password): string
    {
        return "CREATE USER IF NOT EXISTS 'repl'@'{$host}' IDENTIFIED BY '{$password}';\nGRANT REPLICATION SLAVE ON *.* TO 'repl'@'{$host}';";
    }

    private static function changeSourceSql(string $host, string $password, string $extra = ''): string
    {
        return "CHANGE REPLICATION SOURCE TO SOURCE_HOST='{$host}', SOURCE_USER='repl', SOURCE_PASSWORD='{$password}', "
            . "SOURCE_AUTO_POSITION=1, GET_SOURCE_PUBLIC_KEY=1{$extra};";
    }

    public function topology(callable $exec, array $liveStates): array
    {
        $healthy = true;
        $nodes = [];
        foreach (array_keys($this->ports()) as $key) {
            $state = $liveStates[$this->container($key)] ?? null;
            $running = $state === 'running';
            $metrics = ['rows' => null];
            if ($key !== 'primary') {
                $metrics += ['io' => false, 'sql' => false, 'behind' => null];
            }
            if ($running) {
                $count = $this->sql($exec, $key, 'SELECT COUNT(*) FROM lab.events');
                $metrics['rows'] = $count['exit_code'] === 0 ? (int) trim($count['stdout']) : null;
                if ($key !== 'primary') {
                    $metrics = array_merge($metrics, $this->replicaStatus($exec, $key));
                }
            }
            $healthy = $healthy && $running && ($key === 'primary' || ($metrics['io'] && $metrics['sql']));
            $nodes[] = ['key' => $key, 'state' => $state ?? 'missing', 'metrics' => $metrics];
        }

        return ['healthy' => $healthy, 'nodes' => $nodes];
    }

    public function runAction(string $action, array $params, callable $exec): array
    {
        switch ($action) {
            case 'write_row':
                $res = $this->sql($exec, 'primary', "INSERT INTO lab.events (note) VALUES ('lab'); SELECT LAST_INSERT_ID()");
                if ($res['exit_code'] !== 0) {
                    return $this->failure($res, 'primary');
                }
                $id = (int) trim($res['stdout']);

                return $this->result(true, 'labs.mysql.result.replicated', ['id' => $id, 'lag_ms' => $this->waitForRow($exec, $id)]);
            case 'write_replica':
                $res = $this->sql($exec, 'replica1', "INSERT INTO lab.events (note) VALUES ('from-replica')");
                if ($res['exit_code'] === 0) {
                    return $this->result(false, 'labs.mysql.result.replica_accepted', ['node' => 'replica1']);
                }
                if (str_contains($res['stderr'], '1290') || str_contains($res['stderr'], 'read-only')) {
                    return $this->result(true, 'labs.mysql.result.replica_rejected', ['node' => 'replica1', 'error' => trim($res['stderr'])]);
                }

                return $this->failure($res, 'replica1');
            case 'write_rows':
                $count = self::clampCount($params['count'] ?? null, 100);
                $res = $this->sql($exec, 'primary', 'SET SESSION cte_max_recursion_depth = 10001; '
                    . 'INSERT INTO lab.events (note) WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM seq WHERE n < ' . $count . ") SELECT CONCAT('bulk-', n) FROM seq");
                if ($res['exit_code'] !== 0) {
                    return $this->failure($res, 'primary');
                }

                return $this->result(true, 'labs.mysql.result.rows_written', ['count' => $count]);
            case 'stop_node':
            case 'start_node':
                $node = $this->node((string) ($params['node'] ?? ''))['key'];

                return $this->result(true, $action === 'stop_node' ? 'labs.result.node_stopped' : 'labs.result.node_started', ['node' => $node]);
            case 'pause_replication':
            case 'resume_replication':
                $node = $this->node((string) ($params['node'] ?? ''))['key'];
                if ($node === 'primary') {
                    throw new HttpException('labs.invalid_node', 422);
                }
                $pause = $action === 'pause_replication';
                $res = $this->sql($exec, $node, $pause ? 'STOP REPLICA' : 'START REPLICA');
                if ($res['exit_code'] !== 0) {
                    return $this->failure($res, $node);
                }

                return $this->result(true, $pause ? 'labs.mysql.result.replication_paused' : 'labs.mysql.result.replication_resumed', ['node' => $node]);
        }

        throw $this->invalidAction();
    }

    public function completesStep(int $stepIndex, string $action, array $result, array $topology): bool
    {
        $ok = ($result['ok'] ?? false) === true;

        return match ($stepIndex) {
            0 => $topology['healthy'] === true,
            1 => $action === 'write_row' && $ok,
            2 => $action === 'write_replica' && $ok,
            3 => $action === 'start_node' && $ok && ($result['params']['node'] ?? '') === 'primary' && $topology['healthy'] === true,
            default => false,
        };
    }

    /** @return array{io: bool, sql: bool, behind: ?int} */
    public static function parseReplicaStatus(string $stdout): array
    {
        $fields = [];
        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            if (preg_match('/^\s*(\w+):\s*(.*)$/', $line, $m)) {
                $fields[$m[1]] = trim($m[2]);
            }
        }
        $behind = $fields['Seconds_Behind_Source'] ?? 'NULL';

        return [
            'io' => ($fields['Replica_IO_Running'] ?? '') === 'Yes',
            'sql' => ($fields['Replica_SQL_Running'] ?? '') === 'Yes',
            'behind' => is_numeric($behind) ? (int) $behind : null,
        ];
    }

    /** @return array{io: bool, sql: bool, behind: ?int} */
    private function replicaStatus(callable $exec, string $node): array
    {
        // \G output needs column names, so no -N here.
        $res = $exec($this->container($node), ['mysql', '-uroot', '-proot', '-e', 'SHOW REPLICA STATUS\G']);

        return self::parseReplicaStatus($res['exit_code'] === 0 ? $res['stdout'] : '');
    }

    /** @return array<string, ?int> replica => ms until the row was visible, null after 5s */
    private function waitForRow(callable $exec, int $id): array
    {
        $start = hrtime(true);
        $lag = array_fill_keys($this->replicaKeys(), null);
        while (in_array(null, $lag, true) && (hrtime(true) - $start) < 5_000_000_000) {
            foreach ($lag as $replica => $ms) {
                if ($ms !== null) {
                    continue;
                }
                $res = $this->sql($exec, $replica, 'SELECT COUNT(*) FROM lab.events WHERE id=' . $id);
                if ($res['exit_code'] === 0 && trim($res['stdout']) === '1') {
                    $lag[$replica] = intdiv(hrtime(true) - $start, 1_000_000);
                }
            }
            if (in_array(null, $lag, true)) {
                usleep(50_000);
            }
        }

        return $lag;
    }

    /** @return array{ok: bool, key: string, params: array<string, mixed>} */
    private function failure(array $res, string $node): array
    {
        if (preg_match("/\b(2002|2003|2013)\b|Can't connect|Lost connection|container not running/", $res['stderr'])) {
            return $this->result(false, 'labs.result.node_down', ['node' => $node]);
        }

        return $this->result(false, 'labs.result.command_failed', ['node' => $node, 'error' => trim($res['stderr'])]);
    }

    /** @return array{stdout: string, stderr: string, exit_code: int} */
    private function sql(callable $exec, string $node, string $sql): array
    {
        $res = $exec($this->container($node), ['mysql', '-uroot', '-proot', '-N', '-e', $sql]);
        // The CLI always warns about -p on stderr; keep only the real error for the UI.
        $res['stderr'] = trim((string) preg_replace('/^mysql: \[Warning\].*\R?/m', '', $res['stderr']));

        return $res;
    }
}
