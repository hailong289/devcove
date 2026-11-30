<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\ApacheConfig;

final class ApacheController extends Controller
{
    public function show(Request $request, array $params = []): Response
    {
        return Response::json(['apache' => (new ApacheConfig())->details()]);
    }

    public function saveVhost(Request $request, array $params = []): Response
    {
        $config = new ApacheConfig();
        $checked = $config->saveVhost((string) ($params['name'] ?? ''), (string) ($request->json()['content'] ?? ''));

        return Response::json([
            'apache' => $config->details(),
            'message_key' => $checked ? 'apache.vhost_saved' : 'apache.vhost_saved_unchecked',
        ]);
    }

    public function resetVhost(Request $request, array $params = []): Response
    {
        $config = new ApacheConfig();
        $config->resetVhost((string) ($params['name'] ?? ''));

        return Response::json(['apache' => $config->details(), 'message_key' => 'apache.vhost_reset']);
    }

    public function domainLogIndex(Request $request, array $params = []): Response
    {
        return Response::json(['domains' => (new ApacheConfig())->domainLogs()->domainLogList()]);
    }

    public function domainLogShow(Request $request, array $params = []): Response
    {
        return Response::json(['domain_logs' => (new ApacheConfig())->domainLogs()->domainLogs((string) ($params['domain'] ?? ''))]);
    }

    public function domainLogClear(Request $request, array $params = []): Response
    {
        $domain = (string) ($params['domain'] ?? '');
        $logs = (new ApacheConfig())->domainLogs();
        $cleared = $logs->clearDomainLogs($domain, (string) ($request->json()['which'] ?? 'both'));

        return Response::json([
            'cleared' => $cleared,
            'message_key' => 'nginx.domain_logs_cleared',
            'domain_logs' => $logs->domainLogs($domain),
        ]);
    }

    public function ports(Request $request, array $params = []): Response
    {
        $body = $request->json();
        $config = new ApacheConfig();
        $requestId = $config->updatePorts($body['http_port'] ?? null, $body['https_port'] ?? null);

        return Response::json([
            'request_id' => $requestId,
            'message_key' => $requestId === '' ? 'apache.ports_saved' : 'apache.ports_applying',
            'apache' => $config->details(),
        ]);
    }

    public function reload(Request $request, array $params = []): Response
    {
        (new ApacheConfig())->requestReload();

        return Response::json(['message_key' => 'apache.reload_requested']);
    }
}
