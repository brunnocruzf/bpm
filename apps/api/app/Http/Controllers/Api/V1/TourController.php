<?php

namespace App\Http\Controllers\Api\V1;

use App\Support\ApiProblem;
use App\Tour\TourExampleService;
use App\Tour\TourService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/** Tour guiado (ADR-0031): progresso e exemplo da própria pessoa. Nenhuma rota age em dado real. */
class TourController extends ApiController
{
    public function __construct(private readonly TourService $tour, private readonly TourExampleService $examples) {}

    public function show(): JsonResponse
    {
        return response()->json($this->tour->state($this->user()));
    }

    public function progress(Request $request): JsonResponse
    {
        $input = $request->json()->all();
        $extra = array_diff(array_keys($input), ['part', 'step', 'completedParts', 'finished']);
        if ($extra !== []) {
            throw ApiProblem::validation(['body' => ['O tour só grava parte, passo e partes concluídas.']]); // nunca texto digitado
        }
        $data = Validator::make($input, [
            'part' => ['required', 'integer', 'between:0,4'],
            'step' => ['required', 'string', 'max:8', 'regex:/^\d{1,2}\.\d{1,2}[a-z]?$/'],
            'completedParts' => ['present', 'array', 'max:5'],
            'completedParts.*' => ['integer', 'between:0,4', 'distinct'],
            'finished' => ['sometimes', 'boolean'],
        ])->validate();

        return response()->json($this->tour->progress($this->user(), (int) $data['part'], $data['step'], array_map('intval', $data['completedParts']), (bool) ($data['finished'] ?? false)));
    }

    public function snooze(): JsonResponse
    {
        return response()->json($this->tour->snooze($this->user()));
    }

    public function dismiss(): JsonResponse
    {
        return response()->json($this->tour->dismiss($this->user()));
    }

    public function reset(): JsonResponse
    {
        return response()->json($this->tour->reset($this->user()));
    }

    public function createExample(): JsonResponse
    {
        $user = $this->user();
        $this->examples->create($user);
        $example = $this->tour->state($user)['example'];
        $ready = ($example['status'] ?? null) === 'ready';

        return response()->json([
            'example' => $example,
            'progress' => [['key' => 'created', 'done' => true], ['key' => 'published', 'done' => true], ['key' => 'ready', 'done' => $ready]],
        ], $ready ? 200 : 202);
    }

    public function removeExample(): Response
    {
        if (! $this->examples->remove($this->user(), 'removed_by_user')) {
            throw ApiProblem::notFound('Você não tem um exemplo do tour.');
        }

        return response()->noContent();
    }
}
