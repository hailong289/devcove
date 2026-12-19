<?php

declare(strict_types=1);

namespace Manager\Models;

use Manager\Http\HttpException;
use Manager\Support\AtomicFile;
use Manager\Support\Config;
use Manager\Support\DockerExec;
use Manager\Support\DockerLiveState;

/** Writes compose/Dockerfile/ini/source assets for a new PHP version (+ alpine/trixie). */
final class PhpVersionInstaller
{
    public function __construct(
        private readonly string $projectPath = '',
        private readonly ?PhpRuntime $runtime = null,
    ) {
    }

    private function root(): string
    {
        return rtrim($this->projectPath !== '' ? $this->projectPath : Config::projectPath(), '/');
    }

    public function install(string $version, string $variant = 'default'): array
    {
        $version = trim($version);
        $variant = PhpVersionId::normalizeVariant($variant);
        if (!PhpVersionId::isValidMinor($version)) {
            throw new HttpException('php_controller.invalid_version', 400);
        }

        $service = PhpVersionId::serviceFrom($version, $variant);
        if (PhpVersionId::isDefault($service)) {
            throw new HttpException('php_controller.invalid_action', 400);
        }
        // Allow resume when a previous attempt wrote compose files but failed
        // before updating docker-compose.yml (common on Windows CRLF checkouts).
        if (
            isset(PhpVersionCatalog::versions($this->root())[$service])
            && $this->hasComposeInclude($service)
        ) {
            throw new HttpException('php_controller.version_already_installed', 409);
        }

        $root = $this->root();
        $this->writeDockerfile($version, $variant);
        $this->writeCompose($service, $version, $variant);
        $this->ensureIni($service);
        $this->ensureSourceDir($service);
        $this->ensureSupervisorDir($service);
        $this->ensureLogsDir($service);
        $this->ensureComposeInclude($service);

        $runtime = $this->runtime ?? new PhpRuntime(null, null, null, $this->root());
        $requestId = $runtime->request($service, 'install-version');
        $labelVersion = match ($variant) {
            'alpine' => $version . ' alpine',
            'trixie' => $version . ' trixie',
            default => $version,
        };

        return [
            'service' => $service,
            'version' => $version,
            'variant' => $variant,
            'request_id' => $requestId,
            'message_key' => 'php_controller.version_install_requested',
            'message_parameters' => ['version' => $labelVersion],
            'php_controllers' => [
                'targets' => PhpRuntime::targets($root),
                'statuses' => $runtime->statuses(),
            ],
            'php_versions' => PhpVersionCatalog::forApi($root),
        ];
    }

