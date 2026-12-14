<?php

namespace Tests\Support;

use App\Integrations\Rest\HostResolver;

/** DNS e redes do servidor em memória para a política de destino: nenhum teste depende da rede de verdade. */
class FakeDns extends HostResolver
{
    /**
     * @param  array<string,list<string>>  $hosts  host => IPs
     * @param  list<string>  $networks  redes da stack (CIDR), como as do Docker
     */
    public function __construct(private readonly array $hosts = [], private readonly array $networks = []) {}

    public function ips(string $host): array
    {
        return $this->hosts[$host] ?? [];
    }

    public function ownNetworks(): array
    {
        return $this->networks;
    }
}
