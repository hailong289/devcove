<?php

declare(strict_types=1);

namespace Manager\Models;

/**
 * Lightweight parser for compose/*.yml service blocks (no YAML extension required).
 */
final class ComposeFileParser
{
    /**
     * @return list<array{name: string, profile: ?string, container: ?string, image: ?string, has_build: bool, dockerfile: ?string}>
     */
    public static function services(string $content): array
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        if (!preg_match('/^services:\s*$\n(.*?)(?=^[a-zA-Z0-9][a-zA-Z0-9._-]*:\s*$|\z)/ms', $content, $section)) {
            return [];
        }

        $services = [];
        if (!preg_match_all(
            '/^  ([a-zA-Z0-9][a-zA-Z0-9._-]*):\s*$\n((?:    .*\n?)*)/m',
            $section[1],
            $matches,
            PREG_SET_ORDER,
        )) {
            return [];
        }

        foreach ($matches as $match) {
            $name = $match[1];
            $block = $match[2];
            if ($name === 'networks' || $name === 'volumes') {
                continue;
            }
            $services[] = [
                'name' => $name,
                'profile' => self::profileFromBlock($block),
                'container' => self::containerFromBlock($block),
                'image' => self::imageFromBlock($block),
                'has_build' => self::needsBuild($block),
                'dockerfile' => self::dockerfileFromBlock($block),
            ];
        }

        return $services;
    }

    private static function profileFromBlock(string $block): ?string
    {
        if (preg_match('/^\s{4}profiles:\s*\[\s*"([^"]+)"\s*\]/m', $block, $m)) {
            return $m[1];
        }
        if (preg_match('/^\s{4}profiles:\s*$\n\s{6}-\s*"?([^"\n]+)"?\s*$/m', $block, $m)) {
            return trim($m[1], " \t\"'");
        }

        return null;
    }

    private static function containerFromBlock(string $block): ?string
    {
        if (preg_match('/^\s{4}container_name:\s*([^\s#]+)/m', $block, $m)) {
            return trim($m[1], " \t\"'");
        }

        return null;
    }

    private static function imageFromBlock(string $block): ?string
    {
        if (preg_match('/^\s{4}image:\s*([^\s#]+)/m', $block, $m)) {
            $raw = trim($m[1], " \t\"'");

            return self::interpolateEnv($raw);
        }

        return null;
    }

    /** Resolves `${VAR:-default}` references against project `.env` (or environment). */
    public static function interpolateEnv(string $value, ?string $envPath = null): string
    {
        if (!str_contains($value, '${')) {
            return $value;
        }

        return (string) preg_replace_callback(
            '/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::-([^}]*))?\}/',
            static function (array $m) use ($envPath): string {
                $key = $m[1];
                $default = $m[2] ?? '';
                $fromFile = \Manager\Support\ComposeEnv::get($key, $envPath);
                if ($fromFile !== null && $fromFile !== '') {
                    return $fromFile;
                }
                $fromEnv = getenv($key);
                if (is_string($fromEnv) && $fromEnv !== '') {
                    return $fromEnv;
                }

                return $default;
            },
            $value,
        );
    }

    /** Dockerfile path relative to the compose project root, or null without build:. */
    private static function dockerfileFromBlock(string $block): ?string
    {
        if (preg_match('/^ {4}build:[ \t]*([^\s#]+)[ \t]*$/m', $block, $m)) {
            return rtrim(trim($m[1], "\"'"), '/') . '/Dockerfile';
        }
        if (!preg_match('/^ {4}build:[ \t]*\n((?: {6,}.*\n?)*)/m', $block, $m)) {
            return null;
        }
        $context = preg_match('/^ {6}context:[ \t]*([^\s#]+)/m', $m[1], $c) ? trim($c[1], "\"'") : '.';
        $file = preg_match('/^ {6}dockerfile:[ \t]*([^\s#]+)/m', $m[1], $d) ? trim($d[1], "\"'") : 'Dockerfile';

        return rtrim($context, '/') . '/' . $file;
    }

    /** True when the service must be built locally (build: without a pre-set image:). */
    private static function needsBuild(string $block): bool
    {
        $hasBuild = (bool) preg_match('/^\s{4}build:/m', $block);
        $hasImage = (bool) preg_match('/^\s{4}image:/m', $block);

        return $hasBuild && !$hasImage;
    }
}
