<?php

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
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    // Production origins are fixed here. CORS_EXTRA_ORIGINS (comma-separated) adds
    // more — for local dev set it to http://localhost:3000 so the evotech-web
    // dashboard can call the API from the browser. Leave it unset in production.
    'allowed_origins' => array_values(array_filter(array_merge(
        [
            'https://evotech-sys.com',
            'https://www.evotech-sys.com',
            'https://app.evotech-sys.com',
        ],
        array_map('trim', explode(',', (string) env('CORS_EXTRA_ORIGINS', ''))),
    ))),
    'allowed_methods' => ['*'],
    'allowed_headers' => ['*'],
    'supports_credentials' => false,   // token auth — no cookies needed

];
