<?php

namespace App\Http\Controllers\Api\V1;

use App\Ai\AiAgentService;
use App\Models\ProcessDefinitionVersion;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Agente de BPMN no editor (ADR-0030, F2): disponibilidade, conversas, aplicar e descartar. Só o autor vê a própria conversa. */
class AiAgentController extends ApiController
{
    public function __construct(private readonly AiAgentService $agent) {}

    private function version(string $key, string $v): ProcessDefinitionVersion
    {
        $this->requireRole('designer', 'admin');

        return $this->findVersion($this->findCatalog($key), $v);
    }

    public function availability(string $key, string $v): JsonResponse
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }

        return response()->json($this->agent->availability($this->findVersion($this->findCatalog($key), $v), $this->user()));
    }

    /** Disponibilidade antes de existir um rascunho (diálogo "Criar novo fluxo"): só os motivos que não dependem dele. */
    public function generalAvailability(): JsonResponse
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }

        return response()->json($this->agent->generalAvailability($this->user()));
    }

    public function consent(): JsonResponse
    {
        $at = $this->agent->consentAt($this->user());

        return response()->json(['accepted' => $at !== null, 'acceptedAt' => $at]);
    }

    public function accept(): Response
    {
        $this->agent->accept($this->user());

        return response()->noContent();
    }

    public function preferences(): JsonResponse
    {
        $this->requireRole('designer', 'admin');

        return response()->json(['autoApply' => $this->agent->autoApplyPreference($this->user()), 'organizationApplyMode' => $this->agent->organizationApplyMode()]);
    }

    public function savePreferences(Request $request): JsonResponse
    {
        $this->requireRole('designer', 'admin');
        $data = $request->validate(['autoApply' => ['required', 'string', 'in:organization,never']]);
        $this->agent->saveAutoApplyPreference($this->user(), $data['autoApply']);

        return response()->json(['autoApply' => $data['autoApply'], 'organizationApplyMode' => $this->agent->organizationApplyMode()]);
    }

    public function index(string $key, string $v): JsonResponse
    {
        $version = $this->version($key, $v);

        return response()->json(['data' => array_map(fn ($c) => $this->agent->present($c), $this->agent->list($version, $this->user()))]);
    }

    public function store(Request $request, string $key, string $v): JsonResponse
    {
        $version = $this->version($key, $v);
        $data = $request->validate([
            'prompt' => ['required', 'string', 'max:20000'],
            'regenerateConversationId' => ['nullable', 'uuid'],
            'adjustmentToConversationId' => ['nullable', 'uuid'],
            'origin' => ['sometimes', 'string', 'in:editor,new_flow'],
            'confirmPersonalData' => ['sometimes', 'boolean'],
            'threadId' => ['nullable', 'uuid'],
            'mode' => ['sometimes', 'string', 'in:ask,explain'],
            'focus' => ['nullable', 'array:stageKey,fieldKey,routeFrom,routeTo'],
            'focus.*' => ['required', 'string', 'max:255'],
        ]);
        $conversation = $this->agent->create(
            $version, $this->user(), DraftEditLockController::sessionHeader($request), $data['prompt'],
            $data['adjustmentToConversationId'] ?? null, $data['regenerateConversationId'] ?? null,
            $data['origin'] ?? 'editor', (bool) ($data['confirmPersonalData'] ?? false),
            $data['threadId'] ?? null, $data['mode'] ?? 'ask', $data['focus'] ?? [],
        );

        return response()->json($this->agent->present($conversation), 202);
    }

    public function show(string $key, string $v, string $id): JsonResponse
    {
        $version = $this->version($key, $v);

        return response()->json($this->agent->present($this->agent->find($version, $this->user(), $id)));
    }

    public function cancel(string $key, string $v, string $id): Response
    {
        $this->agent->cancel($this->version($key, $v), $this->user(), $id);

        return response()->noContent();
    }

    public function apply(Request $request, string $key, string $v, string $id): JsonResponse
    {
        $version = $this->version($key, $v);
        $data = $request->validate(['selectedItemIds' => ['required', 'array', 'min:1', 'max:50'], 'selectedItemIds.*' => ['required', 'string', 'max:20', 'distinct']]);

        return response()->json($this->agent->apply($version, $this->user(), DraftEditLockController::sessionHeader($request), $id, array_values($data['selectedItemIds'])));
    }

    public function discard(string $key, string $v, string $id): Response
    {
        $this->agent->discard($this->version($key, $v), $this->user(), $id);

        return response()->noContent();
    }
}
