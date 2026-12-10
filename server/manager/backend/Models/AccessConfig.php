<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\AtomicFile;
use Manager\Support\Config;
use Manager\Support\DockerLiveState;
use Manager\Support\JsonFile;

/**
 * access.json next to env.json: IPs blocked on every site (Nginx and Apache) and Apache's request
 * limit (mod_evasive keeps one setting per server). Per-site RATE_LIMIT/BLOCKED_IPS live in env.json.
 * Read by scripts/nginx/access.sh and scripts/apache/access.sh on each reload.
 */
final class AccessConfig
{
    public const MAX_IPS = 500;
    public const MAX_RATE = 10000;

    private readonly string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? Config::projectPath() . '/access.json';
    }

    /** @return array{blocked_ips: list<string>, apache_rate_limit: int} */
    public function load(): array
    {
        $data = is_file($this->path) ? (JsonFile::readObject($this->path) ?? []) : [];
        [$ips] = self::normalizeIps($data['blocked_ips'] ?? []);

        return [
            'blocked_ips' => $ips,
            'apache_rate_limit' => max(0, min(self::MAX_RATE, (int) ($data['apache_rate_limit'] ?? 0))),
        ];
    }

    /** @return array{blocked_ips: list<string>, apache_rate_limit: int} */
    public function save(mixed $blockedIps, mixed $apacheRate): array
    {
        [$ips, $invalid] = self::normalizeIps($blockedIps);
        if ($invalid !== []) {
            throw new HttpException('validation.blocked_ips', 422, [], ['ips' => implode(', ', array_slice($invalid, 0, 5))]);
        }
        if (count($ips) > self::MAX_IPS) {
            throw new HttpException('validation.blocked_ips_too_many', 422, [], ['max' => self::MAX_IPS]);
        }
        $rate = self::normalizeRate($apacheRate);
        if ($rate === null) {
            throw new HttpException('validation.rate_limit', 422, [], ['max' => self::MAX_RATE]);
        }
        $config = ['blocked_ips' => $ips, 'apache_rate_limit' => $rate];
        if (!AtomicFile::write($this->path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n")) {
            throw new HttpException('access.write_failed', 500);
        }
        (new NginxReload())->request();
        if (DockerLiveState::stateFor('apache_container') === 'running') {
            (new ApacheConfig())->requestReload();
        }

        return $config;
    }

    /**
     * IPv4/IPv6 addresses or CIDR ranges, from a list or one-per-line text. They are written verbatim
     * into Nginx/Apache config, so only filter_var-valid values pass.
     *
     * @return array{0: list<string>, 1: list<string>} valid (deduplicated), invalid
     */
    public static function normalizeIps(mixed $input): array
    {
        $items = is_array($input) ? $input : preg_split('/[\s,]+/', (string) $input);
        $valid = [];
        $invalid = [];
        foreach ($items ?: [] as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            [$ip, $prefix] = array_pad(explode('/', $item, 2), 2, null);
            $v4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $v6 = !$v4 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            $prefixOk = $prefix === null
                || (ctype_digit($prefix) && (int) $prefix <= ($v4 ? 32 : 128));
            if (($v4 || $v6) && $prefixOk) {
                $valid[strtolower($item)] = true;
            } else {
                $invalid[] = $item;
            }
        }

        return [array_keys($valid), $invalid];
    }

    /** @return int|null 0 = off; null when not a whole number in range */
    public static function normalizeRate(mixed $input): ?int
    {
        if ($input === null || $input === '') {
            return 0;
        }
        if (!is_numeric($input) || (int) $input != $input || (int) $input < 0 || (int) $input > self::MAX_RATE) {
            return null;
        }

        return (int) $input;
    }
}
