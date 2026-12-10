<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\AccessConfig;

final class AccessController extends Controller
{
    public function show(Request $request, array $params = []): Response
    {
        return Response::json(['access' => (new AccessConfig())->load()]);
    }

    public function update(Request $request, array $params = []): Response
    {
        $body = $request->json();
        $access = (new AccessConfig())->save($body['blocked_ips'] ?? [], $body['apache_rate_limit'] ?? 0);

        return Response::json(['access' => $access, 'message_key' => 'access.saved']);
    }
}
