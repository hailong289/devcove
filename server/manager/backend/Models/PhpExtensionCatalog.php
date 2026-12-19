<?php

declare(strict_types=1);

namespace Manager\Models;

final class PhpExtensionCatalog
{
    public const NAMES = [
        'redis', 'imagick', 'mongodb', 'xdebug',
        'bcmath', 'intl', 'opcache', 'soap', 'exif', 'gmp',
        'pdo_pgsql', 'pgsql',
    ];

    /** Common always-on modules — hide from the manage table as "custom". */
    private const SKIP_DISPLAY = [
        'core', 'standard', 'spl', 'reflection', 'date', 'pcre', 'hash', 'json',
        'openssl', 'libxml', 'zlib', 'tokenizer', 'filter', 'session', 'posix',
        'phar', 'ctype', 'iconv', 'pdo', 'xml', 'xmlreader', 'xmlwriter',
        'simplexml', 'dom', 'fileinfo', 'mbstring', 'mysqlnd', 'sodium',
        'sqlite3', 'pdo_sqlite', 'curl', 'readline', 'random', 'ffi',
        'lexbor', 'uri',
    ];

    public static function isCurated(string $name): bool
    {
        return in_array($name, self::NAMES, true);
    }

    public static function isValidName(string $name): bool
    {
        return (bool) preg_match('/^[a-z][a-z0-9_]*$/', $name);
    }

    /** php -m prints "Zend OPcache"; the catalog and UI use "opcache". */
    public static function normalizeModuleName(string $name): string
    {
        $name = strtolower(trim($name));
        if ($name === 'zend opcache' || $name === 'zend_opcache') {
            return 'opcache';
        }

        return $name;
    }

    public static function isSkippedBuiltin(string $name): bool
    {
        return in_array(strtolower($name), self::SKIP_DISPLAY, true);
    }

    public static function unsupportedOn(string $service, string $name): bool
    {
        return false;
    }

    /**
     * Extensions compiled into the image. These stay out of the replay manifest.
     *
     * @return list<string>
     */
    public static function imageBaseline(string $service, ?string $projectPath = null): array
    {
        $names = ['pdo_mysql', 'mysqli', 'gd', 'zip', 'opcache'];
        if (!str_starts_with($service, 'php-7.')) {
            array_push($names, 'redis', 'sockets', 'pcntl');
        }
        if (PhpVersionInstaller::isRemovable($service, $projectPath)) {
            $names[] = 'pdo_pgsql';
            $names[] = 'pgsql';
        }

        return $names;
    }

    /**
     * Extra names (custom pecl / non-curated) to show alongside curated.
     *
     * @param list<string> $extraNames
     * @param list<string> $modules names from php -m
     * @return list<array{name:string,status:string}>
     */
    public static function entries(string $service, array $modules, string $iniContent, array $extraNames = []): array
    {
        $loaded = [];
        foreach ($modules as $m) {
            if (!is_string($m) || $m === '') {
                continue;
            }
            $loaded[self::normalizeModuleName($m)] = true;
        }
        $names = self::NAMES;
        $forced = [];
        foreach ($extraNames as $extra) {
            $extra = strtolower(trim($extra));
            if ($extra === '' || !self::isValidName($extra)) {
                continue;
            }
            $forced[$extra] = true;
            if (self::isCurated($extra) || in_array($extra, $names, true)) {
                continue;
            }
            $names[] = $extra;
        }
        foreach (array_keys($loaded) as $mod) {
            if (!self::isValidName($mod) || self::isCurated($mod) || self::isSkippedBuiltin($mod)) {
                continue;
            }
            if (!in_array($mod, $names, true)) {
                $names[] = $mod;
            }
        }

        $editor = new PhpIniEditor();
        $out = [];
        foreach ($names as $name) {
            if (self::unsupportedOn($service, $name)) {
                $out[] = ['name' => $name, 'status' => 'unsupported_on_version'];
                continue;
            }
            // 'ini' is the extension= line in the mounted php.ini; only those can be switched on/off there.
            $line = $editor->extensionLineStatus($iniContent, $name);
            if (isset($loaded[strtolower($name)])) {
                $out[] = ['name' => $name, 'status' => 'loaded', 'ini' => $line];
                continue;
            }
            if ($line === 'commented') {
                $out[] = ['name' => $name, 'status' => 'disabled_in_ini', 'ini' => $line];
            } elseif ($line === 'active') {
                // Enabled in php.ini but not loaded yet (needs install and/or FPM restart).
                $out[] = ['name' => $name, 'status' => 'enabled_in_ini', 'ini' => $line];
            } elseif (self::isCurated($name) || isset($forced[$name])) {
                $out[] = ['name' => $name, 'status' => 'available_to_install'];
            }
            // Other absent names are omitted (only shown once loaded / in ini).
        }

        return $out;
    }
}
