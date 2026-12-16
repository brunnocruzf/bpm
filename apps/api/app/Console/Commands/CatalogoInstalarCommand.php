<?php

namespace App\Console\Commands;

use Database\Seeders\Blueprints\CatalogoCorporativo;
use Illuminate\Console\Command;

/**
 * Instala (ou atualiza) o catálogo de 15 fluxos corporativos reutilizáveis em uma base existente. Idempotente: fluxo já
 * instalado e sem mudança no blueprint é mantido; com mudança, publica nova versão (instâncias abertas seguem na antiga).
 * Só roda nas organizações de CatalogoCorporativo::ORGANIZATIONS, salvo --force.
 */
class CatalogoInstalarCommand extends Command
{
    protected $signature = 'bpm:catalogo:instalar {--force : Instala mesmo fora das organizações do catálogo (BPM_ORGANIZATION_KEY)}';

    protected $description = 'Instala o catálogo de fluxos corporativos reutilizáveis (grupos e 15 fluxos publicados)';

    public function handle(): int
    {
        if (! CatalogoCorporativo::enabled() && ! $this->option('force')) {
            $this->error('A organização "'.config('bpm.organization.key').'" não usa o catálogo (permitidas: '.implode(', ', CatalogoCorporativo::ORGANIZATIONS).'). Use --force para instalar mesmo assim.');

            return self::FAILURE;
        }

        $installed = CatalogoCorporativo::install();
        if ($installed === []) {
            $this->warn('Grupos criados, mas não há usuário para registrar a autoria dos fluxos; crie o SuperAdmin ou um designer e rode de novo.');

            return self::SUCCESS;
        }

        foreach ($installed as $catalog) {
            $version = $catalog->latestVersion();
            $this->line(sprintf('%-34s v%d  %s', $catalog->key, $version?->version, $version?->status));
        }
        $this->info(count($installed).' fluxos verificados. Associe os grupos aos grupos do Entra/membros em Administração → Grupos.');

        return self::SUCCESS;
    }
}
