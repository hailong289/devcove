<?php

declare(strict_types=1);

namespace Manager\Models\Labs;

final class MongoShardingLab extends BaseLab
{
    public const ID = 'mongo-sharding';

    private const IMAGE = 'public.ecr.aws/docker/library/mongo:7';

    private const NODES = ['router' => 33201, 'config' => 33202, 'shard-a' => 33203, 'shard-b' => 33204];

    private const SHARD_COLLECTION = "sh.enableSharding('lab'); sh.shardCollection('lab.users', { userId: 'hashed' })";

    /** node => replica set name */
    private const REPLICA_SETS = ['config' => 'cfg', 'shard-a' => 'shA', 'shard-b' => 'shB'];

    protected function id(): string
    {
        return self::ID;
    }

    public function definition(): array
    {
        $nodes = [];
        foreach (self::NODES as $key => $port) {
            $nodes[] = $this->nodeDef($key, $key === 'router' || $key === 'config' ? $key : 'shard', $port, 27017);
        }

        return [
            'id' => self::ID,
            'version' => 1,
            'difficulty' => 'medium',
            'ram_mb' => 500,
            'containers' => 4,
            'nodes' => $nodes,
            'links' => [
                ['from' => 'router', 'to' => 'config', 'kind' => 'routes'],
                ['from' => 'router', 'to' => 'shard-a', 'kind' => 'routes'],
                ['from' => 'router', 'to' => 'shard-b', 'kind' => 'routes'],
            ],
            'steps' => [
                ['key' => 'build', 'actions' => []],
                ['key' => 'insert_users', 'actions' => ['insert_users']],
                ['key' => 'find_user', 'actions' => ['find_user']],
                ['key' => 'stop_shard', 'actions' => ['stop_node:shard-b', 'query_both', 'start_node:shard-b']],
            ],
            'free_actions' => ['insert_users', 'find_user', 'stop_node', 'start_node'],
            'connections' => [['node' => 'router', 'uri' => 'mongodb://127.0.0.1:33201/lab']],
        ];
    }

    public function image(): string
    {
        return self::IMAGE;
    }

    public function recipe(): array
    {
        $mongod = static fn (string $role, string $set): string => "sharding:\n  clusterRole: {$role}\nreplication:\n  replSetName: {$set}\nnet:\n  bindIp: 0.0.0.0\n  port: 27017\n";
        $initiate = static fn (string $set, string $ip, bool $configsvr = false): string => 'rs.initiate(' . json_encode(
            ['_id' => $set] + ($configsvr ? ['configsvr' => true] : []) + ['members' => [['_id' => 0, 'host' => $ip . ':27017']]],
            JSON_UNESCAPED_SLASHES,
        ) . ')';
        $shards = [];
        foreach (['shard-a' => 'SHARD_A_IP', 'shard-b' => 'SHARD_B_IP'] as $node => $ip) {
            $set = self::REPLICA_SETS[$node];
            $shards[] = ['lang' => 'yaml', 'file' => "/etc/mongod.conf  ({$node})", 'code' => $mongod('shardsvr', $set)];
            $shards[] = ['lang' => 'js', 'code' => $initiate($set, "<{$ip}>")];
        }

        return [
            ['key' => 'config_server', 'node' => 'config', 'blocks' => [
                ['lang' => 'yaml', 'file' => '/etc/mongod.conf', 'code' => $mongod('configsvr', self::REPLICA_SETS['config'])],
                ['lang' => 'bash', 'code' => 'sudo systemctl restart mongod'],
                ['lang' => 'js', 'code' => $initiate(self::REPLICA_SETS['config'], '<CONFIG_IP>', true)],
            ]],
            ['key' => 'shards', 'node' => 'shard', 'blocks' => $shards],
            ['key' => 'router', 'node' => 'router', 'blocks' => [
                ['lang' => 'yaml', 'file' => '/etc/mongos.conf', 'code' => "sharding:\n  configDB: " . self::REPLICA_SETS['config'] . "/<CONFIG_IP>:27017\nnet:\n  bindIp: 0.0.0.0\n  port: 27017\n"],
                ['lang' => 'bash', 'code' => 'mongos --config /etc/mongos.conf'],
            ]],
            ['key' => 'add_shards', 'node' => 'router', 'blocks' => [['lang' => 'js', 'code' => "sh.addShard('" . self::REPLICA_SETS['shard-a'] . "/<SHARD_A_IP>:27017')\nsh.addShard('" . self::REPLICA_SETS['shard-b'] . "/<SHARD_B_IP>:27017')"]]],
            ['key' => 'shard_collection', 'node' => 'router', 'blocks' => [['lang' => 'js', 'code' => self::SHARD_COLLECTION]]],
            ['key' => 'verify', 'node' => 'router', 'blocks' => [['lang' => 'js', 'code' => 'sh.status()']]],
        ];
    }

