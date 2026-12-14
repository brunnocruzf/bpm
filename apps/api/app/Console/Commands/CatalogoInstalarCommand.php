<?php

namespace App\Console\Commands;

use App\Audit\AuditContext;
use App\Models\ProcessCatalog;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Database\Seeders\Blueprints\CatalogoCorporativo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Instala (ou atualiza) o catálogo de 15 fluxos corporativos reutilizáveis em UM tenant. Idempotente: fluxo já instalado e
 * sem mudança no blueprint é mantido; com mudança, publica nova versão (instâncias abertas seguem na antiga). Sempre dentro
 * do contexto do tenant informado: nenhum outro tenant é lido nem alterado.
 *
 *   bpm:catalogo:instalar --tenant=dinamize --dry-run   mostra o que seria criado ou atualizado, sem gravar
 *   bpm:catalogo:instalar --tenant=dinamize             instala
 */
class CatalogoInstalarCommand extends Command
{
    protected $signature = 'bpm:catalogo:instalar
        {--tenant= : slug do tenant que recebe o catálogo (obrigatório)}
        {--dry-run : só lista o que seria criado; não grava nada}';

    protected $description = 'Instala o catálogo de fluxos corporativos reutilizáveis (grupos e 15 fluxos publicados) em um tenant';

    private const ACTOR = 'console (bpm:catalogo:instalar)';

    public function handle(TenantContext $context): int
    {
        $slug = strtolower(trim((string) $this->option('tenant')));
        if ($slug === '') {
            $this->error('Informe o tenant: --tenant=<slug>.');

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

        if ($this->option('dry-run')) {
            $existentes = $context->runAs($tenant, fn () => ProcessCatalog::query()->pluck('key')->all());
            foreach (CatalogoCorporativo::specs() as $spec) {
                $this->line(sprintf('%-34s %s', $spec['key'], in_array($spec['key'], $existentes, true) ? 'já existe (atualiza só se o blueprint mudou)' : 'será criado e publicado'));
            }
            $this->info('Simulação: nada foi gravado.');

            return self::SUCCESS;
        }

        $installed = AuditContext::as(self::ACTOR, fn () => $context->runAs($tenant, fn () => CatalogoCorporativo::install()));
        if ($installed === []) {
            $this->warn('Grupos criados, mas o tenant não tem usuário para registrar a autoria dos fluxos: crie o primeiro administrador do tenant e rode de novo.');

            return self::SUCCESS;
        }

        $context->runAs($tenant, function () use ($installed) {
            foreach ($installed as $catalog) {
                $version = $catalog->latestVersion();
                $this->line(sprintf('%-34s v%d  %s', $catalog->key, $version?->version, $version?->status));
            }
        });
        $this->info(count($installed).' fluxos verificados no tenant "'.$slug.'". Associe os grupos aos membros em Administração → Grupos.');

        return self::SUCCESS;
    }
}
