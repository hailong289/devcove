<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\Mailpit;

final class MailController extends Controller
{
    public function index(Request $request, array $params = []): Response
    {
        return Response::json([
            'mail' => (new Mailpit())->messages(
                (string) $request->queryParam('q', ''),
                (int) $request->queryParam('start', 0),
            ),
        ]);
    }

    public function show(Request $request, array $params = []): Response
    {
        return Response::json(['message' => (new Mailpit())->message((string) ($params['id'] ?? ''))]);
    }

    public function destroy(Request $request, array $params = []): Response
    {
        $ids = $request->json()['ids'] ?? [];
        (new Mailpit())->delete(is_array($ids) ? array_values(array_map('strval', $ids)) : []);

        return Response::json(['message_key' => $ids ? 'mail.deleted' : 'mail.cleared']);
    }
}
