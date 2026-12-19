<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\AtomicFile;
use Manager\Support\Config;

/**
 * Manages build-persisted PHP extensions inside a strictly delimited block of a PHP
 * service's Dockerfile, preserving all user customizations outside the markers.
 */
final class PhpExtensionBuildConfig
{
    public const MARKER_START = '# >>> devcove:managed-extensions:start';

    public const MARKER_END = '# <<< devcove:managed-extensions:end';

    /** @var array<string, array{type: 'builtin'|'pecl', apt?: list<string>, apk?: list<string>, pecl?: string, pecl_php74?: string, pie?: string}> */
    private const RECIPES = [
        'redis' => ['type' => 'pecl', 'pecl' => 'redis', 'pie' => 'phpredis/phpredis:^6.4@RC'],
        'mongodb' => ['type' => 'pecl', 'pecl' => 'mongodb', 'pie' => 'mongodb/mongodb-extension'],
        'xdebug' => ['type' => 'pecl', 'pecl' => 'xdebug', 'pecl_php74' => 'xdebug-3.1.6', 'pie' => 'xdebug/xdebug'],
        'imagick' => ['type' => 'pecl', 'pecl' => 'imagick', 'pie' => 'imagick/imagick', 'apt' => ['libmagickwand-dev'], 'apk' => ['imagemagick-dev', 'imagemagick']],
        'bcmath' => ['type' => 'builtin'],
        'exif' => ['type' => 'builtin'],
        'opcache' => ['type' => 'builtin'],
        'pdo_pgsql' => ['type' => 'builtin', 'apt' => ['libpq-dev'], 'apk' => ['postgresql-dev']],
        'pgsql' => ['type' => 'builtin', 'apt' => ['libpq-dev'], 'apk' => ['postgresql-dev']],
        'intl' => ['type' => 'builtin', 'apt' => ['libicu-dev'], 'apk' => ['icu-dev', 'icu-libs']],
        'soap' => ['type' => 'builtin', 'apt' => ['libxml2-dev'], 'apk' => ['libxml2-dev']],
        'gmp' => ['type' => 'builtin', 'apt' => ['libgmp-dev'], 'apk' => ['gmp-dev']],
        'sockets' => ['type' => 'builtin'],
        'pcntl' => ['type' => 'builtin'],
        'gd' => ['type' => 'builtin', 'apt' => ['libfreetype6-dev', 'libjpeg62-turbo-dev', 'libpng-dev'], 'apk' => ['freetype-dev', 'libjpeg-turbo-dev', 'libpng-dev']],
        'zip' => ['type' => 'builtin', 'apt' => ['libzip-dev'], 'apk' => ['libzip-dev']],
        'pdo_mysql' => ['type' => 'builtin'],
        'mysqli' => ['type' => 'builtin'],
        'apcu' => ['type' => 'pecl', 'pecl' => 'apcu', 'pie' => 'apcu/apcu'],
        'igbinary' => ['type' => 'pecl', 'pecl' => 'igbinary', 'pie' => 'igbinary/igbinary'],
        'yaml' => ['type' => 'pecl', 'pecl' => 'yaml', 'pie' => 'pecl/yaml', 'apt' => ['libyaml-dev'], 'apk' => ['yaml-dev']],
    ];

    private readonly string $projectPath;

    public function __construct(?string $projectPath = null)
    {
        $this->projectPath = rtrim($projectPath ?? Config::projectPath(), '/');
    }

