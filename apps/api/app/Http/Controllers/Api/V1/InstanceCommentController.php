<?php

namespace App\Http\Controllers\Api\V1;

use App\Authorization\Permissions;
use App\Models\InstanceComment;
use App\Models\ProcessInstance;
use App\Runtime\Access;
use App\Runtime\InstanceComments;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstanceCommentController extends ApiController
{
    public function __construct(private readonly InstanceComments $comments) {}

    public function index(string $id): JsonResponse
    {
        $instance = $this->visible($id);

        return response()->json(['data' => $this->comments->present($instance, $this->user()), 'people' => $this->comments->mentionable($instance)]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $instance = $this->visible($id);
        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'mentionedUserIds' => ['sometimes', 'array', 'max:20'],
            'mentionedUserIds.*' => ['uuid'],
            'attachmentIds' => ['sometimes', 'array', 'max:10'],
            'attachmentIds.*' => ['uuid'],
        ]);
        $comment = $this->comments->create($instance, $this->user(), $data['body'], (array) ($data['mentionedUserIds'] ?? []), (array) ($data['attachmentIds'] ?? []));
        $items = $this->comments->present($instance, $this->user());

        return response()->json(['comment' => collect($items)->firstWhere('id', $comment->id)], 201);
    }

    public function hide(Request $request, string $id, string $commentId): JsonResponse
    {
        $instance = $this->visible($id);
        if (! Permissions::allows($this->user(), Permissions::PROCESSES_MANAGE)) {
            throw ApiProblem::forbidden('Você não pode ocultar comentários.');
        }
        $comment = InstanceComment::find($commentId) ?? throw ApiProblem::notFound();
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->comments->hide($instance, $comment, $this->user(), $data['reason']);

        return response()->json(['comment' => collect($this->comments->present($instance, $this->user()))->firstWhere('id', $commentId)]);
    }

    private function visible(string $id): ProcessInstance
    {
        $instance = ProcessInstance::with(['definitionVersion', 'catalog'])->find($id);
        if (! $instance || ! Access::canViewInstance($this->user(), $instance)) {
            throw ApiProblem::notFound('Solicitação não encontrada ou sem permissão de acesso.');
        }

        return $instance;
    }
}
