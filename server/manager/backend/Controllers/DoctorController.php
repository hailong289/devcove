<?php

declare(strict_types=1);

namespace Manager\Controllers;

use Manager\Http\Request;
use Manager\Http\Response;
use Manager\Models\DoctorReport;

final class DoctorController extends Controller
{
    public function show(Request $request, array $params = []): Response
    {
        $site = trim((string) ($request->queryParam('site', '') ?? ''));

        return Response::json([
            'doctor' => (new DoctorReport())->run($site),
        ]);
    }

    public function export(Request $request, array $params = []): Response
    {
        $site = trim((string) ($request->queryParam('site', '') ?? ''));

        return Response::json([
            'report' => (new DoctorReport())->exportRedacted($site),
        ]);
    }
}
