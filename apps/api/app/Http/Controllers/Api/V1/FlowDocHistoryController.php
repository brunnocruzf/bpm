<?php

namespace App\Http\Controllers\Api\V1;

use App\FlowDoc\FlowDocAccess;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Histórico, Desfazer e voltar a um ponto do rascunho de documentação. */
class FlowDocHistoryController extends DraftHistoryController
{
    protected function catalogKind(): string
    {
        return ProcessCatalog::KIND_DOCUMENTATION;
    }

    protected function readable(string $key, string $v): ProcessDefinitionVersion
    {
        $catalog = $this->findCatalog($key, $this->catalogKind());
        app(FlowDocAccess::class)->assertCanSeeDraft($this->user(), $catalog);

        return $this->findVersion($catalog, $v);
    }

    protected function writable(Request $request, string $key, string $v): ProcessDefinitionVersion
    {
        $catalog = $this->findCatalog($key, $this->catalogKind());
        app(FlowDocAccess::class)->assertCanEdit($this->user(), $catalog);
        $version = $this->findVersion($catalog, $v);
        if ($version->isDraft()) {
            $this->locks->assertHolder($version, $this->user(), DraftEditLockController::sessionHeader($request));
        }

        return $version;
    }

    // Adaptações explícitas: o documento tem uma única versão, e a rota não expõe esse número.
    public function showDoc(string $key, string $id): JsonResponse
    {
        return parent::show($key, '1', $id);
    }

    public function restorePreviewDoc(string $key, string $id): JsonResponse
    {
        return parent::restorePreview($key, '1', $id);
    }

    public function undoDoc(Request $request, string $key, string $id): JsonResponse
    {
        return parent::undo($request, $key, '1', $id);
    }

    public function restoreDoc(Request $request, string $key, string $id): JsonResponse
    {
        return parent::restore($request, $key, '1', $id);
    }
}
