<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\HttpException;
use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\EnvConfig;
use Manager\Models\SiteTunnel;

final class TunnelController extends Controller
{
    /** Tunnel state of every site with a domain, keyed by server key (Home shows a badge for public ones). */
    public function index(Request $request, array $params = []): Response
    {
        $tunnel = new SiteTunnel();
        $tunnels = [];
        foreach ((new EnvConfig())->allOrEmpty() as $key => $server) {
            if (is_array($server) && ($server['DOMAIN_NAME'] ?? '') !== '') {
                $tunnels[(string) $key] = $tunnel->status($server);
            }
        }

        return Response::json(['tunnels' => $tunnels]);
    }

    public function start(Request $request, array $params = []): Response
    {
        return Response::json(['tunnel' => (new SiteTunnel())->start($this->server($params), (int) $request->input('minutes', 0)), 'message_key' => 'tunnel.started']);
    }

    public function stop(Request $request, array $params = []): Response
    {
        (new SiteTunnel())->stop($this->server($params));

        return Response::json(['tunnel' => ['state' => 'off', 'url' => '', 'expires_at' => 0], 'message_key' => 'tunnel.stopped']);
    }

    private function server(array $params): array
    {
        $servers = (new EnvConfig())->all();
        $key = (string) ($params['key'] ?? '');
        if (!isset($servers[$key]) || !is_array($servers[$key])) {
            throw new HttpException('error.server_missing', 404);
        }

        return $servers[$key];
    }
}
