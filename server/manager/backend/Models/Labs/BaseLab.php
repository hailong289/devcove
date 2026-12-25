<?php

declare(strict_types=1);

namespace Manager\Models\Labs;

use Manager\Http\HttpException;

/** Shared naming, compose rendering and node lookup for lab drivers. */
abstract class BaseLab implements LabDriver
{
    public const PREFIX = 'lab-';

    abstract protected function id(): string;

    public function container(string $nodeKey): string
    {
        return self::PREFIX . $this->id() . '-' . $nodeKey;
    }

    /** @return array{key: string, role: string, container: string, host_port: int, internal_port: int} */
    public function node(string $nodeKey): array
    {
        foreach ($this->definition()['nodes'] as $node) {
            if ($node['key'] === $nodeKey) {
                return $node;
            }
        }
        throw new HttpException('labs.invalid_node', 422);
    }

    /** @return array{key: string, role: string, container: string, host_port: int, internal_port: int} */
    protected function nodeDef(string $key, string $role, int $hostPort, int $internalPort): array
    {
        return ['key' => $key, 'role' => $role, 'container' => $this->container($key), 'host_port' => $hostPort, 'internal_port' => $internalPort];
    }

    /**
     * @param list<array{key: string, image: string, port: int, internal_port: int, data_path: string, environment?: array<string, string>, command?: list<string>, entrypoint?: list<string>}> $services
     */
    protected function renderCompose(array $services): string
    {
        $profile = self::PREFIX . $this->id();
        $out = "# Managed by Devcove Labs (" . $this->id() . "). Delete the lab from the Labs page instead of editing.\nservices:\n";
        $volumes = '';
        foreach ($services as $s) {
            $name = $this->container($s['key']);
            $volume = $name . '-data';
            $out .= "  {$name}:\n"
                . "    image: {$s['image']}\n"
                . "    profiles: [\"{$profile}\"]\n"
                . "    container_name: {$name}\n"
                . "    restart: \"no\"\n"
                . "    logging:\n      driver: json-file\n      options:\n        max-size: \"10m\"\n        max-file: \"3\"\n";
            if (!empty($s['environment'])) {
                $out .= "    environment:\n";
                foreach ($s['environment'] as $k => $v) {
                    $out .= "      {$k}: " . json_encode($v, JSON_UNESCAPED_SLASHES) . "\n";
                }
            }
            foreach (['entrypoint', 'command'] as $field) {
                if (!empty($s[$field])) {
                    $out .= "    {$field}: " . json_encode($s[$field], JSON_UNESCAPED_SLASHES) . "\n";
                }
            }
            $out .= "    ports:\n      - \"{$s['port']}:{$s['internal_port']}\"\n"
                . "    volumes:\n      - {$volume}:{$s['data_path']}\n"
                . "    networks:\n      - app-network\n";
            $volumes .= "  {$volume}:\n    name: {$volume}\n";
        }

        return $out . "\nvolumes:\n" . $volumes;
    }

    /** @return array{ok: bool, key: string, params: array<string, mixed>} */
    protected function result(bool $ok, string $key, array $params = []): array
    {
        return ['ok' => $ok, 'key' => $key, 'params' => $params];
    }

    protected static function clampCount(mixed $value, int $default): int
    {
        $n = is_numeric($value) ? (int) $value : $default;

        return max(1, min(10000, $n));
    }

    protected function invalidAction(): HttpException
    {
        return new HttpException('labs.invalid_action', 422);
    }
}
