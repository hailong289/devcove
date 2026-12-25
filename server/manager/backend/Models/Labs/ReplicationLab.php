<?php

declare(strict_types=1);

namespace Manager\Models\Labs;

use Manager\Http\HttpException;

/** One primary plus a user-chosen number of replicas on consecutive host ports, on a user-chosen server version. */
abstract class ReplicationLab extends BaseLab
{
    public const MIN_REPLICAS = 1;

    public const MAX_REPLICAS = 3;

    public const DEFAULT_REPLICAS = 2;

    protected readonly int $replicas;

    protected readonly string $version;

    public function __construct(mixed $replicas = self::DEFAULT_REPLICAS, mixed $version = null)
    {
        $version ??= static::DEFAULT_VERSION;
        if (!is_string($version) || !in_array($version, static::VERSIONS, true)) {
            throw new HttpException('labs.invalid_version', 422);
        }
        $this->version = $version;
        if (!is_int($replicas) && !(is_string($replicas) && ctype_digit($replicas))) {
            throw new HttpException('labs.invalid_option', 422);
        }
        $replicas = (int) $replicas;
        if ($replicas < self::MIN_REPLICAS || $replicas > self::MAX_REPLICAS) {
            throw new HttpException('labs.invalid_option', 422);
        }
        $this->replicas = $replicas;
    }

    /** Selectable image tags. */
    protected const VERSIONS = [];

    /** The version labs ran before the choice existed, so older lab state keeps working. */
    protected const DEFAULT_VERSION = '';

    abstract protected function primaryPort(): int;

    abstract protected function imageName(): string;

    public function image(): string
    {
        return 'public.ecr.aws/docker/library/' . $this->imageName() . ':' . $this->version;
    }

    /** @return list<string> replica1..replicaN */
    protected function replicaKeys(): array
    {
        return array_map(static fn (int $i): string => 'replica' . $i, range(1, $this->replicas));
    }

    /** @return array<string, int> node key => host port */
    protected function ports(): array
    {
        $ports = ['primary' => $this->primaryPort()];
        foreach ($this->replicaKeys() as $i => $key) {
            $ports[$key] = $this->primaryPort() + $i + 1;
        }

        return $ports;
    }

    /**
     * Definition fields that depend on the replica count.
     *
     * @return array<string, mixed>
     */
    protected function replicationDefinition(int $internalPort, int $baseRamMb, int $nodeRamMb, string $uri): array
    {
        $nodes = [];
        foreach ($this->ports() as $key => $port) {
            $nodes[] = $this->nodeDef($key, $key === 'primary' ? 'primary' : 'replica', $port, $internalPort);
        }

        return [
            'ram_mb' => $baseRamMb + $nodeRamMb * ($this->replicas + 1),
            'ram_node_mb' => $nodeRamMb,
            'containers' => $this->replicas + 1,
            'options' => [
                'replicas' => ['min' => self::MIN_REPLICAS, 'max' => self::MAX_REPLICAS, 'value' => $this->replicas],
                'version' => ['choices' => static::VERSIONS, 'value' => $this->version],
            ],
            'nodes' => $nodes,
            'links' => array_map(static fn (string $key): array => ['from' => 'primary', 'to' => $key, 'kind' => 'replicates'], $this->replicaKeys()),
            'connections' => array_map(
                static fn (string $key, int $port): array => ['node' => $key, 'uri' => sprintf($uri, $port)],
                array_keys($this->ports()),
                $this->ports(),
            ),
        ];
    }

    /** @return array{replicas: int, version: string} */
    public function options(): array
    {
        return ['replicas' => $this->replicas, 'version' => $this->version];
    }
}
