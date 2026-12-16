<?php

namespace App\Console\Commands;

use App\Docs\DocsImporter;
use App\Models\Tenant;
use App\Tenancy\TenantConfig;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Importa os guias do repositório para a Base de conhecimento. A base é dado de tenant: com a multiempresa ligada,
 * a importação roda dentro do contexto do tenant informado (--tenant=<slug>) e não lê nem altera os demais. Desligada,
 * o comando vale para a instância inteira (as páginas nascem no tenant legado), como antes.
 *
 *   docs:import --tenant=demo                     importa para o tenant informado
 *   docs:import --tenant=demo --reset=agente-ia/visao-geral   volta essa página à versão 1 (só em ambiente local)
 */
class DocsImportCommand extends Command
{
    protected $signature = 'docs:import
        {--tenant= : slug do tenant que recebe a importação (obrigatório com a multiempresa ligada)}
        {--reset= : documentacao/pagina — volta a página para a versão 1 do repositório (só em ambiente local)}';

    protected $description = 'Importa os guias de apps/api/resources/docs para a Base de conhecimento (idempotente; nunca sobrescreve página editada)';

    public function handle(DocsImporter $importer, TenantContext $context): int
    {
        $reset = $this->option('reset') ?: null;
        if ($reset !== null && ! app()->environment('local', 'testing')) {
            $this->error('--reset descarta as versões e rascunhos da página e só roda em ambiente local.');

            return self::FAILURE;
        }

        // FQCN no ponto de chamada: com o import no topo a resolução falhou neste ambiente de execução
        // (o mesmo arquivo funciona por reflexão, mas o artisan resolveu TenancyConfig no namespace local).
        if (! \App\Tenancy\TenancyConfig::fromConfig()->enabled) {
            return $this->import($importer, $reset);
        }

        $slug = strtolower(trim((string) $this->option('tenant')));
        if ($slug === '') {
            $this->error('A Base de conhecimento é dado de tenant: informe --tenant=<slug>.');

            return self::FAILURE;
        }
        $tenant = Schema::hasTable('tenant') ? Tenant::query()->whereRaw('lower(slug) = ?', [$slug])->first() : null;
        if ($tenant === null) {
            $this->error("Tenant \"$slug\" não encontrado.");

            return self::FAILURE;
        }
        if (! $tenant->isActive()) {
            $this->error("Tenant \"$slug\" não está ativo (status: {$tenant->status}).");

            return self::FAILURE;
        }

        return $context->runAs($tenant, fn () => $this->import($importer, $reset));
    }

    private function import(DocsImporter $importer, ?string $reset): int
    {
        $stats = $importer->run($reset);
        $this->info("Documentações novas: {$stats['collections']} · páginas criadas: {$stats['created']} · atualizadas (ainda na v1): {$stats['updated']} · mantidas (editadas): {$stats['kept']} · imagens: {$stats['images']}".($reset !== null ? " · restauradas na v1: {$stats['reset']}" : ''));
        foreach ($stats['warnings'] as $warning) {
            $this->warn($warning);
        }

        return $stats['warnings'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
