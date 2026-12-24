<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\HttpException;
use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Support\ConfigHistory;

final class ConfigHistoryController extends Controller
{
    public function index(Request $request, array $params = []): Response
    {
        $kind = (string) ($request->queryParam('kind', 'all') ?? 'all');

        return Response::json([
            'history' => (new ConfigHistory())->list($kind),
        ]);
    }

    public function diff(Request $request, array $params = []): Response
    {
        $targetId = trim((string) ($request->queryParam('target', '') ?? ''));
        $revisionId = trim((string) ($request->queryParam('revision', '') ?? ''));
        if ($targetId === '' || $revisionId === '') {
            throw new HttpException('config_history.invalid_target', 400);
        }

        return Response::json([
            'diff' => (new ConfigHistory())->diff($targetId, $revisionId),
        ]);
    }

    public function restore(Request $request, array $params = []): Response
    {
        $body = $request->json();
        $targetId = trim((string) ($body['target_id'] ?? ''));
        $revisionId = trim((string) ($body['revision_id'] ?? ''));
        $apply = (bool) ($body['apply'] ?? false);
        $expectedHash = trim((string) ($body['expected_hash'] ?? ''));

        if ($targetId === '' || $revisionId === '') {
            throw new HttpException('config_history.invalid_target', 400);
        }

        $history = new ConfigHistory();
        $result = $history->restore($targetId, $revisionId, $apply, $expectedHash);

        return Response::json([
            'result' => $result,
            'message_key' => $result['applied']
                ? 'config_history.restored_applied'
                : 'config_history.restored',
            'message_parameters' => [
                'file' => $result['relative_path'],
            ],
            'history' => $history->list(),
        ]);
    }
}
