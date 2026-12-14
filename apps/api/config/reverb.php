<?php

use App\Realtime\Credentials;

return [

    'default' => env('REVERB_SERVER', 'reverb'),

    'servers' => [

        // Servidor WebSocket do tempo real (ADR-0028). Roda no serviço "reverb" do compose; o nginx de borda só
        // encaminha /ws/app/* para cá, e a publicação de eventos (/apps/*) fica na rede interna.
        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => (int) env('REVERB_SERVER_PORT', 8080),
            'path' => '',
            'hostname' => env('REVERB_HOST'),
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => (int) env('REVERB_MAX_REQUEST_SIZE', 10_000),
            // um único servidor por organização: sem Redis e sem escala horizontal
            'scaling' => ['enabled' => false],
            'pulse_ingest_interval' => 15,
            'telescope_ingest_interval' => 15,
        ],

    ],

    'apps' => [

        'provider' => 'config',

        'apps' => [
            [
                'key' => Credentials::key(env('APP_KEY'), env('REVERB_APP_KEY')),
                'secret' => Credentials::secret(env('APP_KEY'), env('REVERB_APP_SECRET')),
                'app_id' => Credentials::appId(env('APP_KEY'), env('REVERB_APP_ID')),
                'options' => [
                    'host' => env('REVERB_HOST', 'reverb'),
                    'port' => (int) env('REVERB_PORT', 8080),
                    'scheme' => env('REVERB_SCHEME', 'http'),
                    'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
                ],
                'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('BPM_REALTIME_ALLOWED_ORIGINS', ''))))) ?: ['*'],
                // o proxy de borda derruba conexões ociosas em 1 h; o ping mantém o canal vivo e detecta queda rápido
                'ping_interval' => 30,
                'activity_timeout' => 30,
                'max_connections' => env('REVERB_APP_MAX_CONNECTIONS') ? (int) env('REVERB_APP_MAX_CONNECTIONS') : null,
                'max_message_size' => 10_000,
                // o navegador só escuta: eventos enviados por clientes são recusados
                'accept_client_events_from' => 'none',
                'rate_limiting' => [
                    'enabled' => true,
                    'max_attempts' => 60,
                    'decay_seconds' => 60,
                    'terminate_on_limit' => false,
                ],
            ],
        ],

    ],

];
