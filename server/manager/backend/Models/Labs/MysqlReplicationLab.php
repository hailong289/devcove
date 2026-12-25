<?php

declare(strict_types=1);

namespace Manager\Models\Labs;

final class MysqlReplicationLab extends BaseLab
{
    public const ID = 'mysql-replication';

    private const IMAGE = 'public.ecr.aws/docker/library/mysql:8.0';

    private const NODES = ['primary' => 33101, 'replica1' => 33102, 'replica2' => 33103];

    protected function id(): string
    {
        return self::ID;
    }

    public function definition(): array
    {
        $nodes = [];
        foreach (self::NODES as $key => $port) {
            $nodes[] = $this->nodeDef($key, $key === 'primary' ? 'primary' : 'replica', $port, 3306);
        }

        return [
            'id' => self::ID,
            'version' => 1,
            'difficulty' => 'easy',
            'ram_mb' => 1200,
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
            'free_actions' => ['write_rows', 'stop_node', 'start_node', 'pause_replication', 'resume_replication'],
            'connections' => array_map(
                static fn (string $key, int $port): array => ['node' => $key, 'uri' => "mysql://root:root@127.0.0.1:{$port}/lab"],
                array_keys(self::NODES),
                self::NODES,
            ),
        ];
    }

    public function composeYaml(): string
    {
        $services = [];
        $serverId = 1;
        foreach (self::NODES as $key => $port) {
            $services[] = [
                'key' => $key,
                'image' => self::IMAGE,
                'port' => $port,
                'internal_port' => 3306,
                'data_path' => '/var/lib/mysql',
                'environment' => ['MYSQL_ROOT_PASSWORD' => 'root'],
                // super_read_only is set by setup(): enabling it at boot breaks the image's init scripts.
                'command' => ['--server-id=' . $serverId++, '--log-bin=mysql-bin', '--gtid-mode=ON', '--enforce-gtid-consistency=ON'],
            ];
        }

        return $this->renderCompose($services);
    }

    public function setup(callable $exec): bool
    {
        throw $this->invalidAction();
    }

    public function topology(callable $exec, array $liveStates): array
    {
        throw $this->invalidAction();
    }

    public function runAction(string $action, array $params, callable $exec): array
    {
        throw $this->invalidAction();
    }

    public function completesStep(int $stepIndex, string $action, array $result, array $topology): bool
    {
        return false;
    }
}
