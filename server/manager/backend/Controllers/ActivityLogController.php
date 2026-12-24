<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\HttpException;
use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Support\ActivityLog;

final class ActivityLogController extends Controller
{
    public function index(Request $request, array $params = []): Response
    {
        $log = new ActivityLog();

        return Response::json([
            'activity' => $log->list([
                'category' => $request->queryParam('category', 'all'),
                'status' => $request->queryParam('status', 'all'),
                'q' => $request->queryParam('q', ''),
                'limit' => $request->queryParam('limit', 100),
                'offset' => $request->queryParam('offset', 0),
            ]),
        ]);
    }

    public function show(Request $request, array $params = []): Response
    {
        $id = (string) ($params['id'] ?? '');
        $detail = (new ActivityLog())->detail($id);
        if ($detail === null) {
            throw new HttpException('activity.not_found', 404);
        }

        return Response::json($detail);
    }

    public function clear(Request $request, array $params = []): Response
    {
        $log = new ActivityLog();
        $removed = $log->clear();

        return Response::json([
            'removed' => $removed,
            'message_key' => 'activity.cleared',
            'activity' => $log->list(),
        ]);
    }
}
