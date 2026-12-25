<?php

declare(strict_types=1);

namespace Manager\Models\Labs;

final class PostgresReplicationLab extends BaseLab
{
    public const ID = 'postgres-replication';

    private const IMAGE = 'public.ecr.aws/docker/library/postgres:16';

    private const NODES = ['primary' => 33301, 'replica1' => 33302, 'replica2' => 33303];

    private const REPLICAS = ['replica1', 'replica2'];

    protected function id(): string
    {
        return self::ID;
    }

    public function definition(): array
    {
        $nodes = [];
        foreach (self::NODES as $key => $port) {
            $nodes[] = $this->nodeDef($key, $key === 'primary' ? 'primary' : 'replica', $port, 5432);
        }

        return [
            'id' => self::ID,
            'version' => 1,
            'difficulty' => 'easy',
            'ram_mb' => 200,
            'containers' => 3,
            'nodes' => $nodes,
            'links' => [
                ['from' => 'primary', 'to' => 'replica1', 'kind' => 'replicates'],
                ['from' => 'primary', 'to' => 'replica2', 'kind' => 'replicates'],
            ],
            'steps' => [
                ['key' => 'build', 'actions' => []],
                ['key' => 'write_primary', 'actions' => ['write_row']],
                ['key' => 'write_replica', 'actions' => ['write_replica']],
                ['key' => 'stop_primary', 'actions' => ['stop_node:primary', 'start_node:primary']],
            ],
            'free_actions' => ['write_rows', 'stop_node', 'start_node'],
            'connections' => array_map(
                static fn (string $key, int $port): array => ['node' => $key, 'uri' => "postgresql://postgres:root@127.0.0.1:{$port}/postgres"],
                array_keys(self::NODES),
                self::NODES,
            ),
        ];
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
        foreach (array_keys(self::NODES) as $key) {
            $service = [
                'key' => $key,
                'image' => self::IMAGE,
                'port' => self::NODES[$key],
                'internal_port' => 5432,
                'data_path' => '/var/lib/postgresql/data',
                'environment' => ['POSTGRES_PASSWORD' => 'root'],
            ];
            if ($key === 'primary') {
                $service['command'] = ['postgres', '-c', 'wal_level=replica', '-c', 'max_wal_senders=10', '-c', 'hot_standby=on'];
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
            . "CREATE ROLE repl REPLICATION LOGIN PASSWORD 'lab'; END IF; END \$\$; "
            . 'CREATE TABLE IF NOT EXISTS events (id BIGSERIAL PRIMARY KEY, note TEXT, created_at TIMESTAMPTZ DEFAULT now())');
        if ($res['exit_code'] !== 0) {
            return false;
        }
        $exec($this->container('primary'), ['bash', '-c', 'grep -q "^host replication repl" "$PGDATA/pg_hba.conf" || echo "host replication repl all scram-sha-256" >> "$PGDATA/pg_hba.conf"']);
        $this->sql($exec, 'primary', 'SELECT pg_reload_conf()');

        foreach (self::REPLICAS as $replica) {
            if (!$this->streaming($exec, $replica)) {
                return false;
            }
        }

        return true;
    }

    public function topology(callable $exec, array $liveStates): array
    {
        $healthy = true;
        $nodes = [];
        foreach (array_keys(self::NODES) as $key) {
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
                    $lag = $this->sql($exec, $key, 'SELECT EXTRACT(EPOCH FROM now() - pg_last_xact_replay_timestamp())::int');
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
        $lag = array_fill_keys(self::REPLICAS, null);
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
