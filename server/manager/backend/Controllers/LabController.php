<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\LabRuntime;

final class LabController extends Controller
{
    public function index(Request $request, array $params = []): Response
    {
        return Response::json((new LabRuntime())->list());
    }

    public function show(Request $request, array $params = []): Response
    {
        return Response::json((new LabRuntime())->show((string) ($params['id'] ?? '')));
    }

    public function infra(Request $request, array $params = []): Response
    {
        return Response::json((new LabRuntime())->infra((string) ($params['id'] ?? '')));
    }

    public function build(Request $request, array $params = []): Response
    {
        return Response::json(['request_id' => (new LabRuntime())->build((string) ($params['id'] ?? ''), (array) $request->input('options', []))]);
    }

    public function start(Request $request, array $params = []): Response
    {
        $runtime = new LabRuntime();
        $id = (string) ($params['id'] ?? '');
        $runtime->start($id);

        return Response::json($runtime->show($id));
    }

    public function action(Request $request, array $params = []): Response
    {
        $input = $request->input('params', []);

        return Response::json((new LabRuntime())->action(
            (string) ($params['id'] ?? ''),
            (string) ($params['action'] ?? ''),
            is_array($input) ? $input : [],
        ));
    }

    public function resetGuide(Request $request, array $params = []): Response
    {
        $runtime = new LabRuntime();
        $id = (string) ($params['id'] ?? '');
        $runtime->resetGuide($id);

        return Response::json($runtime->show($id));
    }

    public function destroy(Request $request, array $params = []): Response
    {
        (new LabRuntime())->delete((string) ($params['id'] ?? ''));

        return Response::json(['message_key' => 'labs.deleted']);
    }
}
