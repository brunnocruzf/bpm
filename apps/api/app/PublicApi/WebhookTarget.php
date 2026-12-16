<?php

namespace App\PublicApi;

use App\Integrations\IntegrationUnavailable;
use App\Integrations\Rest\HostResolver;
use App\Integrations\Rest\TargetPolicy;
use App\Mail\HostPolicy;
use App\Support\ApiProblem;
use Symfony\Component\HttpFoundation\IpUtils;

final class WebhookTarget
{
    public function __construct(private readonly HostResolver $dns) {}

    public function resolve(string $url): string
    {
        try {
            TargetPolicy::assertAllowed($url, resolve: false);
        } catch (IntegrationUnavailable) {
            throw $this->blocked();
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https'
            || ! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}\z/i', $host)
            || (parse_url($url, PHP_URL_PORT) ?? 443) !== 443
            || parse_url($url, PHP_URL_FRAGMENT) !== null
            || parse_url($url, PHP_URL_QUERY) !== null
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw $this->blocked();
        }
        $ips = $this->dns->ips($host);
        if ($ips === []) {
            throw $this->blocked();
        }
        $ownNetworks = $this->dns->ownNetworks();
        foreach ($ips as $ip) {
            if (! $this->isGlobal($ip) || ! HostPolicy::isPublicIp($ip)
                || IpUtils::checkIp($ip, [...$ownNetworks, '::ffff:0:0/96', '64:ff9b::/96', '2002::/16', '2001::/32'])) {
                throw $this->blocked();
            }
        }
        $ip = $ips[0];

        return $host.':443:'.(str_contains($ip, ':') ? '['.$ip.']' : $ip);
    }

    private function isGlobal(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === $ip;
    }

    private function blocked(): ApiProblem
    {
        return ApiProblem::validation(['url' => ['Use um domínio HTTPS público e permitido, sem credenciais, query ou fragmento.']]);
    }
}
