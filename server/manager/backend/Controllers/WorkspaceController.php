<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\WorkspaceStore;

final class WorkspaceController extends Controller
{
    public function index(Request $request, array $params = []): Response
    {
        return Response::json([
            'workspaces' => (new WorkspaceStore())->list(),
        ]);
    }

    public function store(Request $request, array $params = []): Response
    {
        $store = new WorkspaceStore();
        $workspace = $store->create($request->json());

        return Response::json([
            'workspace' => $workspace,
            'workspaces' => $store->list(),
            'message_key' => 'workspaces.created',
            'message_parameters' => ['name' => $workspace['name']],
        ], 201);
    }

    public function update(Request $request, array $params = []): Response
    {
        $id = (string) ($params['id'] ?? '');
        $store = new WorkspaceStore();
        $workspace = $store->update($id, $request->json());

        return Response::json([
            'workspace' => $workspace,
            'workspaces' => $store->list(),
            'message_key' => 'workspaces.updated',
            'message_parameters' => ['name' => $workspace['name']],
        ]);
    }

    public function destroy(Request $request, array $params = []): Response
    {
        $id = (string) ($params['id'] ?? '');
        $store = new WorkspaceStore();
        $store->delete($id);

        return Response::json([
            'workspaces' => $store->list(),
            'message_key' => 'workspaces.deleted',
        ]);
    }

    public function action(Request $request, array $params = []): Response
    {
        $id = (string) ($params['id'] ?? '');
        $action = (string) ($params['action'] ?? '');
        $store = new WorkspaceStore();
        $result = $store->runAction($id, $action);

        return Response::json([
            'workspace' => $result['workspace'],
            'run' => $result['run'],
            'workspaces' => $store->list(),
            'message_key' => $result['run']['failed'] > 0
                ? 'workspaces.action_partial'
                : ($action === 'start' ? 'workspaces.started' : 'workspaces.stopped'),
            'message_parameters' => [
                'name' => $result['workspace']['name'],
                'changed' => $result['run']['changed'],
                'skipped' => $result['run']['skipped'],
                'failed' => $result['run']['failed'],
            ],
        ]);
    }

    public function serviceAction(Request $request, array $params = []): Response
    {
        $store = new WorkspaceStore();
        $action = (string) ($params['action'] ?? '');
        $service = (string) ($params['service'] ?? '');
        $store->controlService((string) ($params['id'] ?? ''), $service, $action);

        return Response::json([
            'workspaces' => $store->list(),
            'message_key' => $action === 'start' ? 'workspaces.service_started' : 'workspaces.service_stopped',
            'message_parameters' => ['service' => $service],
        ]);
    }

    public function suggest(Request $request, array $params = []): Response
    {
        $site = (string) $request->queryParam('site', '');

        return Response::json(['suggestion' => (new WorkspaceStore())->suggestForSite($site)]);
    }
}
