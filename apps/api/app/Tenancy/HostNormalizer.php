<?php

namespace App\Tenancy;

/**
 * Normaliza o nome de host antes de qualquer resolução de tenant: minúsculas, sem porta, sem ponto final, IDN em punycode.
 * Devolve null para host malformado. A comparação com tenant_domain é sempre por IGUALDADE do valor normalizado,
 * nunca por sufixo (str_ends_with aceitaria "bpm.tmsa.ind.br.atacante.com").
 */
final class HostNormalizer
{
    public static function normalize(?string $host): ?string
    {
        if ($host === null) {
            return null;
        }
        $host = strtolower(trim($host));
        if ($host === '' || preg_match('/[\s\/\\\\@?#%]/', $host) === 1) {
            return null;
        }

        // IPv6 literal não é nome de tenant
        if (str_starts_with($host, '[')) {
            return null;
        }
        // remove a porta (um único ":")
        if (substr_count($host, ':') === 1) {
            [$host, $port] = explode(':', $host, 2);
            if ($port === '' || ! ctype_digit($port) || (int) $port > 65535) {
                return null;
            }
        } elseif (str_contains($host, ':')) {
            return null;
        }

        $host = rtrim($host, '.');
        if ($host === '' || str_contains($host, '..')) {
            return null;
        }

        if (preg_match('/[^\x20-\x7e]/', $host) === 1) {
            if (! function_exists('idn_to_ascii')) {
                return null;
            }
            $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) {
                return null;
            }
            $host = strtolower($ascii);
        }

        if (strlen($host) > 253) {
            return null;
        }
        foreach (explode('.', $host) as $label) {
            if ($label === '' || strlen($label) > 63 || preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $label) !== 1) {
                return null;
            }
        }

        return $host;
    }
}
