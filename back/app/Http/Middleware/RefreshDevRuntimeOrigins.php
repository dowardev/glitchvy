<?php

// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;

/**
 * The origins that the running dev server really serves.
 *
 * The dev server can take a port that only its own command line names
 * (`--port`), and the API cannot see that command line. The dev server
 * therefore publishes the port it really took (back/bootstrap/
 * env-runtime.php), and the allowlist of the API has to name that origin.
 *
 * The publication can appear after this server booted (the two servers
 * start at the same time), so the allowlist is refreshed on every request
 * of the development. The middleware runs before the CORS middleware,
 * which reads the allowlist on every request.
 *
 * A deployment names its own origins in CORS_ALLOWED_ORIGINS, so the
 * middleware only does something in the development.
 */
class RefreshDevRuntimeOrigins
{
    public function __construct(
        private readonly Repository $config,
        private readonly ?string $environment = null,
    ) {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        if ($this->isDevelopment()) {
            $this->refresh();
        }

        return $next($request);
    }

    /**
     * Whether this server runs in the development.
     */
    private function isDevelopment(): bool
    {
        $environment = $this->environment ?? app()->environment();

        return in_array($environment, ['local', 'development'], true);
    }

    /**
     * The origins of the published dev server join the allowlist.
     */
    private function refresh(): void
    {
        $origins = glitchvy_runtime_frontend_origins();

        if ($origins === []) {
            return;
        }

        $allowed = (array) $this->config->get('cors.allowed_origins', []);

        // The wildcard of the default stays alone: it already allows
        // every origin.
        if (in_array('*', $allowed, true)) {
            return;
        }

        $changed = false;

        foreach ($origins as $origin) {
            if (! in_array($origin, $allowed, true)) {
                $allowed[] = $origin;
                $changed = true;
            }
        }

        if ($changed) {
            $this->config->set('cors.allowed_origins', $allowed);
        }
    }
}
