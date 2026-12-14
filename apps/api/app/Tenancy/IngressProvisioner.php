<?php

namespace App\Tenancy;

use Carbon\Carbon;
use Closure;
use Throwable;

/**
 * Ingress automático (vhost do Apache + certificado Let's Encrypt) de cada endereço de tenant (ADR-0049).
 *
 * A API roda em container e NÃO mexe no Apache: ela só deixa um PEDIDO (um arquivo com o nome do host) na pasta compartilhada
 * com o host, onde o agente `deploy/host/ingress/bpm-ingress-agent.sh` (root, systemd) revalida o nome, cria o vhost e o certificado
 * e grava o estado em `status/<host>.json`. Aqui também se confere, ao vivo, se o endereço já responde em HTTPS com certificado válido.
 */
final class IngressProvisioner
{
    public function __construct(private readonly ?Closure $probe = null) {}

    public function enabled(): bool
    {
        return (bool) config('bpm.ingress.auto', false);
    }

    private function dir(): string
    {
        return rtrim((string) config('bpm.ingress.dir', '/var/ingress'), '/');
    }

    /** Só nomes de um nível sob o domínio base: o mesmo padrão que o agente reconfere no host. */
    public function acceptable(string $hostname): bool
    {
        $base = TenancyConfig::fromConfig()->baseDomain;

        return $base !== '' && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.'.preg_quote($base, '/').'$/', $hostname) === 1;
    }

    /** Deixa (ou renova) o pedido para o agente do host. */
    public function request(string $hostname): bool
    {
        $hostname = strtolower(trim($hostname));
        if (! $this->enabled() || ! $this->acceptable($hostname)) {
            return false;
        }
        $dir = $this->dir().'/requests';
        if (! is_dir($dir) || ! is_writable($dir)) {
            return false;
        }
        $tmp = $dir.'/.'.$hostname.'.tmp';
        if (@file_put_contents($tmp, $hostname."\n") === false) {
            return false;
        }
        @chmod($tmp, 0644);

        return @rename($tmp, $dir.'/'.$hostname.'.req');
    }

    /** @return array{state: string, message: string|null, at: string|null} */
    public function status(string $hostname): array
    {
        $hostname = strtolower(trim($hostname));
        if (is_file($this->dir().'/requests/'.$hostname.'.req')) {
            return ['state' => 'queued', 'message' => 'Pedido na fila do agente do servidor.', 'at' => null];
        }
        $file = $this->dir().'/status/'.$hostname.'.json';
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (! is_array($data) || ! in_array($data['state'] ?? null, ['working', 'ok', 'error'], true)) {
            return ['state' => 'none', 'message' => null, 'at' => null];
        }

        return ['state' => (string) $data['state'], 'message' => isset($data['message']) ? (string) $data['message'] : null, 'at' => isset($data['at']) ? (string) $data['at'] : null];
    }

    /** @return array{valid: bool, expiresAt: string|null, error: string|null} */
    public function certificate(string $hostname): array
    {
        try {
            return $this->probe !== null ? ($this->probe)($hostname) : $this->tls($hostname);
        } catch (Throwable $e) {
            return ['valid' => false, 'expiresAt' => null, 'error' => 'Não foi possível verificar o certificado.'];
        }
    }

    /**
     * Estado completo para a tela: certificado ao vivo + estado do agente. Se nada foi pedido ainda e o HTTPS não responde, já faz o pedido.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $hostname, bool $autoRequest = true): array
    {
        if (! $this->enabled()) {
            return ['enabled' => false];
        }
        $certificate = $this->certificate($hostname);
        $status = $this->status($hostname);
        if (! $certificate['valid'] && $status['state'] === 'none' && $autoRequest && $this->request($hostname)) {
            $status = $this->status($hostname);
        }
        $state = $certificate['valid'] ? 'ok' : $status['state'];

        return ['enabled' => true, 'state' => $state, 'message' => $certificate['valid'] ? null : ($status['message'] ?? $certificate['error']), 'certificate' => $certificate];
    }

    /** @return array{valid: bool, expiresAt: string|null, error: string|null} */
    private function tls(string $hostname): array
    {
        $address = (string) (config('bpm.ingress.check_address') ?: $hostname);
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $hostname, 'SNI_enabled' => true, 'SNI_server_name' => $hostname, 'capture_peer_cert' => true]]);
        $errno = 0;
        $error = '';
        $stream = @stream_socket_client("ssl://{$address}:443", $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            return ['valid' => false, 'expiresAt' => null, 'error' => $error !== '' ? 'Sem HTTPS válido neste endereço.' : 'Sem resposta em HTTPS.'];
        }
        $cert = stream_context_get_params($stream)['options']['ssl']['peer_certificate'] ?? null;
        fclose($stream);
        $info = $cert !== null ? openssl_x509_parse($cert) : false;
        $expires = is_array($info) && isset($info['validTo_time_t']) ? Carbon::createFromTimestampUTC((int) $info['validTo_time_t'])->toIso8601String() : null;

        return ['valid' => true, 'expiresAt' => $expires, 'error' => null];
    }
}
