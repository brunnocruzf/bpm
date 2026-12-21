<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Support\ApiProblem;
use Illuminate\Support\Facades\Auth;

abstract class ApiController extends Controller
{
    protected function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    protected function requireRole(string ...$roles): void
    {
        if (! $this->user()->hasRole(...$roles)) {
            throw ApiProblem::forbidden();
        }
    }

    /** Fluxo do tipo esperado: a chave de um documento no editor executável (e o inverso) é 404 (N37). */
    protected function findCatalog(string $key, string $kind = ProcessCatalog::KIND_PROCESS): ProcessCatalog
    {
        $catalog = ProcessCatalog::where('key', $key)->where('kind', $kind)->first() ?? throw ApiProblem::notFound($kind === ProcessCatalog::KIND_DOCUMENTATION ? 'Documento não encontrado.' : 'Fluxo não encontrado.');
        $catalog->assertVisibleTo($this->user()); // exemplo do tour: só o dono (ADR-0031)

        return $catalog;
    }

    protected function findVersion(ProcessCatalog $catalog, int|string $version): ProcessDefinitionVersion
    {
        return ProcessDefinitionVersion::where('catalog_id', $catalog->id)->where('version', (int) $version)->where('status', '!=', ProcessDefinitionVersion::STATUS_TEST)->first()
            ?? throw ApiProblem::notFound('Versão não encontrada.');
    }

    /** Tipo esperado pelos controladores que são compartilhados entre fluxo executável e documentação. */
    protected function catalogKind(): string
    {
        return ProcessCatalog::KIND_PROCESS;
    }

    protected function canReadDefinitions(): bool
    {
        return $this->user()->hasRole('designer', 'publisher', 'admin', 'auditor');
    }
}
