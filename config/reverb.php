<?php

/*
|--------------------------------------------------------------------------
| Phase 4: Laravel Reverb configuration.
|--------------------------------------------------------------------------
|
| Reverb is Laravel's first-party WebSocket server. It is PREPARED
| here but OFF by default: BROADCAST_CONNECTION=log (see
| .env.example), so broadcast events are only written to the log
| until the Reverb server is actually started
| (`php artisan reverb:start`) and BROADCAST_CONNECTION=reverb.
|
| The app credentials below come from the environment only — never
| commit real values here.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Default Reverb Server
    |--------------------------------------------------------------------------
    |
    | This option controls the default server used by Reverb to handle
    | incoming requests. You may set this to any of the servers defined
    | in the "servers" array below.
    |
    */

    'default' => env('REVERB_SERVER', 'reverb'),

    /*
    |--------------------------------------------------------------------------
    | Reverb Servers
    |--------------------------------------------------------------------------
    |
    | Here you may define the servers that Reverb will use to handle
    | incoming requests. Each server is identified by a name and has a
    | host, port, and optional TLS configuration.
    |
    */

    'servers' => [

        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => env('REVERB_SERVER_PORT', 8080),
            'hostname' => env('REVERB_HOST'),
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => env('REVERB_MAX_REQUEST_SIZE', 10_000),
            'scaling' => [
                'enabled' => false,
                'channel' => env('REVERB_SCALING_CHANNEL', 'reverb'),
                'server' => [
                    'url' => env('REVERB_SCALING_SERVER_URL'),
                    'host' => env('REVERB_SCALING_SERVER_HOST'),
                    'port' => env('REVERB_SCALING_SERVER_PORT'),
                    'username' => env('REVERB_SCALING_SERVER_USERNAME'),
                    'password' => env('REVERB_SCALING_SERVER_PASSWORD'),
                    'database' => env('REVERB_SCALING_SERVER_DATABASE'),
                ],
            ],
            'pulse_ingest_interval' => env('REVERB_PULSE_INGEST_INTERVAL', 15),
            'telescope_ingest_interval' => env('REVERB_TELESCOPE_INGEST_INTERVAL', 15),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Reverb Applications
    |--------------------------------------------------------------------------
    |
    | Here you may define the applications that Reverb will serve. Each
    | application is identified by a key, secret, and app ID, and has
    | its own set of options for connecting clients.
    |
    */

    'apps' => [

        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID'),
                'options' => [
                    'host' => env('REVERB_HOST'),
                    'port' => env('REVERB_PORT', 443),
                    'scheme' => env('REVERB_SCHEME', 'https'),
                    'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
                ],
                'allowed_origins' => ['*'],
                'ping_interval' => env('REVERB_APP_PING_INTERVAL', 60),
                'max_message_size' => env('REVERB_APP_MAX_MESSAGE_SIZE', 10_000),
            ],
        ],

    ],

];
