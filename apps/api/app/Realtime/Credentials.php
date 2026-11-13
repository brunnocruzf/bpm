<?php

namespace App\Realtime;

/**
 * Credenciais do Reverb (protocolo Pusher) derivadas do APP_KEY: cada organização já tem o seu, então o tempo real
 * não pede segredo novo no .env. A chave é pública (o navegador a usa para abrir o WebSocket); o segredo só existe
 * na API, no worker e no Reverb, e assina a autorização de cada canal privado.
 *
 * Só os arquivos de config/ chamam esta classe (passando env('APP_KEY') e, se houver, REVERB_APP_KEY/SECRET/ID, que têm
 * preferência: Reverb compartilhado, testes de carga). O resto do código lê config('broadcasting.connections.reverb').
 */
final class Credentials
{
    public static function key(?string $appKey, ?string $override = null): string
    {
        return self::pick($override) ?? substr(self::derive('key', $appKey), 0, 20);
    }

    public static function secret(?string $appKey, ?string $override = null): string
    {
        return self::pick($override) ?? substr(self::derive('secret', $appKey), 0, 32);
    }

    public static function appId(?string $appKey, ?string $override = null): string
    {
        return self::pick($override) ?? substr(self::derive('id', $appKey), 0, 12);
    }

    private static function pick(?string $override): ?string
    {
        return $override !== null && $override !== '' ? $override : null;
    }

    private static function derive(string $purpose, ?string $appKey): string
    {
        return hash_hmac('sha256', 'bpm-realtime:'.$purpose, $appKey ?: 'sem-app-key');
    }
}
