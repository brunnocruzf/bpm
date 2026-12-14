<?php

namespace App\Integrations\Rest;

use App\Auth\AuthMethods;
use App\Integrations\IntegrationUnavailable;
use App\Mail\HostPolicy;
use App\Models\TenantIntegration;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Destinos permitidos para chamadas REST do servidor (anti-SSRF):
 *  - somente https (http apenas para host declarado pela plataforma);
 *  - nunca metadata/loopback/link-local;
 *  - URL de uma conexão do catálogo (base, OpenAPI, token): o host é declarado pela própria conexão (cadastro
 *    auditado, settings.manage), inclusive na rede interna (ex.: apidax.tmsa.ind.br → 10.x) e em produção, se for
 *    um nome com domínio que não aponte para a rede do próprio servidor (serviços da stack). Não vale onde o
 *    visitante entra: lá qualquer pessoa é administradora;
 *  - demais casos (IP digitado, nome sem domínio, .internal/.local, Azure Blob): host interno e, em produção, todo
 *    host só se declarado em BPM_INTEGRATION_ALLOWED_HOSTS (não editável pela tela).
 * Redirecionamentos são desligados nas chamadas (não seguem para outro destino).
 */
final class TargetPolicy
{
    private const BLOCKED = ['metadata.google.internal', 'metadata', 'metadata.azure.com', 'instance-data', 'kubernetes.default', 'kubernetes.default.svc', 'localhost'];

    /** Nunca alcançáveis pelo host de uma conexão: "este host", loopback, link-local (metadata), IPv4 mapeado em IPv6. */
    private const NEVER = ['0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '100.100.100.200/32', '::/128', '::1/128', 'fe80::/10', '::ffff:0:0/96', 'fd00:ec2::254/128'];

    /**
     * @param  bool  $connection  URL de uma conexão do catálogo (o host pode ser declarado pela própria conexão)
     * @return 'platform'|'connection'|'public' declarado no ambiente, liberado pela conexão (rede interna) ou público
     *
     * @throws IntegrationUnavailable
     */
    public static function assertAllowed(string $url, bool $resolve = true, bool $connection = false): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = rtrim(strtolower((string) ($parts['host'] ?? '')), '.');
        if ($host === '' || ! in_array($scheme, ['https', 'http'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new IntegrationUnavailable('URL inválida (use https://host/caminho, sem usuário/senha na URL).', 'target_blocked');
        }
        $declared = self::isDeclared($host);
        if ($scheme === 'http' && ! $declared) {
            throw new IntegrationUnavailable('Somente https é permitido (http só para host declarado pela plataforma).', 'target_blocked');
        }
        if (in_array($host, self::BLOCKED, true) || str_ends_with($host, '.localhost')) {
            throw new IntegrationUnavailable('Destino não permitido.', 'target_blocked');
        }
        if ($declared) {
            return 'platform';
        }
        $literal = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ? trim($host, '[]') : null;
        if ($connection && $literal === null && self::connectionHostsEnabled()) {
            return self::connectionHost($host, $resolve);
        }
        if (app()->environment('production')) {
            throw new IntegrationUnavailable("Host $host não está declarado pela plataforma (BPM_INTEGRATION_ALLOWED_HOSTS).", 'target_blocked');
        }
        if (str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            throw new IntegrationUnavailable("Host interno $host não declarado pela plataforma (BPM_INTEGRATION_ALLOWED_HOSTS).", 'target_blocked');
        }
        $ips = $literal !== null ? [$literal] : ($resolve ? app(HostResolver::class)->ips($host) : []);
        if ($resolve && $ips === []) {
            throw new IntegrationUnavailable("Não foi possível resolver o host $host (DNS).", 'connection_failed');
        }
        foreach ($ips as $ip) {
            if (! HostPolicy::isPublicIp($ip)) {
                throw new IntegrationUnavailable(match (true) {
                    $connection && $literal !== null => "Use o nome do host (ex.: apidax.tmsa.ind.br) em vez do IP da rede interna $ip, ou peça à plataforma para declarar o IP em BPM_INTEGRATION_ALLOWED_HOSTS.",
                    $connection => "O host $host aponta para a rede interna ($ip) e nesta instância o acesso de visitante está ligado (qualquer pessoa entra como administrador): a conexão não libera hosts internos. Desligue o visitante (BPM_AUTH_DRIVER=entra ou BPM_DEMO_URL) ou peça à plataforma para declarar o host em BPM_INTEGRATION_ALLOWED_HOSTS.",
                    default => "O host $host aponta para a rede interna ($ip): ele precisa ser declarado pela plataforma em BPM_INTEGRATION_ALLOWED_HOSTS.",
                }, 'target_blocked');
            }
        }

        return 'public';
    }

    public static function isDeclared(string $host): bool
    {
        $host = rtrim(strtolower($host), '.');

        // teto global da plataforma; com a multiempresa ligada o tenant só alcança o que a política dele também permite
        return in_array($host, (array) config('bpm.integrations.allowed_hosts', []), true) && TenantIntegration::hostAllowed($host);
    }

    /** O host de uma conexão vale como declarado? Não onde o visitante entra (demonstração ou BPM_AUTH_DRIVER=dev). */
    public static function connectionHostsEnabled(): bool
    {
        return ! AuthMethods::demoEnabled();
    }

    /**
     * Host de uma conexão: nome com domínio que não aponta para loopback, link-local/metadata nem para a rede do
     * próprio servidor (postgres, flowable-rest, storage... da stack, alcançáveis também por nome.rede).
     *
     * @return 'connection'|'public'
     */
    private static function connectionHost(string $host, bool $resolve): string
    {
        if (str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            throw new IntegrationUnavailable("Host interno $host não declarado pela plataforma (BPM_INTEGRATION_ALLOWED_HOSTS).", 'target_blocked');
        }
        if (! str_contains($host, '.')) {
            throw new IntegrationUnavailable("Use o nome completo do host, com domínio (ex.: apidax.tmsa.ind.br): $host é um nome interno e só vale se a plataforma o declarar em BPM_INTEGRATION_ALLOWED_HOSTS.", 'target_blocked');
        }
        if (! $resolve) {
            return 'connection';
        }
        $resolver = app(HostResolver::class);
        $ips = $resolver->ips($host);
        if ($ips === []) {
            throw new IntegrationUnavailable("Não foi possível resolver o host $host (DNS).", 'connection_failed');
        }
        $internal = false;
        foreach ($ips as $ip) {
            if (IpUtils::checkIp($ip, self::NEVER)) {
                throw new IntegrationUnavailable("O host $host aponta para $ip (loopback, link-local ou metadata): destino não permitido.", 'target_blocked');
            }
            if (IpUtils::checkIp($ip, $resolver->ownNetworks())) {
                throw new IntegrationUnavailable("O host $host aponta para a rede do próprio servidor do BPM ($ip): só com declaração da plataforma em BPM_INTEGRATION_ALLOWED_HOSTS.", 'target_blocked');
            }
            $internal = $internal || ! HostPolicy::isPublicIp($ip);
        }

        return $internal ? 'connection' : 'public';
    }
}
