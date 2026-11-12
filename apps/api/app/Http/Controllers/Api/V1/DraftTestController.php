<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\DraftTestPresenter;
use App\Flow\DraftTestService;
use App\Models\DraftTest;
use App\Models\NotificationMessage;
use App\Models\ProcessDefinitionVersion;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** "Testar rascunho": executar o rascunho salvo de verdade, isolado da versão publicada. */
class DraftTestController extends ApiController
{
    public function __construct(private readonly DraftTestService $tests) {}

    private function draft(string $key, string $v): ProcessDefinitionVersion
    {
        if (! DraftTestService::canTest($this->user())) {
            throw new ApiProblem(403, 'Acesso negado', 'Só quem pode editar este fluxo pode testar o rascunho.', 'test_forbidden');
        }

        return $this->findVersion($this->findCatalog($key), $v);
    }

    /** Só quem criou o teste, ou admin. */
    private function test(string $id): DraftTest
    {
        $test = DraftTest::with('catalog', 'user', 'draftVersion')->find($id);
        if (! $test || ($test->user_id !== $this->user()->id && ! $this->user()->hasRole('admin'))) {
            throw new ApiProblem(404, 'Não encontrado', 'Este teste não existe mais: o rascunho foi descartado ou removido.', 'test_gone');
        }

        return $test;
    }

    private function currentHash(DraftTest $test): ?string
    {
        $draft = $test->draftVersion;

        return $draft && $draft->isDraft() ? $this->tests->contentHash($draft) : null;
    }

    public function index(string $key, string $v): JsonResponse
    {
        $draft = $this->draft($key, $v);
        $hash = $draft->isDraft() ? $this->tests->contentHash($draft) : null;
        $tests = DraftTest::with('user', 'draftVersion')->where('draft_version_id', $draft->id)
            ->when(! $this->user()->hasRole('admin'), fn ($q) => $q->where('user_id', $this->user()->id))
            ->latest('created_at')->get()
            ->map(fn (DraftTest $t) => DraftTestPresenter::summary($this->tests->refresh($t), $hash));

        return response()->json(['data' => $tests]);
    }

    public function store(string $key, string $v): JsonResponse
    {
        $test = $this->tests->create($this->draft($key, $v), $this->user());

        return response()->json(DraftTestPresenter::detail($test->load('catalog', 'user', 'draftVersion'), $test->draft_hash), 201);
    }

    public function destroyAll(string $key, string $v): Response
    {
        $draft = $this->draft($key, $v);
        $tests = DraftTest::where('draft_version_id', $draft->id)->when(! $this->user()->hasRole('admin'), fn ($q) => $q->where('user_id', $this->user()->id))->get();
        foreach ($tests as $test) {
            $this->tests->delete($test, $this->user());
        }

        return response()->noContent();
    }

    public function show(string $id): JsonResponse
    {
        $test = $this->tests->refresh($this->test($id));

        return response()->json(DraftTestPresenter::detail($test, $this->currentHash($test), $this->tests->live($test)));
    }

    public function start(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['data' => ['present', 'array']]);
        $test = $this->tests->start($this->test($id), $this->user(), $data['data']);

        return response()->json(DraftTestPresenter::detail($test, $this->currentHash($test), $this->tests->live($test)));
    }

    public function complete(Request $request, string $id, string $taskId): JsonResponse
    {
        $data = $request->validate(['data' => ['present', 'array'], 'rowVersion' => ['nullable', 'integer']]);
        $test = $this->tests->complete($this->test($id), $this->user(), $taskId, $data['data'], $data['rowVersion'] ?? null);

        return response()->json(DraftTestPresenter::detail($test, $this->currentHash($test), $this->tests->live($test)));
    }

    /** E-mail interceptado do teste: o que o testador recebeu e para quem iria na vida real. */
    public function email(string $id, string $emailId): JsonResponse
    {
        $test = $this->test($id);
        $mail = NotificationMessage::whereKey($emailId)->where('process_instance_id', $test->process_instance_id ?? '')->first()
            ?? throw ApiProblem::notFound('E-mail não encontrado neste teste.');
        $original = (array) ($mail->test_original ?? []);

        return response()->json([
            'id' => $mail->id, 'event' => $mail->event, 'subject' => $mail->subject, 'body' => $mail->body, 'state' => $mail->state,
            'sentTo' => ['name' => $mail->recipient_name, 'address' => $mail->recipient_address],
            'originalRecipients' => ['to' => [['recipient' => $original['recipient'] ?? null, 'label' => $original['label'] ?? null, 'name' => $original['name'] ?? null, 'address' => $original['address'] ?? null]], 'cc' => []],
            'wouldGo' => $original['summary'] ?? null,
            'originalSubject' => $original['subject'] ?? null,
            'reason' => 'Teste de rascunho: os e-mails vão só para quem está testando.',
            'createdAt' => $mail->created_at?->toIso8601String(),
        ]);
    }

    public function stop(string $id): JsonResponse
    {
        $test = $this->tests->stop($this->test($id), $this->user());

        return response()->json(DraftTestPresenter::detail($test, $this->currentHash($test), $this->tests->live($test)));
    }

    public function resolveIntegration(Request $request, string $id, string $jobId): JsonResponse
    {
        $data = $request->validate(['outputs' => ['nullable', 'array']]);
        $test = $this->tests->resolveIntegration($this->test($id), $this->user(), $jobId, (array) ($data['outputs'] ?? []));

        return response()->json(DraftTestPresenter::detail($test, $this->currentHash($test), $this->tests->live($test)));
    }

    public function failIntegration(Request $request, string $id, string $jobId): JsonResponse
    {
        $data = $request->validate(['type' => ['required', 'in:timeout,ax_error,unavailable'], 'message' => ['nullable', 'string', 'max:500']]);
        $test = $this->tests->failIntegration($this->test($id), $this->user(), $jobId, $data['type'], $data['message'] ?? null);

        return response()->json(DraftTestPresenter::detail($test, $this->currentHash($test), $this->tests->live($test)));
    }

    public function advanceTimer(string $id): JsonResponse
    {
        $test = $this->tests->advanceTimer($this->test($id), $this->user());

        return response()->json(DraftTestPresenter::detail($test, $this->currentHash($test), $this->tests->live($test)));
    }

    public function destroy(string $id): Response
    {
        $this->tests->delete($this->test($id), $this->user());

        return response()->noContent();
    }
}
