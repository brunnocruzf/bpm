<?php

namespace App\Tenancy;

/**
 * Guardas de boot da multiempresa (roadmap, seção 7). Puro: recebe a configuração e os fatos já levantados e devolve as
 * violações; quem chama decide recusar o boot. Falha fechada: na dúvida, não liga.
 */
final class BootGuard
{
    /**
     * @param  bool  $dataFoundationReady  todas as tabelas de negócio têm tenant_id preenchido e NOT NULL (Fase 2)
     * @param  bool  $rlsEnforced  RLS forçado nas tabelas e papel da aplicação sem BYPASSRLS (Fase 2)
     * @param  int|null  $activeTenants  nº de tenants não arquivados; null = tabela ainda não existe ou banco indisponível
     * @param  bool|null  $legacyTenantExists  o tenant de BPM_TENANT_LEGACY_KEY está cadastrado; null = desconhecido
     * @return list<string>
     */
    public static function violations(
        TenancyConfig $config,
        bool $dataFoundationReady,
        bool $rlsEnforced,
        ?int $activeTenants,
        ?bool $legacyTenantExists,
    ): array {
        $violations = [];

        if ($config->enabled) {
            // G4: linha sem dono é vazamento em potencial. Vale o que o banco tem hoje (DataFoundation), não uma promessa.
            if (! $dataFoundationReady) {
                $violations[] = 'G4: há tabela de negócio sem tenant_id obrigatório e sem DEFAULT (rode as migrations e confira com bpm:tenancy status). Mantenha BPM_MULTI_TENANT_ENABLED=false.';
            }
            // G5
            if ($config->baseDomain === '') {
                $violations[] = 'G5: BPM_TENANT_BASE_DOMAIN vazio; a resolução por host não tem como validar o Host.';
            }
            // G6
            if ($config->strategy === 'shared+rls' && ! $rlsEnforced) {
                $violations[] = 'G6: a estratégia shared+rls exige RLS forçado e papel da aplicação sem BYPASSRLS, o que ainda não está ativo.';
            }
            // G7
            if ($config->trustsAnyProxy()) {
                $violations[] = 'G7: BPM_TRUSTED_PROXIES em "*" com multiempresa ligada permite forjar o Host. Informe a faixa do ingress.';
            }

            return $violations;
        }

        // Desligada: o tenant legado recebe todo o tráfego. Só vale quando a chave de legado foi informada.
        if ($config->legacyKey !== '') {
            // G2
            if ($activeTenants !== null && $activeTenants > 1) {
                $violations[] = 'G2: BPM_MULTI_TENANT_ENABLED=false com mais de um tenant ativo entregaria os dados de todos ao tenant legado.';
            }
            // G3
            if ($legacyTenantExists === false) {
                $violations[] = 'G3: BPM_TENANT_LEGACY_KEY não corresponde a um tenant cadastrado (rode bpm:tenancy:bootstrap).';
            }
        }

        return $violations;
    }
}
