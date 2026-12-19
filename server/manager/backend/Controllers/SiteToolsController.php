<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\DataConvert;
use Manager\Models\DockerDisk;
use Manager\Models\SiteTools;

final class SiteToolsController extends Controller
{
    public function artisan(Request $request, array $params = []): Response
    {
        return Response::json(['commands' => (new SiteTools())->artisanCommands((string) ($params['key'] ?? ''))]);
    }

    public function envFiles(Request $request, array $params = []): Response
    {
        return Response::json((new SiteTools())->envFiles((string) ($params['key'] ?? '')));
    }

    public function envFileInfo(Request $request, array $params = []): Response
    {
        return Response::json(['info' => (new SiteTools())->envFileInfo(
            (string) $request->queryParam('path', ''),
            (string) $request->queryParam('php_version', ''),
        )]);
    }

    public function envFile(Request $request, array $params = []): Response
    {
        return Response::json((new SiteTools())->readEnvFile((string) ($params['key'] ?? ''), (string) ($params['file'] ?? '')));
    }

    public function updateEnvFile(Request $request, array $params = []): Response
    {
        return Response::json((new SiteTools())->writeEnvFile(
            (string) ($params['key'] ?? ''),
            (string) ($params['file'] ?? ''),
            (string) $request->input('content', ''),
            (string) $request->input('hash', ''),
        ));
    }

    public function diskUsage(Request $request, array $params = []): Response
    {
        return Response::json((new DockerDisk())->usage());
    }

    public function convertData(Request $request, array $params = []): Response
    {
        return Response::json(['output' => (new DataConvert())->convert(
            (string) $request->input('op', ''),
            (string) $request->input('input', ''),
            (string) $request->input('extra', ''),
        )]);
    }

    public function prune(Request $request, array $params = []): Response
    {
        return Response::json((new DockerDisk())->prune((string) ($params['target'] ?? '')));
    }
}