    public function composeYaml(): string
    {
        $services = [];
        foreach (self::NODES as $key => $port) {
            $command = match ($key) {
                'router' => ['mongos', '--configdb', 'cfg/' . $this->container('config') . ':27017', '--bind_ip_all', '--port', '27017'],
                'config' => ['mongod', '--configsvr', '--replSet', 'cfg', '--port', '27017', '--bind_ip_all'],
                default => ['mongod', '--shardsvr', '--replSet', self::REPLICA_SETS[$key], '--port', '27017', '--bind_ip_all'],
            };
            $services[] = [
                'key' => $key,
                'image' => self::IMAGE,
                'port' => $port,
                'internal_port' => 27017,
                'data_path' => $key === 'config' ? '/data/configdb' : '/data/db',
                'command' => $command,
            ];
        }

        return $this->renderCompose($services);
    }

    public function setup(callable $exec): bool
    {
        foreach (self::REPLICA_SETS as $node => $set) {
            if (trim($this->js($exec, $node, 'try { print(rs.status().ok) } catch (e) { print(0) }')['stdout']) === '1') {
                continue;
            }
            $config = ['_id' => $set, 'members' => [['_id' => 0, 'host' => $this->container($node) . ':27017']]];
            if ($node === 'config') {
                $config['configsvr'] = true;
            }
            $this->js($exec, $node, 'rs.initiate(' . json_encode($config, JSON_UNESCAPED_SLASHES) . ')');
        }

        if ($this->shardCount($exec) < 2) {
            foreach (['shard-a', 'shard-b'] as $shard) {
                $this->js($exec, 'router', "sh.addShard('" . self::REPLICA_SETS[$shard] . '/' . $this->container($shard) . ":27017')");
            }
        }
        $this->js($exec, 'router', self::SHARD_COLLECTION);

        return $this->shardCount($exec) === 2;
    }

    public function topology(callable $exec, array $liveStates): array
    {
        $healthy = true;
        $nodes = [];
        foreach (array_keys(self::NODES) as $key) {
            $state = $liveStates[$this->container($key)] ?? null;
            $running = $state === 'running';
            $metrics = [];
            if ($key === 'router') {
                $metrics['shards'] = $running ? $this->shardCount($exec) : null;
                $healthy = $healthy && $metrics['shards'] === 2;
            } elseif ($key !== 'config') {
                $metrics['documents'] = $running ? $this->countOn($exec, $key) : null;
            }
            $healthy = $healthy && $running;
            $nodes[] = ['key' => $key, 'state' => $state ?? 'missing', 'metrics' => $metrics];
        }

        return ['healthy' => $healthy, 'nodes' => $nodes];
    }

