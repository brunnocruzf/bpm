<?php

namespace App\Integrations\Rest;

/**
 * DNS e redes do próprio servidor para a política de destino (TargetPolicy). Fica numa classe à parte para os testes
 * trocarem resolução e rotas sem rede de verdade.
 */
class HostResolver
{
    /** @var list<string>|null */
    private ?array $own = null;

    /** @return list<string> endereços A/AAAA do host */
    public function ips(string $host): array
    {
        $ips = [];
        foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $r) {
            if (! empty($r['ip'])) {
                $ips[] = (string) $r['ip'];
            }
            if (! empty($r['ipv6'])) {
                $ips[] = (string) $r['ipv6'];
            }
        }

        return $ips ?: (($v4 = gethostbyname($host)) !== $host ? [$v4] : []);
    }

    /**
     * Redes IPv4 ligadas diretamente ao servidor. No Docker são as redes da stack (postgres, flowable-rest, storage...),
     * lidas da tabela de rotas do Linux: rota sem gateway. Fora do Linux, nenhuma.
     *
     * @return list<string> CIDRs
     */
    public function ownNetworks(): array
    {
        if ($this->own !== null) {
            return $this->own;
        }
        $this->own = [];
        $lines = @file('/proc/net/route', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach (array_slice($lines, 1) as $line) {
            // Iface Destination Gateway Flags RefCnt Use Metric Mask ... (hexadecimal, bytes na ordem do host)
            [, $dest, $gateway, , , , , $mask] = array_pad(preg_split('/\s+/', trim($line)) ?: [], 8, '');
            if ($gateway !== '00000000' || $dest === '00000000' || ! preg_match('/^[0-9A-Fa-f]{16}$/', $dest.$mask)) {
                continue;
            }
            $this->own[] = (string) inet_ntop(strrev((string) hex2bin($dest))).'/'.substr_count(decbin((int) hexdec($mask)), '1');
        }

        return $this->own;
    }
}
