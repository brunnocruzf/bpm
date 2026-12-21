<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\DraftEditLocks;
use App\FlowDoc\FlowDocRevisionService;
use App\FlowDoc\FlowDocService;
use App\Models\ProcessCatalog;
use App\Reports\NativeReportRenderer;
use App\Reports\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Revisões, comparação e PDF (texto) dos fluxos de documentação (N37, Back-end 2). */
class FlowDocRevisionController extends ApiController
{
    public function __construct(
        private readonly FlowDocRevisionService $revisions,
        private readonly FlowDocService $docs,
        private readonly DraftEditLocks $locks,
    ) {}

    public function current(string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);

        return response()->json($this->revisions->current($catalog, $this->user()));
    }

    public function index(string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);

        return response()->json($this->revisions->index($catalog, $this->user()));
    }

    public function show(string $key, int $number): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);

        return response()->json($this->revisions->show($catalog, $number, $this->user()));
    }

    public function store(Request $request, string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $version = $this->findVersion($catalog, 1);
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:120'],
            'reviewer' => ['required', 'array'],
            'reviewer.type' => ['required', Rule::in(['user', 'group'])],
            'reviewer.id' => ['required', 'string', 'max:80'],
        ], [
            'title.required' => 'Informe um título para a revisão.',
            'title.string' => 'Informe um título válido para a revisão.',
            'title.min' => 'O título da revisão precisa ter pelo menos 3 caracteres.',
            'title.max' => 'O título da revisão pode ter no máximo 120 caracteres.',
            'reviewer.required' => 'Escolha quem vai revisar este documento.',
            'reviewer.array' => 'Escolha quem vai revisar este documento.',
            'reviewer.type.required' => 'O revisor deve ser uma pessoa ou um grupo.',
            'reviewer.type.in' => 'O revisor deve ser uma pessoa ou um grupo.',
            'reviewer.id.required' => 'Escolha um revisor válido.',
            'reviewer.id.string' => 'Escolha um revisor válido.',
            'reviewer.id.max' => 'Escolha um revisor válido.',
        ]);
        $revision = $this->revisions->create($catalog, $version, $data, $this->user(), DraftEditLockController::sessionHeader($request));

        return response()->json([
            'revision' => $this->revisions->presentRevision($revision),
            'flow' => $this->flowItem($catalog->fresh()),
        ], 201);
    }

    public function approve(Request $request, string $key, int $number): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $version = $this->findVersion($catalog, 1);
        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:500'],
        ], [
            'comment.string' => 'Não foi possível ler o comentário. Recarregue a página e tente de novo.',
            'comment.max' => 'O comentário pode ter no máximo 500 caracteres.',
        ]);
        $revision = $this->revisions->approve($catalog, $version, $number, $data['comment'] ?? null, $this->user());

        return response()->json([
            'revision' => $this->revisions->presentRevision($revision),
            'flow' => $this->flowItem($catalog->fresh()),
        ]);
    }

    public function returnRevision(Request $request, string $key, int $number): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $version = $this->findVersion($catalog, 1);
        $data = $request->validate([
            'comment' => ['required', 'string', 'min:1', 'max:1000'],
        ], [
            'comment.required' => 'Informe o comentário explicando o que precisa ser ajustado.',
            'comment.min' => 'Informe o comentário explicando o que precisa ser ajustado.',
            'comment.string' => 'Não foi possível ler o comentário. Recarregue a página e tente de novo.',
            'comment.max' => 'O comentário pode ter no máximo 1000 caracteres.',
        ]);
        $revision = $this->revisions->returnRevision($catalog, $version, $number, (string) $data['comment'], $this->user());

        return response()->json([
            'revision' => $this->revisions->presentRevision($revision),
            'flow' => $this->flowItem($catalog->fresh()),
        ]);
    }

    public function withdraw(string $key, int $number): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $version = $this->findVersion($catalog, 1);
        $revision = $this->revisions->withdraw($catalog, $version, $number, $this->user());

        return response()->json([
            'revision' => $this->revisions->presentRevision($revision),
            'flow' => $this->flowItem($catalog->fresh()),
        ]);
    }

    public function draftFromRevision(Request $request, string $key, int $number): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $version = $this->findVersion($catalog, 1);

        return response()->json($this->revisions->draftFromRevision(
            $catalog,
            $version,
            $number,
            $this->user(),
            DraftEditLockController::sessionHeader($request),
        ));
    }

    public function compare(Request $request, string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $version = $this->findVersion($catalog, 1);
        $sideMessage = 'Informe a revisão vigente, o rascunho ou o número de uma revisão.';
        $data = $request->validate([
            'from' => ['required', 'string', 'max:20'],
            'to' => ['required', 'string', 'max:20'],
        ], [
            'from.required' => $sideMessage,
            'from.string' => $sideMessage,
            'from.max' => $sideMessage,
            'to.required' => $sideMessage,
            'to.string' => $sideMessage,
            'to.max' => $sideMessage,
        ]);

        return response()->json($this->revisions->compare($catalog, $version, $data['from'], $data['to'], $this->user()));
    }

    public function pdf(Request $request, string $key, ReportService $reports, NativeReportRenderer $renderer): Response
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $version = $this->findVersion($catalog, 1);
        $revMessage = 'Informe a revisão vigente, o rascunho ou o número de uma revisão.';
        $data = $request->validate([
            'revision' => ['nullable', 'string', 'max:20'],
        ], [
            'revision.string' => $revMessage,
            'revision.max' => $revMessage,
        ]);
        $token = (string) ($data['revision'] ?? 'current');
        $doc = $this->revisions->buildPdf($catalog, $version, $token, $this->user());
        $artifact = $renderer->render($doc, 'pdf', null, $reports->branding($this->user()));

        return response($artifact->bytes, 200, [
            'Content-Type' => $artifact->contentType,
            'Content-Disposition' => 'attachment; filename="'.$doc->fileName.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string,mixed> */
    private function flowItem(ProcessCatalog $catalog): array
    {
        $user = $this->user();
        $editing = $this->locks->draftEditors([$catalog->id], $user)[$catalog->id] ?? null;
        $pinned = DB::table('user_pinned_flows')->where('user_id', $user->id)->where('catalog_id', $catalog->id)->exists();

        return $this->docs->item($catalog, $user, editing: $editing, pinned: $pinned);
    }
}
