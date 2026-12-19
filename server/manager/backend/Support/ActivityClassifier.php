<?php

declare(strict_types=1);

namespace Manager\Support;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\ComposeFileRuntime;

/**
 * Maps Manager state-changing HTTP requests + responses into structured ActivityLog entries.
 * Never reads or logs raw request payloads containing secrets (passwords, .env contents, SSL private keys).
 */
final class ActivityClassifier
{
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private const ASYNC_CONTAINER_ACTIONS = ['create', 'recreate', 'pull-recreate'];

    /**
     * @return array<string, mixed>|null null when this request should not be recorded
     */
    public static function classify(Request $request, Response $response): ?array
    {
        $method = $request->method();
        if (!in_array($method, self::WRITE_METHODS, true)) {
            return null;
        }

        $path = $request->path();
        if (self::isExcluded($path)) {
            return null;
        }

        $httpStatus = $response->status();
        $data = $response->data();
        $failed = $httpStatus >= 400;

        $meta = self::matchRoute($method, $path, $request, $data);
        if ($meta === null) {
            return null;
        }

        $responseReqId = is_string($data['request_id'] ?? null) ? trim($data['request_id']) : '';
        $isAsync = !$failed && !empty($meta['async']) && $responseReqId !== '';

        $status = $failed ? 'failed' : ($isAsync ? 'running' : 'success');
        $requestId = $responseReqId !== '' ? $responseReqId : bin2hex(random_bytes(8));

        if ($failed) {
            $error = is_array($data['error'] ?? null) ? $data['error'] : [];
            $messageKey = is_string($error['key'] ?? null) ? $error['key'] : 'error.internal';
            $messageParams = is_array($error['parameters'] ?? null) ? $error['parameters'] : [];
        } else {
            $messageKey = is_string($data['message_key'] ?? null) ? $data['message_key'] : '';
            $messageParams = is_array($data['message_parameters'] ?? null) ? $data['message_parameters'] : [];
        }

        return [
            'category' => $meta['category'],
            'action' => $meta['action'],
            'target' => $meta['target'],
            'status' => $status,
            'request_id' => $requestId,
            'method' => $method,
            'path' => $path,
            'http_status' => $httpStatus,
            'message_key' => $messageKey,
            'message_parameters' => $messageParams,
            'action_log_ref' => $meta['action_log_ref'] ?? null,
        ];
    }

