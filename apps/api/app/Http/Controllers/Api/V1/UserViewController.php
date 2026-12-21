<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\UserView;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class UserViewController extends ApiController
{
    private const SCREENS = ['tasks', 'my-requests', 'monitor'];

    private const FILTERS = ['tasks' => ['scope', 'flow', 'q', 'number', 'stage', 'assignee', 'requester', 'status', 'age', 'due', 'completedFrom', 'completedTo', 'sort', 'dir'], 'my-requests' => ['flow', 'q', 'number', 'stage', 'assignee', 'requester', 'status', 'age', 'due', 'startedFrom', 'startedTo', 'sort', 'dir'], 'monitor' => ['flow', 'q', 'number', 'stage', 'assignee', 'requester', 'status', 'age', 'due', 'startedFrom', 'startedTo', 'sort', 'dir']];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['screen' => ['required', 'string', 'in:'.implode(',', self::SCREENS)]]);
        $this->authorizeScreen($data['screen']);
        $views = UserView::where('user_id', $this->user()->id)->where('screen', $data['screen'])->orderBy('name')->get();

        return response()->json(['data' => $views->map(fn (UserView $view) => $this->present($view))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['screen' => ['required', 'string', 'in:'.implode(',', self::SCREENS)], 'name' => ['required', 'string', 'min:1', 'max:60'], 'query' => ['required', 'array'], 'isDefault' => ['sometimes', 'boolean']]);
        $this->authorizeScreen($data['screen']);
        $name = trim($data['name']);
        if ($name === '') {
            throw ApiProblem::validation(['name' => ['Informe um nome para a visão.']]);
        }
        $query = $this->cleanQuery($data['screen'], $data['query']);
        $count = UserView::where('user_id', $this->user()->id)->where('screen', $data['screen'])->count();
        if ($count >= 30) {
            throw ApiProblem::conflict('Você atingiu o limite de 30 visões nesta tela.', 'view_limit');
        }
        if (UserView::where('user_id', $this->user()->id)->where('screen', $data['screen'])->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ApiProblem::conflict('Já existe uma visão com esse nome nesta tela.', 'view_name_taken');
        }
        $view = DB::transaction(function () use ($data, $name, $query) {
            if ($data['isDefault'] ?? false) {
                UserView::where('user_id', $this->user()->id)->where('screen', $data['screen'])->update(['is_default' => false]);
            }

            return UserView::create(['user_id' => $this->user()->id, 'screen' => $data['screen'], 'name' => $name, 'filters' => $query, 'is_default' => (bool) ($data['isDefault'] ?? false)]);
        });

        return response()->json($this->present($view), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $view = $this->owned($id);
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:1', 'max:60'], 'query' => ['sometimes', 'array'], 'isDefault' => ['sometimes', 'boolean']]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
            if ($data['name'] === '') {
                throw ApiProblem::validation(['name' => ['Informe um nome para a visão.']]);
            }
            if (UserView::where('user_id', $this->user()->id)->where('screen', $view->screen)->where('id', '!=', $view->id)->whereRaw('lower(name) = ?', [mb_strtolower($data['name'])])->exists()) {
                throw ApiProblem::conflict('Já existe uma visão com esse nome nesta tela.', 'view_name_taken');
            }
        }
        DB::transaction(function () use ($view, $data) {
            if (($data['isDefault'] ?? false) || (isset($data['query']) && $view->is_default)) {
                UserView::where('user_id', $this->user()->id)->where('screen', $view->screen)->where('id', '!=', $view->id)->update(['is_default' => false]);
            }
            if (array_key_exists('query', $data)) {
                $view->filters = $this->cleanQuery($view->screen, $data['query']);
            }
            if (array_key_exists('name', $data)) {
                $view->name = $data['name'];
            }
            if (array_key_exists('isDefault', $data)) {
                $view->is_default = $data['isDefault'];
            }
            $view->save();
        });

        return response()->json($this->present($view->refresh()));
    }

    public function destroy(string $id): Response
    {
        $this->owned($id)->delete();

        return response()->noContent();
    }

    public function setDefault(Request $request): Response
    {
        $data = $request->validate(['screen' => ['required', 'string', 'in:'.implode(',', self::SCREENS)], 'viewId' => ['present', 'nullable', 'uuid']]);
        $this->authorizeScreen($data['screen']);
        DB::transaction(function () use ($data) {
            UserView::where('user_id', $this->user()->id)->where('screen', $data['screen'])->update(['is_default' => false]);
            if ($data['viewId']) {
                $view = UserView::where('id', $data['viewId'])->where('user_id', $this->user()->id)->where('screen', $data['screen'])->first() ?? throw ApiProblem::notFound('Visão não encontrada.');
                $view->update(['is_default' => true]);
            }
        });

        return response()->noContent();
    }

    private function owned(string $id): UserView
    {
        return UserView::where('id', $id)->where('user_id', $this->user()->id)->first() ?? throw ApiProblem::notFound('Visão não encontrada.');
    }

    private function authorizeScreen(string $screen): void
    {
        if ($screen === 'monitor' && ! $this->user()->hasRole('reporter', 'auditor', 'admin', 'process_admin')) {
            throw ApiProblem::forbidden();
        }
    }

    /** @param array<string,mixed> $query @return array<string,string> */
    private function cleanQuery(string $screen, array $query): array
    {
        $unknown = array_diff(array_keys($query), self::FILTERS[$screen]);
        if ($unknown) {
            throw ApiProblem::validation(['query' => ['A visão contém filtros não aceitos nesta tela.']]);
        }
        foreach ($query as $key => $value) {
            if (! is_string($value) || mb_strlen($value) > 500) {
                throw ApiProblem::validation(['query.'.$key => ['O filtro precisa ser um texto de até 500 caracteres.']]);
            }
        }

        return $query;
    }

    /** @return array<string,mixed> */
    private function present(UserView $view): array
    {
        $query = $view->filters;
        $warnings = [];
        if (isset($query['flow']) && ! ProcessCatalog::regular()->where('key', $query['flow'])->whereNotNull('current_published_version_id')->exists()) {
            unset($query['flow']);
            $warnings[] = ['code' => 'flow_missing', 'message' => 'O filtro de fluxo salvo não está mais disponível e foi ignorado.'];
        }
        if (isset($query['assignee']) && str_starts_with($query['assignee'], 'group:')) {
            $groupKey = substr($query['assignee'], 6);
            if (! BpmGroup::where('key', $groupKey)->exists()) {
                unset($query['assignee']);
                $warnings[] = ['code' => 'group_missing', 'message' => 'O filtro de grupo salvo não está mais disponível e foi ignorado.'];
            }
        }

        return ['id' => $view->id, 'screen' => $view->screen, 'name' => $view->name, 'query' => $query, 'isDefault' => (bool) $view->is_default, 'warnings' => $warnings];
    }
}
