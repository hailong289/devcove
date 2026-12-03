<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\HttpException;
use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\ApacheConfig;
use Manager\Models\ConfigTransfer;
use Manager\Models\DnsConfig;
use Manager\Models\EnvConfig;
use Manager\Models\NginxReload;
use Manager\Models\SiteReadiness;
use Manager\Models\SiteTunnel;
use Manager\Models\SslCertificates;
use Manager\Support\Config;
use Manager\Support\DockerLiveState;
use Manager\Support\LocalCertTrust;

final class ServerController extends Controller
{
    public function store(Request $request, array $params = []): Response
    {
        $env = new EnvConfig();
        $servers = $env->all();
        $validation = $env->validate($request->json(), $servers, null);
        if ($validation['errors'] !== []) {
            throw new HttpException('validation.failed', 422, $validation['errors']);
        }

        $ssl = new SslCertificates(Config::projectPath());
        $ssl->persist(
            [],
            $validation['server'],
            (string) ($validation['ssl_certificate'] ?? ''),
            (string) ($validation['ssl_private_key'] ?? '')
        );
        LocalCertTrust::refresh();

        $key = $env->nextKey($servers);
        $servers[$key] = $validation['server'];
        $env->save($servers);
        DnsConfig::sync();
        $this->applyWebServers();

        return Response::json([
            'key' => $key,
            'server' => $validation['server'],
            'message_key' => 'flash.added',
            'bootstrap' => $this->bootstrapPayload(),
        ], 201);
    }

    public function update(Request $request, array $params = []): Response
    {
        $key = (string) ($params['key'] ?? '');
        $env = new EnvConfig();
        $servers = $env->all();
        if (!isset($servers[$key])) {
            throw new HttpException('error.server_missing', 404);
        }

        $validation = $env->validate($request->json(), $servers, $key);
        if ($validation['errors'] !== []) {
            throw new HttpException('validation.failed', 422, $validation['errors']);
        }

        $ssl = new SslCertificates(Config::projectPath());
        $ssl->persist(
            $servers[$key],
            $validation['server'],
            (string) ($validation['ssl_certificate'] ?? ''),
            (string) ($validation['ssl_private_key'] ?? '')
        );
        LocalCertTrust::refresh();

        $servers[$key] = $validation['server'];
        $env->save($servers);
        DnsConfig::sync();
        $this->applyWebServers();

        return Response::json([
            'key' => $key,
            'server' => $validation['server'],
            'message_key' => 'flash.updated',
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    public function export(Request $request, array $params = []): Response
    {
        return Response::json((new ConfigTransfer())->export());
    }

    public function import(Request $request, array $params = []): Response
    {
        $result = (new ConfigTransfer())->import($request->json());
        if ($result['added'] !== []) {
            LocalCertTrust::refresh();
            DnsConfig::sync();
            $this->applyWebServers();
        }

        return Response::json($result + [
            'message_key' => 'transfer.imported',
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    /** Steps left before a saved site answers (see SiteReadiness); polled by the readiness dialog. */
    public function readiness(Request $request, array $params = []): Response
    {
        $servers = (new EnvConfig())->all();
        $key = (string) ($params['key'] ?? '');
        if (!isset($servers[$key]) || !is_array($servers[$key])) {
            throw new HttpException('error.server_missing', 404);
        }

        return Response::json(['key' => $key, 'steps' => (new SiteReadiness())->steps($servers[$key])]);
    }

    /**
     * A saved site applies right away: Nginx regenerates its templates (edited ones are kept unless the
     * domain/path/PHP/SSL changed) and Apache its vhosts. Failing to queue it must not fail the save.
     */
    private function applyWebServers(): void
    {
        try {
            (new NginxReload())->request();
            if (DockerLiveState::stateFor('apache_container') === 'running') {
                (new ApacheConfig())->requestReload();
            }
        } catch (HttpException) {
        }
    }

    public function destroy(Request $request, array $params = []): Response
    {
        $key = (string) ($params['key'] ?? '');
        $env = new EnvConfig();
        $servers = $env->all();
        if (!isset($servers[$key])) {
            throw new HttpException('error.server_missing', 404);
        }

        $appName = (string) ($servers[$key]['APP_NAME'] ?? '');
        if ($appName !== '') {
            // A deleted site must not stay public.
            try {
                (new SiteTunnel())->stop($servers[$key]);
            } catch (HttpException) {
            }
        }
        unset($servers[$key]);
        $env->save($servers);
        DnsConfig::sync();
        if ($appName !== '') {
            (new SslCertificates(Config::projectPath()))->deleteApp($appName);
            LocalCertTrust::refresh();
        }

        return Response::json([
            'message_key' => 'flash.deleted',
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }
}