    private static function isExcluded(string $path): bool
    {
        return str_starts_with($path, '/terminal/')
            || str_starts_with($path, '/data-tools/')
            || str_starts_with($path, '/activity-logs')
            || $path === '/dns/test'
            || $path === '/docker-connection/test'
            || str_ends_with($path, '/build-extensions/preview')
            || $path === '/project-wizard/plan'
            || preg_match('#^/php-controllers/[^/]+/(?:run|scratch(?:/.*)?)$#', $path) === 1;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{category: string, action: string, target: string, async?: bool, action_log_ref?: ?array<string, string>}|null
     */
    private static function matchRoute(string $method, string $path, Request $request, array $data): ?array
    {
        // PHP build-persisted extensions
        if ($method === 'PUT' && preg_match('#^/php-controllers/(?P<service>php-[^/]+)/build-extensions$#', $path, $m) === 1) {
            return [
                'category' => 'extension',
                'action' => 'extension.build_config.save',
                'target' => $m['service'],
            ];
        }

        // PHP extensions
        if (preg_match('#^/php-controllers/(?P<service>php-[^/]+)/extensions/(?P<name>[a-z0-9_]+)/(?P<op>install|uninstall|enable|disable)$#', $path, $m) === 1) {
            $op = $m['op'];
            $isExec = in_array($op, ['install', 'uninstall'], true);

            return [
                'category' => 'extension',
                'action' => 'extension.' . $op,
                'target' => $m['service'] . ':' . $m['name'],
                'async' => $isExec,
                'action_log_ref' => $isExec
                    ? [
                        'kind' => 'php',
                        'key' => $m['service'],
                        'slot' => $op === 'uninstall' ? 'extension_uninstall_log' : 'extension_install_log',
                    ]
                    : null,
            ];
        }

        // PHP version install / remove
        if ($method === 'POST' && $path === '/php-controllers/install-version') {
            $service = is_string($data['service'] ?? null) ? $data['service'] : '';
            $version = is_string($request->input('version')) ? (string) $request->input('version') : '';
            $target = $service !== '' ? $service : ($version !== '' ? 'php-' . $version : 'php');

            return [
                'category' => 'background',
                'action' => 'php.version.install',
                'target' => $target,
                'async' => true,
                'action_log_ref' => $service !== '' ? ['kind' => 'php', 'key' => $service] : null,
            ];
        }
        if ($method === 'DELETE' && preg_match('#^/php-controllers/(?P<service>php-[^/]+)/version$#', $path, $m) === 1) {
            return [
                'category' => 'container',
                'action' => 'php.version.remove',
                'target' => $m['service'],
            ];
        }

        // PHP ini & Xdebug
        if ($method === 'PUT' && preg_match('#^/php-controllers/(?P<service>php-[^/]+)/(?P<cfg>ini|xdebug)$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'php.' . $m['cfg'] . '.save',
                'target' => $m['service'],
            ];
        }

        // Composer
        if ($method === 'POST' && $path === '/php-controllers/composer/versions') {
            $ver = is_string($request->input('version')) ? (string) $request->input('version') : 'composer';

            return [
                'category' => 'background',
                'action' => 'composer.download',
                'target' => $ver,
            ];
        }
        if ($method === 'DELETE' && preg_match('#^/php-controllers/composer/versions/(?P<ver>[^/]+)$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'composer.remove',
                'target' => $m['ver'],
            ];
        }
        if ($method === 'PUT' && $path === '/php-controllers/composer/assign') {
            $svc = is_string($request->input('service')) ? (string) $request->input('service') : 'composer';

            return [
                'category' => 'config',
                'action' => 'composer.assign',
                'target' => $svc,
            ];
        }

        // PHP container actions
        if ($method === 'POST' && preg_match('#^/php-controllers/(?P<service>php-[^/]+)/(?P<action>start|stop|restart|create|recreate|delete|delete-image)$#', $path, $m) === 1) {
            $async = in_array($m['action'], self::ASYNC_CONTAINER_ACTIONS, true);

            return [
                'category' => $async ? 'background' : 'container',
                'action' => 'container.' . $m['action'],
                'target' => $m['service'],
                'async' => $async,
                'action_log_ref' => ['kind' => 'php', 'key' => $m['service']],
            ];
        }

        // Custom compose files
        if ($path === '/infra-services/compose-files' && $method === 'POST') {
            $name = is_string($request->input('name')) ? (string) $request->input('name') : 'compose.yml';

            return [
                'category' => 'config',
                'action' => 'compose.create',
                'target' => $name,
            ];
        }
        if (preg_match('#^/infra-services/compose-files/(?P<name>[^/]+)$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => $method === 'DELETE' ? 'compose.delete' : 'compose.save',
                'target' => $m['name'],
            ];
        }
        if ($method === 'POST' && preg_match('#^/infra-services/compose-files/(?P<name>[^/]+)/(?P<action>create|start|stop|restart|recreate|delete|delete-image)$#', $path, $m) === 1) {
            $async = in_array($m['action'], self::ASYNC_CONTAINER_ACTIONS, true);

            return [
                'category' => $async ? 'background' : 'container',
                'action' => 'container.' . $m['action'],
                'target' => $m['name'],
                'async' => $async,
                'action_log_ref' => [
                    'kind' => 'compose',
                    'key' => ComposeFileRuntime::queueKey($m['name']),
                ],
            ];
        }

        // Infra services compose / ports / actions
        if ($method === 'PUT' && preg_match('#^/infra-services/(?P<service>[a-z]+)/compose$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'compose.save',
                'target' => $m['service'],
            ];
        }
        if ($method === 'PUT' && preg_match('#^/infra-services/(?P<service>[a-z]+)/ports$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'ports.update',
                'target' => $m['service'],
                'async' => true,
                'action_log_ref' => ['kind' => 'infra', 'key' => $m['service']],
            ];
        }
        if ($method === 'POST' && preg_match('#^/infra-services/(?P<service>[a-z]+)/(?P<action>start|stop|restart|create|pull-recreate|delete|delete-image)$#', $path, $m) === 1) {
            $async = in_array($m['action'], self::ASYNC_CONTAINER_ACTIONS, true);

            return [
                'category' => $async ? 'background' : 'container',
                'action' => 'container.' . $m['action'],
                'target' => $m['service'],
                'async' => $async,
                'action_log_ref' => ['kind' => 'infra', 'key' => $m['service']],
            ];
        }

        // Supervisor
        if (preg_match('#^/supervisor/(?P<service>supervisor(?:-[^/]+)?)/configs(?:/(?P<name>[^/]+))?$#', $path, $m) === 1) {
            $op = match ($method) {
                'POST' => 'create',
                'DELETE' => 'delete',
                default => 'save',
            };
            $name = $m['name'] ?? (is_string($request->input('name')) ? (string) $request->input('name') : '');
            $target = $name !== '' ? $m['service'] . '/' . $name : $m['service'];

            return [
                'category' => 'config',
                'action' => 'supervisor.config.' . $op,
                'target' => $target,
            ];
        }
        if ($method === 'POST' && preg_match('#^/supervisor/(?P<service>supervisor(?:-[^/]+)?)/clear-log$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'logs.clear',
                'target' => $m['service'],
            ];
        }
        if ($method === 'POST' && preg_match('#^/supervisor/(?P<service>supervisor(?:-[^/]+)?)/(?P<action>start|stop|restart|create)$#', $path, $m) === 1) {
            $async = in_array($m['action'], self::ASYNC_CONTAINER_ACTIONS, true);

            return [
                'category' => $async ? 'background' : 'container',
                'action' => 'container.' . $m['action'],
                'target' => $m['service'],
                'async' => $async,
                'action_log_ref' => ['kind' => 'supervisor', 'key' => $m['service']],
            ];
        }

        // Nginx
        if ($method === 'PUT' && preg_match('#^/nginx/templates/(?P<name>[^/]+)$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'nginx.template.save',
                'target' => $m['name'],
                'action_log_ref' => ['kind' => 'nginx_reload', 'key' => 'nginx'],
            ];
        }
        if ($method === 'POST' && ($path === '/nginx/reload' || $path === '/nginx/soft-reload')) {
            return [
                'category' => 'container',
                'action' => $path === '/nginx/soft-reload' ? 'nginx.soft_reload' : 'nginx.reload',
                'target' => 'nginx',
                'action_log_ref' => ['kind' => 'nginx_reload', 'key' => 'nginx'],
            ];
        }
        if ($method === 'PUT' && $path === '/nginx/ports') {
            return [
                'category' => 'config',
                'action' => 'ports.update',
                'target' => 'nginx',
                'async' => true,
                'action_log_ref' => ['kind' => 'nginx', 'key' => 'nginx'],
            ];
        }
        if ($method === 'POST' && preg_match('#^/nginx/actions/(?P<action>start|stop|restart|create)$#', $path, $m) === 1) {
            $async = in_array($m['action'], self::ASYNC_CONTAINER_ACTIONS, true);

            return [
                'category' => $async ? 'background' : 'container',
                'action' => 'container.' . $m['action'],
                'target' => 'nginx',
                'async' => $async,
                'action_log_ref' => ['kind' => 'nginx', 'key' => 'nginx'],
            ];
        }
        if ($method === 'POST' && preg_match('#^/nginx/domain-logs/(?P<domain>[^/]+)/clear$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'logs.clear',
                'target' => $m['domain'],
            ];
        }
        if ($method === 'POST' && $path === '/nginx/logs/clear') {
            return [
                'category' => 'config',
                'action' => 'logs.clear',
                'target' => 'nginx',
            ];
        }

        // Apache
        if (preg_match('#^/apache/vhosts/(?P<name>[^/]+)(?:/(?P<op>reset))?$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => ($m['op'] ?? '') === 'reset' ? 'apache.vhost.reset' : 'apache.vhost.save',
                'target' => $m['name'],
            ];
        }
        if ($method === 'POST' && $path === '/apache/reload') {
            return [
                'category' => 'container',
                'action' => 'apache.reload',
                'target' => 'apache',
            ];
        }
        if ($method === 'PUT' && $path === '/apache/ports') {
            return [
                'category' => 'config',
                'action' => 'ports.update',
                'target' => 'apache',
            ];
        }
        if ($method === 'POST' && preg_match('#^/apache/domain-logs/(?P<domain>[^/]+)/clear$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'logs.clear',
                'target' => $m['domain'],
            ];
        }

        // Web access, Hosts, DNS, Docker connection, SSL, Mail, Docker prune
        if ($method === 'PUT' && $path === '/web-access') {
            return ['category' => 'config', 'action' => 'access.update', 'target' => 'web-access'];
        }
        if ($method === 'POST' && $path === '/hosts/sync') {
            return ['category' => 'config', 'action' => 'hosts.sync', 'target' => 'hosts'];
        }
        if ($method === 'POST' && $path === '/dns/restart') {
            return ['category' => 'container', 'action' => 'container.restart', 'target' => 'dns'];
        }
        if ($method === 'PUT' && ($path === '/dns/records' || $path === '/dns/settings')) {
            return [
                'category' => 'config',
                'action' => $path === '/dns/records' ? 'dns.records.update' : 'dns.settings.update',
                'target' => 'dns',
            ];
        }
        if ($method === 'PUT' && $path === '/docker-connection') {
            return ['category' => 'config', 'action' => 'docker.connection.update', 'target' => 'docker-connection'];
        }
        if ($method === 'POST' && $path === '/ssl/trust') {
            return ['category' => 'config', 'action' => 'ssl.trust', 'target' => 'local-ca'];
        }
        if ($method === 'DELETE' && $path === '/mail/messages') {
            return ['category' => 'config', 'action' => 'mail.clear', 'target' => 'mailpit'];
        }
        if ($method === 'POST' && preg_match('#^/docker/prune/(?P<target>images|build-cache)$#', $path, $m) === 1) {
            return ['category' => 'background', 'action' => 'docker.prune', 'target' => $m['target']];
        }

        // Domains
        if ($path === '/domains' && $method === 'POST') {
            $domain = is_string($request->input('domain')) ? (string) $request->input('domain') : 'domains';

            return ['category' => 'config', 'action' => 'domain.create', 'target' => $domain];
        }
        if ($path === '/domains/restore' && $method === 'POST') {
            return ['category' => 'config', 'action' => 'domain.restore', 'target' => 'domains'];
        }
        if (preg_match('#^/domains/extra/(?P<domain>[^/]+)(?:/(?P<op>proxy))?$#', $path, $m) === 1) {
            $action = ($m['op'] ?? '') === 'proxy'
                ? 'domain.proxy.update'
                : ($method === 'DELETE' ? 'domain.delete' : 'domain.update');

            return ['category' => 'config', 'action' => $action, 'target' => $m['domain']];
        }
        if (preg_match('#^/domains/(?P<key>SERVER_NAME\d+)$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => $method === 'DELETE' ? 'domain.delete' : 'domain.update',
                'target' => $m['key'],
            ];
        }

        // Sites / Servers / Tunnels / Env / Source logs / Config import / Crons
        if ($method === 'POST' && $path === '/config-history/restore') {
            $target = is_string($data['result']['relative_path'] ?? null)
                ? (string) $data['result']['relative_path']
                : (string) ($request->input('target_id') ?? 'config');

            return ['category' => 'config', 'action' => 'config.restore', 'target' => $target];
        }
        if ($path === '/workspaces' && $method === 'POST') {
            $target = is_string($data['workspace']['name'] ?? null)
                ? (string) $data['workspace']['name']
                : (string) ($request->input('name') ?? 'workspace');

            return ['category' => 'config', 'action' => 'workspace.create', 'target' => $target];
        }
        if (preg_match('#^/workspaces/ws_[a-f0-9]{12}/services/(?P<service>[a-z0-9._-]+)/(?P<action>start|stop)$#', $path, $m) === 1) {
            return ['category' => 'container', 'action' => 'workspace.service_' . $m['action'], 'target' => $m['service']];
        }
        if (preg_match('#^/workspaces/(?P<id>ws_[a-f0-9]{12})(?:/(?P<action>start|stop))?$#', $path, $m) === 1) {
            $name = is_string($data['workspace']['name'] ?? null) ? (string) $data['workspace']['name'] : $m['id'];
            if (!empty($m['action'])) {
                return [
                    'category' => 'container',
                    'action' => 'workspace.' . $m['action'],
                    'target' => $name,
                ];
            }

            return [
                'category' => 'config',
                'action' => $method === 'DELETE' ? 'workspace.delete' : 'workspace.update',
                'target' => $name,
            ];
        }
        if ($method === 'DELETE' && str_starts_with($path, '/projects/')) {
            return [
                'category' => 'config',
                'action' => 'projects.delete',
                'target' => urldecode(substr($path, strlen('/projects/'))),
            ];
        }
        if ($method === 'POST' && $path === '/project-wizard/apply') {
            $target = is_string($request->input('domain_name')) && $request->input('domain_name') !== ''
                ? (string) $request->input('domain_name')
                : (string) ($request->input('app_name') ?? 'project');

            return ['category' => 'config', 'action' => 'wizard.apply', 'target' => $target];
        }
        if ($method === 'POST' && $path === '/project-wizard/cleanup') {
            return ['category' => 'config', 'action' => 'wizard.cleanup', 'target' => 'project-wizard'];
        }
        if ($method === 'POST' && $path === '/project-wizard/scaffold/start') {
            return ['category' => 'config', 'action' => 'wizard.scaffold', 'target' => (string) ($request->input('site_key') ?? 'project-wizard')];
        }
        if ($method === 'POST' && $path === '/config/import') {
            return ['category' => 'config', 'action' => 'config.import', 'target' => 'config'];
        }
        if ($method === 'POST' && $path === '/servers') {
            $server = is_array($data['server'] ?? null) ? $data['server'] : [];
            $target = (string) ($server['DOMAIN_NAME'] ?? $server['APP_NAME'] ?? $data['key'] ?? $request->input('domain_name') ?? 'site');

            return ['category' => 'config', 'action' => 'site.create', 'target' => $target];
        }
        if (preg_match('#^/servers/(?P<key>SERVER_NAME\d+)$#', $path, $m) === 1) {
            $server = is_array($data['server'] ?? null) ? $data['server'] : [];
            $target = (string) ($server['DOMAIN_NAME'] ?? $server['APP_NAME'] ?? $m['key']);

            return [
                'category' => 'config',
                'action' => $method === 'DELETE' ? 'site.delete' : 'site.update',
                'target' => $target,
            ];
        }
        if (preg_match('#^/servers/(?P<key>SERVER_NAME\d+)/tunnel$#', $path, $m) === 1) {
            return [
                'category' => 'background',
                'action' => $method === 'DELETE' ? 'tunnel.stop' : 'tunnel.start',
                'target' => $m['key'],
            ];
        }
        if ($method === 'PUT' && preg_match('#^/sites/(?P<key>SERVER_NAME\d+)/env/(?P<file>[^/]+)$#', $path, $m) === 1) {
            return [
                'category' => 'config',
                'action' => 'site.env.save',
                'target' => $m['key'] . '/' . $m['file'],
            ];
        }
        if (preg_match('#^/sources/(?P<key>SERVER_NAME\d+)/(?P<subpath>log-config|logs(?:/clear)?)$#', $path, $m) === 1) {
            $action = match ($m['subpath']) {
                'log-config' => 'source_logs.config.update',
                'logs/clear' => 'logs.clear',
                default => $method === 'DELETE' ? 'source_logs.delete' : 'source_logs.update',
            };

            return ['category' => 'config', 'action' => $action, 'target' => $m['key']];
        }
        if (preg_match('#^/crons/(?P<service>supervisor(?:-[^/]+)?)(?:/(?P<name>[^/]+))?$#', $path, $m) === 1) {
            $target = isset($m['name']) && $m['name'] !== '' ? $m['service'] . '/' . $m['name'] : $m['service'];

            return [
                'category' => 'config',
                'action' => $method === 'DELETE' ? 'cron.delete' : 'cron.create',
                'target' => $target,
            ];
        }

        // Fallback for any future state-changing endpoint so nothing is silently dropped.
        return [
            'category' => 'config',
            'action' => strtolower($method) . '.' . trim(str_replace('/', '.', $path), '.'),
            'target' => $path,
        ];
    }
}