    private function writeDockerfile(string $version, string $variant): void
    {
        $dir = $this->root() . '/docker_files/generated';
        $this->mkdir($dir);
        $path = $dir . '/' . PhpVersionId::dockerfileName($version, $variant);
        $tag = PhpVersionId::dockerTag($version, $variant);
        $isPhp86Plus = version_compare($version, '8.6', '>=');
        // Alpine uses apk; debian/default and trixie use apt.
        if ($variant === 'alpine' && $isPhp86Plus) {
            $content = <<<DOCKER
FROM public.ecr.aws/docker/library/php:{$tag}

COPY --from=public.ecr.aws/docker/library/composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=ghcr.io/php/pie:bin /pie /usr/local/bin/pie

RUN apk add --no-cache \\
        bash git curl unzip supervisor \\
        freetype libjpeg-turbo libpng libzip libxml2 oniguruma libpq \\
    && apk add --no-cache --virtual .php-build \\
        \$PHPIZE_DEPS \\
        libtool \\
        freetype-dev \\
        libjpeg-turbo-dev \\
        libpng-dev \\
        libzip-dev \\
        libxml2-dev \\
        oniguruma-dev \\
        linux-headers \\
        postgresql-dev \\
    && docker-php-ext-configure gd --with-freetype --with-jpeg \\
    && docker-php-ext-install -j"\$(nproc)" pdo_mysql pdo_pgsql pgsql mysqli gd zip sockets pcntl mbstring \\
    && pie install -n phpredis/phpredis:^6.4@RC \\
    && apk del .php-build \\
    && rm -rf /tmp/pear /root/.pie /root/.composer \\
    && docker-php-source delete

EXPOSE 9000

CMD ["php-fpm"]
DOCKER;
        } elseif ($variant === 'alpine') {
            $content = <<<DOCKER
FROM public.ecr.aws/docker/library/php:{$tag}

COPY --from=public.ecr.aws/docker/library/composer:2 /usr/bin/composer /usr/local/bin/composer

RUN apk add --no-cache \\
        bash git curl unzip supervisor \\
        freetype libjpeg-turbo libpng libzip libxml2 oniguruma libpq \\
    && apk add --no-cache --virtual .php-build \\
        \$PHPIZE_DEPS \\
        freetype-dev \\
        libjpeg-turbo-dev \\
        libpng-dev \\
        libzip-dev \\
        libxml2-dev \\
        oniguruma-dev \\
        linux-headers \\
        postgresql-dev \\
    && docker-php-ext-configure gd --with-freetype --with-jpeg \\
    && pecl install redis \\
    && docker-php-ext-enable redis \\
    && docker-php-ext-install pdo_mysql pdo_pgsql pgsql mysqli gd zip sockets pcntl \\
    && apk del .php-build \\
    && rm -rf /tmp/pear \\
    && docker-php-source delete

EXPOSE 9000

CMD ["php-fpm"]
DOCKER;
        } elseif ($isPhp86Plus) {
            $content = <<<DOCKER
FROM public.ecr.aws/docker/library/php:{$tag}

COPY --from=public.ecr.aws/docker/library/composer:2 /usr/bin/composer /usr/local/bin/composer
COPY --from=ghcr.io/php/pie:bin /pie /usr/local/bin/pie

RUN set -eux; \\
    apt-get update; \\
    apt-get install -y --no-install-recommends \\
        git unzip curl supervisor libtool \\
        libfreetype6-dev libjpeg-dev libpng-dev libzip-dev libxml2-dev libz-dev libpq-dev libonig-dev \\
        \$PHPIZE_DEPS; \\
    docker-php-ext-configure gd --with-freetype --with-jpeg; \\
    docker-php-ext-install -j"\$(nproc)" pdo_mysql pdo_pgsql pgsql mysqli gd zip sockets pcntl mbstring; \\
    pie install -n phpredis/phpredis:^6.4@RC; \\
    rm -rf /tmp/pear /root/.pie /root/.composer; \\
    ext_dir="\$(php -d display_errors=0 -r 'echo ini_get("extension_dir");')"; \\
    { for so in "\$ext_dir"/*.so; do ldd "\$so"; done; } \\
        | awk '/=> \\// { print \$3 }' \\
        | sort -u \\
        | while read -r lib; do readlink -f "\$lib"; done \\
        | sort -u \\
        | xargs -r dpkg-query --search \\
        | cut -d: -f1 \\
        | sort -u \\
        | xargs -r apt-mark manual; \\
    devpkgs=""; \\
    for pkg in \$PHPIZE_DEPS libtool libc6-dev libfreetype6-dev libfreetype-dev libjpeg-dev libjpeg62-turbo-dev libpng-dev libzip-dev libxml2-dev zlib1g-dev libpq-dev libonig-dev; do \\
        if dpkg-query -W -f='\${Status}' "\$pkg" 2>/dev/null | grep -q 'install ok installed'; then \\
            devpkgs="\$devpkgs \$pkg"; \\
        fi; \\
    done; \\
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false \$devpkgs; \\
    rm -rf /var/lib/apt/lists/*; \\
    missing=0; \\
    for so in "\$ext_dir"/*.so; do \\
        if ldd "\$so" | grep -q 'not found'; then \\
            ldd "\$so"; \\
            missing=1; \\
        fi; \\
    done; \\
    test "\$missing" -eq 0; \\
    docker-php-source delete

EXPOSE 9000

CMD ["php-fpm"]
DOCKER;
        } else {
            $content = <<<DOCKER
FROM public.ecr.aws/docker/library/php:{$tag}

COPY --from=public.ecr.aws/docker/library/composer:2 /usr/bin/composer /usr/local/bin/composer

RUN set -eux; \\
    apt-get update; \\
    apt-get install -y --no-install-recommends \\
        git unzip curl supervisor \\
        libfreetype6-dev libjpeg-dev libpng-dev libzip-dev libxml2-dev libz-dev libpq-dev \\
        \$PHPIZE_DEPS; \\
    docker-php-ext-configure gd --with-freetype --with-jpeg; \\
    pecl install redis; \\
    docker-php-ext-enable redis; \\
    docker-php-ext-install -j"\$(nproc)" pdo_mysql pdo_pgsql pgsql mysqli gd zip sockets pcntl; \\
    rm -rf /tmp/pear; \\
    ext_dir="\$(php -d display_errors=0 -r 'echo ini_get("extension_dir");')"; \\
    { for so in "\$ext_dir"/*.so; do ldd "\$so"; done; } \\
        | awk '/=> \\// { print \$3 }' \\
        | sort -u \\
        | while read -r lib; do readlink -f "\$lib"; done \\
        | sort -u \\
        | xargs -r dpkg-query --search \\
        | cut -d: -f1 \\
        | sort -u \\
        | xargs -r apt-mark manual; \\
    devpkgs=""; \\
    for pkg in \$PHPIZE_DEPS libc6-dev libfreetype6-dev libfreetype-dev libjpeg-dev libjpeg62-turbo-dev libpng-dev libzip-dev libxml2-dev zlib1g-dev libpq-dev; do \\
        if dpkg-query -W -f='\${Status}' "\$pkg" 2>/dev/null | grep -q 'install ok installed'; then \\
            devpkgs="\$devpkgs \$pkg"; \\
        fi; \\
    done; \\
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false \$devpkgs; \\
    rm -rf /var/lib/apt/lists/*; \\
    missing=0; \\
    for so in "\$ext_dir"/*.so; do \\
        if ldd "\$so" | grep -q 'not found'; then \\
            ldd "\$so"; \\
            missing=1; \\
        fi; \\
    done; \\
    test "\$missing" -eq 0; \\
    docker-php-source delete

EXPOSE 9000

CMD ["php-fpm"]
DOCKER;
        }
        $this->writeFile($path, $content);
    }

    private function writeCompose(string $service, string $version, string $variant): void
    {
        $container = PhpVersionId::container($service);
        $supervisorContainer = PhpVersionId::supervisorContainer($service);
        $source = PhpVersionId::sourceDirName($service);
        $iniRel = PhpVersionId::iniRelativePath($service);
        $supervisorDir = PhpVersionId::supervisorConfDir($service);
        $dockerfile = 'generated/' . PhpVersionId::dockerfileName($version, $variant);
        $image = 'devcove-local:' . $service;
        $suffix = PhpVersionId::pathSuffix($service);
        $supervisorName = 'supervisor-' . $version . $suffix;
        $logDir = 'logs/supervisor-' . $version . $suffix;

        $content = <<<YAML
services:
  {$service}:
    profiles: ["{$service}"]
    build:
      context: ./docker_files
      dockerfile: {$dockerfile}
    image: {$image}
    container_name: {$container}
    logging:
      driver: json-file
      options:
        max-size: "10m"
        max-file: "3"
    volumes:
      - \${SOURCE_DIR:-./server/{$source}}:/var/www/{$source}
      - ./scripts:/var/scripts
      - ./nginx/ssl:/var/nginx-ssl:ro
      - ./runtime/composer:/opt/composer:ro
      - ./scripts/composer/bin/composer:/usr/local/sbin/composer:ro
      - ./{$iniRel}:/usr/local/etc/php/php.ini
      - ./configs/php-fpm-dev.conf:/usr/local/etc/php-fpm.d/zzz-devcove.conf:ro
      - ./configs/supervisord.conf:/etc/supervisord.conf
    working_dir: /var/www/{$source}
    command: ["sh", "-c", "/var/scripts/docker/trust-local-certs.sh; exec php-fpm -R"]
    environment:
      COMPOSER_PHP_SERVICE: {$service}
    depends_on:
      dns:
        condition: service_started
        required: false
    dns:
      - \${APP_DNS_IP:-10.213.53.53}
    networks:
      - app-network

  {$supervisorName}:
    profiles: ["{$supervisorName}"]
    image: {$image}
    container_name: {$supervisorContainer}
    logging:
      driver: json-file
      options:
        max-size: "10m"
        max-file: "3"
    volumes:
      - \${SOURCE_DIR:-./server/{$source}}:/var/www/{$source}
      - ./scripts:/var/scripts
      - ./nginx/ssl:/var/nginx-ssl:ro
      - ./{$iniRel}:/usr/local/etc/php/php.ini
      - ./configs/supervisord.conf:/etc/supervisord.conf:ro
      - ./{$supervisorDir}:/etc/supervisor/conf.d:ro
      - ./{$logDir}:/var/log/supervisor
    working_dir: /var/www/{$source}
    command: ["/var/scripts/docker/supervisord.sh"]
    depends_on:
      dns:
        condition: service_started
        required: false
      mysql:
        condition: service_started
        required: false
      postgres:
        condition: service_started
        required: false
      redis:
        condition: service_started
        required: false
      rabbitmq:
        condition: service_started
        required: false
      kafka:
        condition: service_started
        required: false
      mailpit:
        condition: service_started
        required: false
      minio:
        condition: service_started
        required: false
    dns:
      - \${APP_DNS_IP:-10.213.53.53}
    networks:
      - app-network
YAML;
        $this->writeFile($this->root() . '/compose/' . $service . '.yml', $content);
    }

    private function ensureIni(string $service): void
    {
        $path = $this->root() . '/' . PhpVersionId::iniRelativePath($service);
        $this->mkdir(dirname($path));
        if (is_file($path)) {
            return;
        }
        $template = $this->root() . '/configs/php8.1/php.ini';
        if (is_file($template)) {
            $this->writeFile($path, (string) file_get_contents($template));

            return;
        }
        $this->writeFile($path, "memory_limit = 1024M\nupload_max_filesize = 500M\npost_max_size = 500M\n");
    }

    private function ensureSourceDir(string $service): void
    {
        $dir = $this->root() . '/server/' . PhpVersionId::sourceDirName($service);
        // An existing dir may be the user's own source (SOURCE_DIR mount): leave it untouched.
        if (is_dir($dir)) {
            return;
        }
        $this->mkdir($dir);
        $gitkeep = $dir . '/.gitkeep';
        if (!is_file($gitkeep)) {
            $this->writeFile($gitkeep, '');
        }
    }

    private function ensureSupervisorDir(string $service): void
    {
        $dir = $this->root() . '/' . PhpVersionId::supervisorConfDir($service);
        $this->mkdir($dir);
        $keep = $dir . '/.gitkeep';
        if (!is_file($keep)) {
            $this->writeFile($keep, '');
        }
    }

    private function ensureLogsDir(string $service): void
    {
        $this->mkdir($this->root() . '/logs/supervisor-' . PhpVersionId::minorFromService($service) . PhpVersionId::pathSuffix($service));
    }

    private function normalizeNewlines(string $content): string
    {
        return str_replace(["\r\n", "\r"], "\n", $content);
    }

    private function hasComposeInclude(string $service): bool
    {
        $path = $this->root() . '/docker-compose.yml';
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }
        $content = $this->normalizeNewlines((string) file_get_contents($path));

        return (bool) preg_match(
            '/^  - path: compose\/' . preg_quote($service, '/') . '\.yml\s*$/m',
            $content,
        );
    }

    /** True when this service was added from the catalog (generated Dockerfile). */
    public static function isRemovable(string $service, ?string $projectPath = null): bool
    {
        if (!PhpVersionId::isValidService($service)) {
            return false;
        }
        $root = rtrim($projectPath ?? Config::projectPath(), '/');
        $compose = $root . '/compose/' . $service . '.yml';
        if (!is_file($compose) || !is_readable($compose)) {
            return false;
        }
        $text = (string) file_get_contents($compose);

        return (bool) preg_match('/dockerfile:\s*generated\//', $text);
    }

    /** Remove a catalog-added version: containers, image, compose include, and generated files. */
    public function remove(string $service): void
    {
        if (!self::isRemovable($service, $this->root())) {
            throw new HttpException('php_controller.version_not_removable', 400);
        }
        $runtime = $this->runtime ?? new PhpRuntime(null, null, null, $this->root());
        if ($runtime->hasBlockingRequests($service)) {
            throw new HttpException('php_controller.busy', 409);
        }

        if (DockerLiveState::available()) {
            $phpContainer = PhpVersionId::container($service);
            $supervisorContainer = PhpVersionId::supervisorContainer($service);
            if (
                !DockerExec::removeNamedContainer($phpContainer)
                || !DockerExec::removeNamedContainer($supervisorContainer)
            ) {
                throw new HttpException('php_controller.version_remove_failed', 500);
            }
            DockerExec::removeImage('devcove-local:' . $service);
        }

        $this->removeComposeInclude($service);
        $compose = $this->root() . '/compose/' . $service . '.yml';
        $text = is_file($compose) ? (string) file_get_contents($compose) : '';
        if (preg_match('/dockerfile:\s*(generated\/[A-Za-z0-9._-]+)/', $text, $match) === 1) {
            $dockerfile = $this->root() . '/docker_files/' . $match[1];
            if (is_file($dockerfile)) {
                unlink($dockerfile);
            }
        }
        if (is_file($compose)) {
            unlink($compose);
        }
        $this->removeTree($this->root() . '/' . PhpVersionId::iniDirRelative($service));
        $this->removeTree($this->root() . '/' . PhpVersionId::supervisorConfDir($service));
        $this->removeTree($this->root() . '/' . PhpVersionId::supervisorLogRelative($service));
        $this->clearStatusFiles($service);
    }

    /** Patch docker-compose.yml include when compose/{service}.yml already exists. */
    public function repairComposeInclude(string $service): void
    {
        if (!PhpVersionId::isValidService($service) || PhpVersionId::isDefault($service)) {
            return;
        }
        if (!is_file($this->root() . '/compose/' . $service . '.yml')) {
            return;
        }
        $this->ensureComposeInclude($service);
    }

    private function ensureComposeInclude(string $service): void
    {
        $path = $this->root() . '/docker-compose.yml';
        if (!is_file($path) || !is_readable($path)) {
            throw new HttpException('php_controller.compose_unreadable', 500);
        }
        // Windows Git often checks out with CRLF; ^...$ line anchors fail on \r.
        // Allow trailing spaces; keep LF on write (matches .gitattributes).
        $content = $this->normalizeNewlines((string) file_get_contents($path));
        if ($this->hasComposeInclude($service)) {
            return;
        }
        $entry = "  - path: compose/{$service}.yml\n    project_directory: .\n";
        if (preg_match('/^  - path: compose\/redis\.yml\s*$/m', $content)) {
            $content = preg_replace(
                '/^  - path: compose\/redis\.yml\s*$/m',
                rtrim($entry) . "\n  - path: compose/redis.yml",
                $content,
                1,
            );
        } elseif (preg_match('/^  - path: compose\/php-[0-9.a-z-]+\.yml\s*$/m', $content)) {
            $content = preg_replace(
                '/(^  - path: compose\/php-[0-9.a-z-]+\.yml\s*$\n    project_directory: \.\s*\n)(?!(?:  - path: compose\/php-))/m',
                '$1' . $entry,
                $content,
                1,
            );
        } else {
            throw new HttpException('php_controller.compose_unreadable', 500);
        }
        if (!is_string($content) || $content === '') {
            throw new HttpException('php_controller.compose_write_failed', 500);
        }
        $this->writeFile($path, $content);
    }

    private function removeComposeInclude(string $service): void
    {
        $path = $this->root() . '/docker-compose.yml';
        if (!is_file($path) || !is_readable($path)) {
            throw new HttpException('php_controller.compose_unreadable', 500);
        }
        $content = $this->normalizeNewlines((string) file_get_contents($path));
        $pattern = '/^  - path: compose\/' . preg_quote($service, '/') . '\.yml\s*\n    project_directory: \.\s*\n/m';
        $next = preg_replace($pattern, '', $content, 1);
        if (!is_string($next) || $next === $content) {
            throw new HttpException('php_controller.version_remove_failed', 500);
        }
        $this->writeFile($path, $next);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $root = $this->root();
        $realRoot = realpath($root);
        $real = realpath($path);
        if ($realRoot === false || $real === false || !str_starts_with($real, $realRoot . DIRECTORY_SEPARATOR)) {
            return;
        }
        $items = scandir($real);
        if ($items === false) {
            return;
        }
        foreach ($items as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $real . DIRECTORY_SEPARATOR . $name;
            if (is_dir($child)) {
                $this->removeTree($child);
            } else {
                unlink($child);
            }
        }
        rmdir($real);
    }

    private function clearStatusFiles(string $service): void
    {
        $dir = rtrim(Config::phpControllerPath(), '/') . '/status';
        if (!is_dir($dir)) {
            return;
        }
        $names = scandir($dir);
        if ($names === false) {
            return;
        }
        $prefix = $service . '.';
        foreach ($names as $name) {
            if ($name !== $service . '.json' && !str_starts_with($name, $prefix)) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpException('php_controller.version_install_failed', 500);
        }
    }

    private function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);
        $this->mkdir($dir);
        if (!AtomicFile::write($path, $content)) {
            throw new HttpException('php_controller.version_install_failed', 500);
        }
    }
}
