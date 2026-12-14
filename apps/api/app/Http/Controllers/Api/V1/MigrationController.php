<?php

namespace App\Http\Controllers\Api\V1;

use App\Migration\InstanceMigrations;
use App\Migration\MigrationCheck;
use App\Models\InstanceMigration;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;

/** N14: compatibilidade da versão nova com as solicitações em andamento, relatório da migração e desfazer. */
class MigrationController extends ApiController
{
    public function __construct(private readonly MigrationCheck $check, private readonly InstanceMigrations $migrations) {}

    /** Resumo para o diálogo Publicar: compatível ou não, os motivos e quantas solicitações estão em andamento. */
    public function check(string $key, string $v): JsonResponse
    {
        abort_unless($this->canReadDefinitions(), 403);
        $catalog = $this->findCatalog($key);

        return response()->json($this->check->for($catalog, $this->findVersion($catalog, $v)));
    }

    public function index(string $key): JsonResponse
    {
        abort_unless($this->canReadDefinitions(), 403);
        $catalog = $this->findCatalog($key);

        return response()->json(['data' => InstanceMigration::where('catalog_id', $catalog->id)->orderByDesc('created_at')->get()->map(fn (InstanceMigration $m) => $this->migrations->present($m, false))->all()]);
    }

    public function show(string $key, string $id): JsonResponse
    {
        abort_unless($this->canReadDefinitions(), 403);

        return response()->json($this->migrations->present($this->find($key, $id)));
    }

    public function undo(string $key, string $id): JsonResponse
    {
        $this->requireRole('publisher', 'admin');
        $migration = $this->migrations->undo($this->find($key, $id), $this->user());

        return response()->json($this->migrations->present($migration));
    }

    public function retry(string $key, string $id): JsonResponse
    {
        $this->requireRole('publisher', 'admin');
        $migration = $this->migrations->retryFailed($this->find($key, $id));
        AuditLogger::record('migration.retried', 'instance_migration', $migration->id, ['toVersion' => $migration->to_version], null, $this->user());

        return response()->json($this->migrations->present($migration), 202);
    }

    private function find(string $key, string $id): InstanceMigration
    {
        $catalog = $this->findCatalog($key);

        return InstanceMigration::where('catalog_id', $catalog->id)->whereKey($id)->first() ?? throw ApiProblem::notFound('Migração não encontrada.');
    }
}
