<?php

namespace App\Console\Commands;

use App\Docs\DocsImporter;
use Illuminate\Console\Command;

class DocsImportCommand extends Command
{
    protected $signature = 'docs:import {--reset= : documentacao/pagina — volta a página para a versão 1 do repositório (só em ambiente local)}';

    protected $description = 'Importa os guias de apps/api/resources/docs para a Base de conhecimento (idempotente; nunca sobrescreve página editada)';

    public function handle(DocsImporter $importer): int
    {
        $reset = $this->option('reset') ?: null;
        if ($reset !== null && ! app()->environment('local', 'testing')) {
            $this->error('--reset descarta as versões e rascunhos da página e só roda em ambiente local.');

            return self::FAILURE;
        }
        $stats = $importer->run($reset);
        $this->info("Documentações novas: {$stats['collections']} · páginas criadas: {$stats['created']} · atualizadas (ainda na v1): {$stats['updated']} · mantidas (editadas): {$stats['kept']} · imagens: {$stats['images']}".($reset !== null ? " · restauradas na v1: {$stats['reset']}" : ''));
        foreach ($stats['warnings'] as $warning) {
            $this->warn($warning);
        }

        return $stats['warnings'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
