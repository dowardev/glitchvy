<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

// The origins that may call the API.
//
// The list starts with the origins a developer declares, and it joins the
// origin of the frontend that the SPA really serves: the resolver of the
// development ports (back/bootstrap/env-port.php) publishes it as
// FRONTEND_URL, from the port of front/.env.<mode> and the FRONT_PORT of
// the shell. A run that moves the frontend to another port does not have
// to move the allowlist too.
//
// The dev server publishes the port it really took (the command line of
// the dev server can move it), and the middleware
// (app/Http/Middleware/RefreshDevRuntimeOrigins.php) joins that origin
// before the CORS middleware reads the list.
//
// The wildcard of the default ('*') stays alone: it already allows every
// origin.
$allowedOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', '*'))
)));

$frontendOrigin = trim((string) env('FRONTEND_URL', ''));

if ($frontendOrigin !== '' && ! in_array('*', $allowedOrigins, true)) {
    $allowedOrigins[] = $frontendOrigin;

    // The same port on the loopback address: a browser that reaches the
    // SPA through 127.0.0.1 sends that origin.
    if (parse_url($frontendOrigin, PHP_URL_HOST) === 'localhost') {
        $frontendPort = parse_url($frontendOrigin, PHP_URL_PORT);

        if (is_int($frontendPort)) {
            $allowedOrigins[] = 'http://127.0.0.1:'.$frontendPort;
        }
    }
}

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    |
    | The ingest endpoints are called by the SDK from the browser of
    | every consumer application, from that application's own origin.
    | The default therefore allows any origin; set CORS_ALLOWED_ORIGINS
    | to a comma separated list to narrow it down.
    |
    | The origin of the frontend that the SPA really serves joins the
    | declared list: the resolver of the development ports publishes it as
    | FRONTEND_URL (from the port of front/.env.<mode> and the FRONT_PORT
    | of the shell), so a run that moves the frontend to another port does
    | not have to move the allowlist too.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['X-XSRF-TOKEN'],

    'max_age' => 0,

    'supports_credentials' => true,

];