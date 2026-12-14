<?php

use App\Realtime\Credentials;

return [

    /*
    | Conexão de broadcast. "null" (padrão) não publica nada: o tempo real é opt-in por BROADCAST_CONNECTION=reverb
    | junto com BPM_REALTIME_ENABLED=true (ADR-0028). Os testes usam "null" (phpunit.xml).
    */
    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [

        // A API e o worker publicam no Reverb pela rede interna (HTTP); só o WebSocket passa pelo proxy de borda.
        'reverb' => [
            'driver' => 'reverb',
            'key' => Credentials::key(env('APP_KEY'), env('REVERB_APP_KEY')),
            'secret' => Credentials::secret(env('APP_KEY'), env('REVERB_APP_SECRET')),
            'app_id' => Credentials::appId(env('APP_KEY'), env('REVERB_APP_ID')),
            'options' => [
                'host' => env('REVERB_HOST', 'reverb'),
                'port' => (int) env('REVERB_PORT', 8080),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
            ],
            // publicar nunca pode travar a fila: falha de rede no Reverb estoura rápido
            'client_options' => ['timeout' => 5],
        ],

        'log' => ['driver' => 'log'],

        'null' => ['driver' => 'null'],

    ],

];