    public function runAction(string $action, array $params, callable $exec): array
    {
        switch ($action) {
            case 'insert_users':
                $count = self::clampCount($params['count'] ?? null, 1000);
                $res = $this->js($exec, 'router', "const c = db.getSiblingDB('lab').users; const base = c.countDocuments(); const docs = [];"
                    . ' for (let i = 0; i < ' . $count . "; i++) { docs.push({ userId: base + i + 1, name: 'user' + (base + i + 1) }) }"
                    . ' c.insertMany(docs); print(docs.length)');
                if ($res['exit_code'] !== 0) {
                    return $this->failure($res, 'router');
                }

                return $this->result(true, 'labs.mongo.result.inserted', [
                    'count' => $count,
                    'per_shard' => ['shard-a' => $this->countOn($exec, 'shard-a'), 'shard-b' => $this->countOn($exec, 'shard-b')],
                ]);
            case 'find_user':
                $userId = max(1, (int) ($params['userId'] ?? 1));
                $res = $this->js($exec, 'router', "const c = db.getSiblingDB('lab').users;"
                    . " const shards = (p) => (p.queryPlanner.winningPlan.shards || []).map((s) => s.shardName);"
                    . ' print(EJSON.stringify({ t: shards(c.find({ userId: ' . $userId . " }).explain()), s: shards(c.find({ name: 'user" . $userId . "' }).explain()), found: c.countDocuments({ userId: " . $userId . ' }) }))');
                $data = json_decode(trim($res['stdout']), true);
                if ($res['exit_code'] !== 0 || !is_array($data)) {
                    return $this->failure($res, 'router');
                }

                return $this->result(true, 'labs.mongo.result.targeted', [
                    'userId' => $userId,
                    'found' => (int) ($data['found'] ?? 0),
                    'shards' => array_values($data['t'] ?? []),
                    'scatter_shards' => array_values($data['s'] ?? []),
                ]);
            case 'query_both':
                $sample = $this->js($exec, 'shard-a', "const d = db.getSiblingDB('lab').users.findOne({}, { userId: 1 }); print(d ? d.userId : 0)");
                $userOnA = (int) trim($sample['stdout']);
                $all = $this->js($exec, 'router', "print(db.getSiblingDB('lab').users.find({}).maxTimeMS(3000).itcount())");
                $one = $this->js($exec, 'router', "print(db.getSiblingDB('lab').users.find({ userId: " . $userOnA . ' }).maxTimeMS(3000).itcount())');

                return $this->result(true, 'labs.mongo.result.query_both', ['results' => [
                    'all_shards' => $all['exit_code'] === 0 ? 'ok' : 'failed',
                    'shard_a_only' => $userOnA > 0 && $one['exit_code'] === 0 ? 'ok' : 'failed',
                ]]);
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
            1 => $action === 'insert_users' && $ok,
            2 => $action === 'find_user' && $ok,
            3 => $action === 'start_node' && $ok && ($result['params']['node'] ?? '') === 'shard-b' && $topology['healthy'] === true,
            default => false,
        };
    }

    private function shardCount(callable $exec): int
    {
        $res = $this->js($exec, 'router', 'try { print(db.adminCommand({ listShards: 1 }).shards.length) } catch (e) { print(0) }');

        return $res['exit_code'] === 0 ? (int) trim($res['stdout']) : 0;
    }

    private function countOn(callable $exec, string $node): ?int
    {
        $res = $this->js($exec, $node, "print(db.getSiblingDB('lab').users.countDocuments())");

        return $res['exit_code'] === 0 ? (int) trim($res['stdout']) : null;
    }

    /** @return array{ok: bool, key: string, params: array<string, mixed>} */
    private function failure(array $res, string $node): array
    {
        if (preg_match('/MongoNetworkError|MongoServerSelectionError|ECONNREFUSED|ENOTFOUND|container not running/', $res['stderr'] . $res['stdout'])) {
            return $this->result(false, 'labs.result.node_down', ['node' => $node]);
        }

        return $this->result(false, 'labs.result.command_failed', ['node' => $node, 'error' => trim($res['stderr'])]);
    }

    /** @return array{stdout: string, stderr: string, exit_code: int} */
    private function js(callable $exec, string $node, string $script): array
    {
        return $exec($this->container($node), ['mongosh', '--quiet', '--eval', $script]);
    }
}
