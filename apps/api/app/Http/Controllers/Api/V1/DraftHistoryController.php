<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\DraftEditLocks;
use App\Flow\FlowPresenter;
use App\Flow\History\DraftHistory;
use App\Flow\History\HistoryReader;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessDefinitionVersion;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Histórico de alterações do rascunho, desfazer e "voltar a este ponto" (ADR-0024, fase B). */
class DraftHistoryController extends ApiController
{
    public function __construct(
        protected readonly HistoryReader $reader,
        protected readonly DraftHistory $history,
        protected readonly DraftEditLocks $locks,
    ) {}

    /** Ler: mesma permissão de `show`; nunca é bloqueado pela edição de outra pessoa. */
    protected function readable(string $key, string $v): ProcessDefinitionVersion
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }

        return $this->findVersion($this->findCatalog($key, $this->catalogKind()), $v);
    }

    /** Desfazer e voltar: papel de edição e a edição exclusiva da aba. */
    protected function writable(Request $request, string $key, string $v): ProcessDefinitionVersion
    {
        $this->requireRole('designer', 'admin');
        $version = $this->findVersion($this->findCatalog($key, $this->catalogKind()), $v);
        if ($version->isDraft()) {
            $this->locks->assertHolder($version, $this->user(), DraftEditLockController::sessionHeader($request));
        }

        return $version;
    }

    private function event(ProcessDefinitionVersion $version, string $id): DefinitionVersionEvent
    {
        return DefinitionVersionEvent::where('definition_version_id', $version->id)->whereKey($id)->first() ?? throw ApiProblem::notFound('Alteração não encontrada.');
    }

    public function index(Request $request, string $key, string $v): JsonResponse
    {
        $version = $this->readable($key, $v);
        $filters = $request->validate([
            'area' => ['nullable', 'in:stage,form,diagram,doc,elems,edit,history,agent'],
            'userId' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string', 'max:20'],
        ]);

        return response()->json($this->reader->page($version, $filters));
    }

    public function show(string $key, string $v, string $id): JsonResponse
    {
        $version = $this->readable($key, $v);

        return response()->json($this->reader->detail($version, $this->event($version, $id)));
    }

    public function undoState(string $key, string $v): JsonResponse
    {
        return response()->json($this->reader->undoState($this->readable($key, $v), $this->user()));
    }

    public function restorePreview(string $key, string $v, string $id): JsonResponse
    {
        $version = $this->readable($key, $v);

        return response()->json($this->reader->restorePreview($version, $this->event($version, $id), $this->user()));
    }

    public function undo(Request $request, string $key, string $v, string $id): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $event = $this->history->undo($version, $this->user(), $id);

        return $this->result($version, $event);
    }

    public function restore(Request $request, string $key, string $v, string $id): JsonResponse
    {
        $version = $this->writable($request, $key, $v);
        $event = $this->history->restore($version, $this->user(), $id);

        return $this->result($version, $event);
    }

    private function result(ProcessDefinitionVersion $version, DefinitionVersionEvent $event): JsonResponse
    {
        $fresh = $version->fresh();

        return response()->json([
            'version' => [...FlowPresenter::version($fresh)],
            'event' => $this->reader->item($event, $this->reader->light($fresh), $fresh->isDraft()),
            'undoState' => $this->reader->undoState($fresh, $this->user()),
        ]);
    }
}