    /**
     * Resolve the Dockerfile relative & absolute paths for a PHP service from compose/<service>.yml.
     *
     * @return array{relative_path: string, absolute_path: string}|null
     */
    public function dockerfileFor(string $service): ?array
    {
        if (!PhpVersionId::isValidService($service)) {
            return null;
        }
        $composeFile = $this->projectPath . '/compose/' . $service . '.yml';
        if (!is_readable($composeFile)) {
            return null;
        }
        $parsed = ComposeFileParser::services((string) file_get_contents($composeFile));
        foreach ($parsed as $entry) {
            if (($entry['name'] ?? '') !== $service) {
                continue;
            }
            $dockerfile = $entry['dockerfile'] ?? null;
            if (!is_string($dockerfile) || $dockerfile === '') {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', $dockerfile), '/');
            if (str_contains($rel, '..')) {
                return null;
            }
            $abs = $this->projectPath . '/' . $rel;
            if (is_file($abs) && is_readable($abs)) {
                return ['relative_path' => $rel, 'absolute_path' => $abs];
            }
        }

        return null;
    }

    /**
     * Detect whether a Dockerfile builds on Alpine or Debian/Trixie.
     */
    public static function detectVariant(string $dockerfileContent, string $service): string
    {
        if (preg_match('/^\s*FROM\s+[^\r\n]*alpine/im', $dockerfileContent) === 1 || str_contains($service, 'alpine')) {
            return 'alpine';
        }

        return 'debian';
    }

    /**
     * Parse PHP major.minor float (e.g. "php-8.3" -> "8.3", "php-8.5.7-alpine" -> "8.5").
     */
    public static function majorMinor(string $service): string
    {
        if (preg_match('/^php-(\d+\.\d+)/', $service, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    /**
     * Validate extension compatibility against PHP version and image variant.
     *
     * @return string|null null when compatible, else a human-readable incompatibility reason
     */
    public static function incompatibilityReason(string $service, string $extension, string $variant): ?string
    {
        $ext = strtolower(trim($extension));
        if (!PhpExtensionCatalog::isValidName($ext)) {
            return 'Invalid extension name.';
        }

        $mm = self::majorMinor($service);

        if (in_array($ext, ['mysql', 'ereg', 'mcrypt'], true)) {
            return sprintf('Extension "%s" was removed in modern PHP versions and is not supported on %s.', $ext, $service);
        }

        if ($ext === 'opcache' && $mm !== '' && version_compare($mm, '8.5', '>=')) {
            return 'OPcache is built into PHP 8.5+ core and does not need to be installed separately.';
        }

        if ($ext === 'swoole' && $mm !== '' && version_compare($mm, '8.0', '<')) {
            return 'Current Swoole PECL releases require PHP 8.0 or newer.';
        }

        if ($ext === 'mongodb' && $mm !== '' && version_compare($mm, '8.0', '<')) {
            return 'Current MongoDB PECL releases require PHP 8.0 or newer.';
        }

        if ($ext === 'imagick' && $mm !== '' && version_compare($mm, '8.5', '>=')) {
            return 'PECL imagick does not yet ship stable releases for PHP 8.5+.';
        }

        if (!isset(self::RECIPES[$ext])) {
            return sprintf('Extension "%s" is not in the verified build catalog for %s (%s).', $ext, $service, $variant);
        }

        return null;
    }

    /**
     * Extract currently persisted build extensions from the managed Dockerfile block.
     *
     * @return list<string>
     */
    public static function parseManagedExtensions(string $dockerfileContent): array
    {
        $pattern = '/' . preg_quote(self::MARKER_START, '/') . '([\s\S]*?)' . preg_quote(self::MARKER_END, '/') . '/';
        if (preg_match($pattern, $dockerfileContent, $m) !== 1) {
            return [];
        }
        if (preg_match('/^\s*#\s*extensions:\s*([a-z0-9_,\s]+)$/mi', $m[1], $listMatch) !== 1) {
            return [];
        }
        $out = [];
        foreach (preg_split('/[\s,]+/', trim($listMatch[1])) ?: [] as $name) {
            $name = strtolower(trim($name));
            if ($name !== '' && PhpExtensionCatalog::isValidName($name) && !in_array($name, $out, true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * Read current build extension state for a PHP service.
     *
     * @param list<string> $loadedModules
     * @return array<string, mixed>
     */
    public function stateFor(string $service, array $loadedModules = []): array
    {
        $info = $this->dockerfileFor($service);
        if ($info === null) {
            return [
                'available' => false,
                'dockerfile' => null,
                'variant' => str_contains($service, 'alpine') ? 'alpine' : 'debian',
                'extensions' => [],
                'catalog' => [],
            ];
        }

        $content = (string) file_get_contents($info['absolute_path']);
        $variant = self::detectVariant($content, $service);
        $configured = self::parseManagedExtensions($content);
        $baseline = PhpExtensionCatalog::imageBaseline($service, $this->projectPath);

        $loadedSet = [];
        foreach ($loadedModules as $mod) {
            if (is_string($mod) && $mod !== '') {
                $loadedSet[PhpExtensionCatalog::normalizeModuleName($mod)] = true;
            }
        }

        $catalog = [];
        foreach (array_keys(self::RECIPES) as $name) {
            $incompat = self::incompatibilityReason($service, $name, $variant);
            $catalog[] = [
                'name' => $name,
                'type' => self::RECIPES[$name]['type'],
                'in_baseline' => in_array($name, $baseline, true),
                'in_build_config' => in_array($name, $configured, true),
                'in_container' => isset($loadedSet[$name]),
                'compatible' => $incompat === null,
                'incompatibility_reason' => $incompat,
            ];
        }

        return [
            'available' => true,
            'dockerfile' => $info['relative_path'],
            'variant' => $variant,
            'extensions' => $configured,
            'catalog' => $catalog,
        ];
    }

    /**
     * Generate a non-destructive Dockerfile preview without writing to disk.
     *
     * @param list<string> $desiredExtensions
     * @return array<string, mixed>
     */
    public function preview(string $service, array $desiredExtensions): array
    {
        $info = $this->dockerfileFor($service);
        if ($info === null) {
            throw new HttpException('php_controller.dockerfile_missing', 404);
        }

        $before = (string) file_get_contents($info['absolute_path']);
        $variant = self::detectVariant($before, $service);

        $normalized = [];
        $errors = [];
        foreach ($desiredExtensions as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $name = strtolower(trim($raw));
            if ($name === '' || in_array($name, $normalized, true)) {
                continue;
            }
            $reason = self::incompatibilityReason($service, $name, $variant);
            if ($reason !== null) {
                $errors[$name] = $reason;
                continue;
            }
            $normalized[] = $name;
        }
        sort($normalized);

        $after = $errors === []
            ? self::applyManagedBlock($before, $normalized, $service, $variant)
            : $before;

        return [
            'service' => $service,
            'dockerfile' => $info['relative_path'],
            'variant' => $variant,
            'extensions' => $normalized,
            'valid' => $errors === [],
            'errors' => $errors,
            'changed' => $before !== $after,
            'before_content' => $before,
            'after_content' => $after,
        ];
    }

    /**
     * Validate and save build-persisted extensions into the managed Dockerfile block.
     * Does NOT rebuild or restart the container automatically.
     *
     * @param list<string> $desiredExtensions
     * @return array<string, mixed>
     */
    public function save(string $service, array $desiredExtensions): array
    {
        $plan = $this->preview($service, $desiredExtensions);
        if (!$plan['valid']) {
            $firstError = (string) reset($plan['errors']);
            throw new HttpException(
                'php_controller.build_ext_incompatible',
                422,
                $plan['errors'],
                ['detail' => $firstError],
            );
        }

        $info = $this->dockerfileFor($service);
        if ($info === null) {
            throw new HttpException('php_controller.dockerfile_missing', 404);
        }

        if ($plan['changed']) {
            if (!AtomicFile::write($info['absolute_path'], (string) $plan['after_content'])) {
                throw new HttpException('php_controller.dockerfile_write_failed', 500);
            }
        }

        return $plan;
    }

    /**
     * Pure transform: replace or insert the managed extension block without touching user lines.
     *
     * @param list<string> $extensions
     */
    public static function applyManagedBlock(
        string $dockerfileContent,
        array $extensions,
        string $service,
        string $variant,
    ): string {
        $eol = str_contains($dockerfileContent, "\r\n") ? "\r\n" : "\n";
        $normalized = str_replace("\r\n", "\n", $dockerfileContent);

        // Strip any previous managed block cleanly.
        $pattern = '/\n?' . preg_quote(self::MARKER_START, '/') . '[\s\S]*?' . preg_quote(self::MARKER_END, '/') . '\n?/';
        $cleaned = (string) preg_replace($pattern, "\n", $normalized);
        $cleaned = preg_replace("/\n{3,}/", "\n\n", $cleaned) ?? $cleaned;

        if ($extensions === []) {
            $result = rtrim($cleaned, "\n") . "\n";

            return $eol === "\r\n" ? str_replace("\n", "\r\n", $result) : $result;
        }

        $block = self::renderManagedBlock($extensions, $service, $variant);

        // Insert right before EXPOSE or CMD so user base layers stay intact above it.
        if (preg_match('/^(EXPOSE|CMD|ENTRYPOINT)\b/m', $cleaned, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pos = (int) $m[0][1];
            $head = rtrim(substr($cleaned, 0, $pos), "\n");
            $tail = ltrim(substr($cleaned, $pos), "\n");
            $result = $head . "\n\n" . $block . "\n\n" . $tail;
        } else {
            $result = rtrim($cleaned, "\n") . "\n\n" . $block . "\n";
        }

        $result = rtrim($result, "\n") . "\n";

        return $eol === "\r\n" ? str_replace("\n", "\r\n", $result) : $result;
    }

    /**
     * @param list<string> $extensions
     */
    private static function renderManagedBlock(array $extensions, string $service, string $variant): string
    {
        $mm = self::majorMinor($service);
        $isPhp74 = $mm !== '' && version_compare($mm, '8.0', '<');
        $isPhp86Plus = $mm !== '' && version_compare($mm, '8.6', '>=');
        $pkgs = [];
        $pecls = [];
        $builtins = [];

        foreach ($extensions as $ext) {
            $recipe = self::RECIPES[$ext] ?? null;
            if ($recipe === null) {
                continue;
            }
            $pkgKey = $variant === 'alpine' ? 'apk' : 'apt';
            foreach ($recipe[$pkgKey] ?? [] as $pkg) {
                if (!in_array($pkg, $pkgs, true)) {
                    $pkgs[] = $pkg;
                }
            }
            if ($recipe['type'] === 'pecl') {
                $peclSpec = ($isPhp74 && isset($recipe['pecl_php74']))
                    ? $recipe['pecl_php74']
                    : ($recipe['pecl'] ?? $ext);
                $pieSpec = $recipe['pie'] ?? ('pecl/' . $ext);
                $pecls[] = ['name' => $ext, 'spec' => $peclSpec, 'pie' => $pieSpec];
            } else {
                $builtins[] = $ext;
            }
        }

        $commands = [];
        if ($variant === 'alpine') {
            if ($pkgs !== []) {
                $commands[] = 'apk add --no-cache ' . implode(' ', $pkgs);
            }
            if ($pecls !== []) {
                $buildTools = $isPhp86Plus ? '$PHPIZE_DEPS libtool' : '$PHPIZE_DEPS';
                $commands[] = 'apk add --no-cache --virtual .devcove-ext-build ' . $buildTools;
            }
        } else {
            $aptPkgs = $pkgs;
            if ($pecls !== [] && !in_array('$PHPIZE_DEPS', $aptPkgs, true)) {
                $aptPkgs[] = '$PHPIZE_DEPS';
            }
            if ($pecls !== [] && $isPhp86Plus && !in_array('libtool', $aptPkgs, true)) {
                $aptPkgs[] = 'libtool';
            }
            if ($aptPkgs !== []) {
                $commands[] = 'apt-get update && apt-get install -y --no-install-recommends ' . implode(' ', $aptPkgs);
            }
        }

        foreach ($pecls as $pecl) {
            $name = $pecl['name'];
            if ($isPhp86Plus) {
                $commands[] = sprintf(
                    '(php -m | grep -iq "^%s$" || pie install -n %s)',
                    $name,
                    $pecl['pie'],
                );
            } else {
                $commands[] = sprintf(
                    '(php -m | grep -iq "^%s$" || (pecl install -f %s && docker-php-ext-enable %s))',
                    $name,
                    $pecl['spec'],
                    $name,
                );
            }
        }

        if ($builtins !== []) {
            $commands[] = 'docker-php-ext-install -j"$(nproc)" ' . implode(' ', $builtins);
        }

        if ($variant === 'alpine' && $pecls !== []) {
            $commands[] = 'apk del .devcove-ext-build';
        } elseif ($variant !== 'alpine' && ($pkgs !== [] || $pecls !== [])) {
            $commands[] = 'rm -rf /var/lib/apt/lists/*';
        }
        $commands[] = $isPhp86Plus ? 'rm -rf /tmp/pear /root/.pie /root/.composer' : 'rm -rf /tmp/pear';

        $runLine = "RUN " . implode(" \\\n    && ", $commands);

        return implode("\n", [
            self::MARKER_START,
            '# extensions: ' . implode(', ', $extensions),
            $runLine,
            self::MARKER_END,
        ]);
    }
}
