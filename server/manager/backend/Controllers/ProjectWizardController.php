<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\ProjectWizard;

final class ProjectWizardController extends Controller
{
    public function presets(Request $request, array $params = []): Response
    {
        return Response::json([
            'presets' => ProjectWizard::presets(),
        ]);
    }

    public function plan(Request $request, array $params = []): Response
    {
        return Response::json([
            'plan' => (new ProjectWizard())->plan($request->json()),
        ]);
    }

    public function apply(Request $request, array $params = []): Response
    {
        $result = (new ProjectWizard())->apply($request->json());

        return Response::json([
            'result' => $result,
            'message_key' => $result['status'] === 'success' ? 'wizard.applied' : 'wizard.apply_failed',
            'bootstrap' => $this->bootstrapPayload(),
        ], $result['status'] === 'success' ? 201 : 200);
    }

    public function cleanup(Request $request, array $params = []): Response
    {
        $resources = $request->json()['created_resources'] ?? [];
        $summary = (new ProjectWizard())->cleanup(is_array($resources) ? $resources : []);

        return Response::json([
            'cleanup' => $summary,
            'message_key' => 'wizard.cleaned_up',
            'bootstrap' => $this->bootstrapPayload(),
        ]);
    }

    public function startScaffold(Request $request, array $params = []): Response
    {
        $job = (new ProjectWizard())->startScaffold($request->json());

        return Response::json([
            'job' => $job,
            'message_key' => 'wizard.scaffold_started',
        ], 202);
    }

    public function scaffoldStatus(Request $request, array $params = []): Response
    {
        $job = (new ProjectWizard())->scaffoldStatus((string) ($params['jobId'] ?? ''));

        return Response::json(['job' => $job]);
    }
}
