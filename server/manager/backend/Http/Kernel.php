<?php

declare(strict_types=1);

namespace Manager\Http;

use Manager\Support\Csrf;

final class Kernel
{
    public function handle(Request $request, callable $next): Response
    {
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            Csrf::validate($request->header('x-csrf-token'));
        }

        // Terminal I/O is chatty and site tools / Docker prune can take seconds; holding the
        // session file lock serializes other requests behind them (file sessions).
        $path = $request->path();
        if (
            session_status() === PHP_SESSION_ACTIVE
            && (
                str_starts_with($path, '/terminal/')
                || str_starts_with($path, '/status/')
                || str_starts_with($path, '/docker/')
                || str_starts_with($path, '/sites/')
                || str_starts_with($path, '/workspaces/')
                || str_starts_with($path, '/projects')
                || str_starts_with($path, '/project-wizard/')
                || str_ends_with($path, '/logs/stream')
            )
        ) {
            session_write_close();
        }

        return $next($request);
    }
}
