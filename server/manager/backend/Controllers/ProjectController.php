<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\ProjectCatalog;

final class ProjectController extends Controller
{
    public function index(Request $request, array $params = []): Response
    {
        $catalog = new ProjectCatalog();

        return Response::json([
            'source_root' => $catalog->displaySourceRoot(),
            'projects' => $catalog->list(),
        ]);
    }

    public function size(Request $request, array $params = []): Response
    {
        $folder = (string) ($params['folder'] ?? '');
        $force = in_array((string) $request->queryParam('force', ''), ['1', 'true'], true);
        $catalog = new ProjectCatalog();

        return Response::json($catalog->measureSize($folder, $force));
    }

    public function destroy(Request $request, array $params = []): Response
    {
        $folder = (string) ($params['folder'] ?? '');
        $catalog = new ProjectCatalog();
        $deleted = $catalog->delete($folder, $request->json());

        return Response::json([
            'deleted' => $deleted,
            'source_root' => $catalog->displaySourceRoot(),
            'projects' => $catalog->list(),
            'bootstrap' => $this->bootstrapPayload(),
            'message_key' => 'projects.deleted',
            'message_parameters' => ['folder' => $deleted['folder']],
        ]);
    }
}
