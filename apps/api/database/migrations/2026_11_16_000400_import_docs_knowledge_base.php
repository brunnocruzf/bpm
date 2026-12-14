<?php

use App\Docs\DocsImporter;
use Illuminate\Database\Migrations\Migration;

/**
 * Carga inicial da Base de conhecimento a partir de apps/api/resources/docs (idempotente; nunca sobrescreve página editada).
 * Nos testes a importação não roda (ela é exercitada pelos testes próprios); depois, `php artisan docs:import` repete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }
        app(DocsImporter::class)->run();
    }

    public function down(): void
    {
        // O conteúdo pode ter sido editado; remoção é feita pela aplicação, nunca pelo rollback da migration.
    }
};
