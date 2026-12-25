<?php

declare(strict_types=1);

namespace Manager\Models\Labs;

/**
 * One guided database lab (fixed cluster + steps).
 *
 * $exec: callable(string $container, list<string> $cmd): array{stdout: string, stderr: string, exit_code: int}
 * $liveStates: container name => running|exited|null
 */
interface LabDriver
{
    /**
     * @return array{id: string, version: int, difficulty: string, ram_mb: int, containers: int, nodes: list<array{key: string, role: string, container: string, host_port: int, internal_port: int}>, links: list<array{from: string, to: string, kind: string}>, steps: list<array{key: string, actions: list<string>}>, free_actions: list<string>, connections: list<array{node: string, uri: string}>}
     */
    public function definition(): array;

    public function composeYaml(): string;

    /** The one image every node runs; deleting the lab removes it. */
    public function image(): string;

    /**
     * The same cluster set up by hand on real servers, with <PLACEHOLDER> hosts and passwords.
     * Titles and explanations live in i18n under labs.<family>.recipe.<key>.
     *
     * @return list<array{key: string, node: string, blocks: list<array{lang: string, file?: string, code: string}>}>
     */
    public function recipe(): array;

    /** True once the cluster is wired up (idempotent). */
    public function setup(callable $exec): bool;

    /**
     * @param array<string, ?string> $liveStates
     * @return array{healthy: bool, nodes: list<array{key: string, state: string, metrics: array<string, int|float|string|bool|null>}>}
     */
    public function topology(callable $exec, array $liveStates): array;

    /** @return array{ok: bool, key: string, params: array<string, mixed>} */
    public function runAction(string $action, array $params, callable $exec): array;

    public function completesStep(int $stepIndex, string $action, array $result, array $topology): bool;
}
