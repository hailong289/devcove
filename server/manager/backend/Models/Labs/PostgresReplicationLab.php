<?php

declare(strict_types=1);

namespace Manager\Models\Labs;

final class PostgresReplicationLab extends ReplicationLab
{
    public const ID = 'postgres-replication';

    protected const DEFAULT_VERSION = '16';

    protected const VERSIONS = ['15', '16', '17'];

    /** Primary settings for streaming replication; the server recipe prints the same ones as postgresql.conf lines. */
    private const PRIMARY_SETTINGS = ['wal_level' => 'replica', 'max_wal_senders' => '10', 'hot_standby' => 'on'];

    protected function id(): string
    {
        return self::ID;
    }

    protected function imageName(): string
    {
        return 'postgres';
    }

    protected function primaryPort(): int
    {
        return 33301;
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
            'free_actions' => ['write_rows', 'stop_node', 'start_node'],
        ] + $this->replicationDefinition(5432, 50, 50, 'postgresql://postgres:root@127.0.0.1:%d/postgres');
    }

    public function composeYaml(): string
    {
        $primary = $this->container('primary');
        // $$ escapes compose interpolation. A replica clones the primary once (waiting until setup() creates the repl role), then runs read-only.
        $bootstrap = 'chown -R postgres:postgres "$$PGDATA" && chmod 700 "$$PGDATA"; '
            . 'if [ ! -s "$$PGDATA/PG_VERSION" ]; then '
            . 'until gosu postgres pg_basebackup -h ' . $primary . ' -U repl -D "$$PGDATA" -R -X stream; do rm -rf "$$PGDATA"/*; echo waiting for primary; sleep 2; done; '
            . 'fi; exec gosu postgres postgres -c hot_standby=on';

        $services = [];
        foreach ($this->ports() as $key => $port) {
            $service = [
                'key' => $key,
                'image' => $this->image(),
                'port' => $port,
                'internal_port' => 5432,
                'data_path' => '/var/lib/postgresql/data',
                'environment' => ['POSTGRES_PASSWORD' => 'root'],
            ];
            if ($key === 'primary') {
                $service['command'] = ['postgres'];
                foreach (self::PRIMARY_SETTINGS as $name => $value) {
                    array_push($service['command'], '-c', "{$name}={$value}");
                }
            } else {
                $service['environment']['PGPASSWORD'] = 'lab';
                $service['entrypoint'] = ['bash', '-c', $bootstrap];
            }
            $services[] = $service;
        }

        return $this->renderCompose($services);
    }

    public function setup(callable $exec): bool
    {
        $res = $this->sql($exec, 'primary', "DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'repl') THEN "
            . self::replRoleSql('lab') . " END IF; END \$\$; "
            . 'CREATE TABLE IF NOT EXISTS events (id BIGSERIAL PRIMARY KEY, note TEXT, created_at TIMESTAMPTZ DEFAULT now())');
        if ($res['exit_code'] !== 0) {
            return false;
        }
        $exec($this->container('primary'), ['bash', '-c', 'grep -q "^host replication repl" "$PGDATA/pg_hba.conf" || echo "' . self::hbaLine('all') . '" >> "$PGDATA/pg_hba.conf"']);
        $this->sql($exec, 'primary', 'SELECT pg_reload_conf()');

        foreach ($this->replicaKeys() as $replica) {
            if (!$this->streaming($exec, $replica)) {
                return false;
            }
        }

        return true;
    }

    public function recipe(): array
    {
        $etc = "/etc/postgresql/{$this->version}/main";
        $data = "/var/lib/postgresql/{$this->version}/main";
        $conf = "listen_addresses = '*'\n" . implode('', array_map(static fn (string $k, string $v): string => "{$k} = {$v}\n", array_keys(self::PRIMARY_SETTINGS), self::PRIMARY_SETTINGS));

        return [
            ['key' => 'config_primary', 'node' => 'primary', 'blocks' => [
                ['lang' => 'ini', 'file' => $etc . '/postgresql.conf', 'code' => $conf],
                ['lang' => 'bash', 'code' => 'sudo systemctl restart postgresql'],
            ]],
            ['key' => 'repl_role', 'node' => 'primary', 'blocks' => [['lang' => 'sql', 'code' => self::replRoleSql('<STRONG_PASSWORD>')]]],
            ['key' => 'hba', 'node' => 'primary', 'blocks' => [
                ['lang' => 'ini', 'file' => $etc . '/pg_hba.conf', 'code' => self::hbaLine('<REPLICA_IP>/32')],
                ['lang' => 'bash', 'code' => 'sudo systemctl reload postgresql'],
            ]],
            ['key' => 'basebackup', 'node' => 'replica', 'blocks' => [['lang' => 'bash', 'code' => "sudo systemctl stop postgresql\n"
                . "sudo -u postgres rm -rf {$data}/*\n"
                . "sudo -u postgres pg_basebackup -h <PRIMARY_IP> -U repl -D {$data} -R -X stream -P\n"
                . 'sudo systemctl start postgresql']]],
            ['key' => 'verify', 'node' => 'primary', 'blocks' => [
                ['lang' => 'sql', 'code' => "-- Primary\nSELECT client_addr, state FROM pg_stat_replication;"],
                ['lang' => 'sql', 'code' => "-- Replica\nSELECT status FROM pg_stat_wal_receiver;  -- streaming"],
            ]],
        ];
    }

    private static function replRoleSql(string $password): string
    {
        return "CREATE ROLE repl REPLICATION LOGIN PASSWORD '{$password}';";
    }

    private static function hbaLine(string $from): string
    {
        return "host replication repl {$from} scram-sha-256";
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
                $metrics += ['streaming' => false, 'behind' => null];
            }
            if ($running) {
                $count = $this->sql($exec, $key, 'SELECT count(*) FROM events');
                $metrics['rows'] = $count['exit_code'] === 0 ? (int) $this->firstLine($count) : null;
                if ($key !== 'primary') {
                    $metrics['streaming'] = $this->streaming($exec, $key);
                    // Time since the last replayed write grows while the primary is idle, so a caught-up replica reports 0.
                    $lag = $this->sql($exec, $key, 'SELECT CASE WHEN pg_last_wal_receive_lsn() = pg_last_wal_replay_lsn() THEN 0 '
                        . 'ELSE EXTRACT(EPOCH FROM now() - pg_last_xact_replay_timestamp())::int END');
                    $metrics['behind'] = is_numeric($this->firstLine($lag)) ? (int) $this->firstLine($lag) : null;
                }
            }
            $healthy = $healthy && $running && ($key === 'primary' || $metrics['streaming']);
            $nodes[] = ['key' => $key, 'state' => $state ?? 'missing', 'metrics' => $metrics];
        }

        return ['healthy' => $healthy, 'nodes' => $nodes];
    }

    public function runAction(string $action, array $params, callable $exec): array
    {
        switch ($action) {
            case 'write_row':
                $res = $this->sql($exec, 'primary', "INSERT INTO events (note) VALUES ('lab') RETURNING id");
                if ($res['exit_code'] !== 0) {
                    return $this->failure($res, 'primary');
                }
                $id = (int) $this->firstLine($res);

                return $this->result(true, 'labs.postgres.result.replicated', ['id' => $id, 'lag_ms' => $this->waitForRow($exec, $id)]);
            case 'write_replica':
                $res = $this->sql($exec, 'replica1', "INSERT INTO events (note) VALUES ('from-replica')");
                if ($res['exit_code'] === 0) {
                    return $this->result(false, 'labs.postgres.result.replica_accepted', ['node' => 'replica1']);
                }
                if (str_contains($res['stderr'], 'read-only transaction')) {
                    return $this->result(true, 'labs.postgres.result.replica_rejected', ['node' => 'replica1', 'error' => trim($res['stderr'])]);
                }

                return $this->failure($res, 'replica1');
            case 'write_rows':
                $count = self::clampCount($params['count'] ?? null, 100);
                $res = $this->sql($exec, 'primary', "INSERT INTO events (note) SELECT 'bulk-' || g FROM generate_series(1, {$count}) g");
                if ($res['exit_code'] !== 0) {
                    return $this->failure($res, 'primary');
                }

                return $this->result(true, 'labs.postgres.result.rows_written', ['count' => $count]);
            case 'stop_node':
            case 'start_node':
                $node = $this->node((string) ($params['node'] ?? ''))['key'];

                return $this->result(true, $action === 'stop_node' ? 'labs.result.node_stopped' : 'labs.result.node_started', ['node' => $node]);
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

    private function streaming(callable $exec, string $replica): bool
    {
        return $this->firstLine($this->sql($exec, $replica, 'SELECT status FROM pg_stat_wal_receiver')) === 'streaming';
    }

    /** @return array<string, ?int> replica => ms until the row was visible, null after 5s */
    private function waitForRow(callable $exec, int $id): array
    {
        $start = hrtime(true);
        $lag = array_fill_keys($this->replicaKeys(), null);
        while (in_array(null, $lag, true) && (hrtime(true) - $start) < 5_000_000_000) {
            foreach ($lag as $replica => $ms) {
                if ($ms === null && $this->firstLine($this->sql($exec, $replica, 'SELECT count(*) FROM events WHERE id=' . $id)) === '1') {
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
        if (preg_match('/could not connect|Connection refused|starting up|shutting down|No such file or directory|container not running/', $res['stderr'])) {
            return $this->result(false, 'labs.result.node_down', ['node' => $node]);
        }

        return $this->result(false, 'labs.result.command_failed', ['node' => $node, 'error' => trim($res['stderr'])]);
    }

    private function firstLine(array $res): string
    {
        return $res['exit_code'] === 0 ? trim(explode("\n", $res['stdout'])[0]) : '';
    }

    /** @return array{stdout: string, stderr: string, exit_code: int} */
    private function sql(callable $exec, string $node, string $sql): array
    {
        return $exec($this->container($node), ['psql', '-qtAX', '-U', 'postgres', '-c', $sql]);
    }
}
