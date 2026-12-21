<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\FlowGraph;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\TaskProjection;
use App\Runtime\Access;
use App\Support\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Consultas sob demanda de um formulário (AX, CEP, pessoas e grupos) só valem dentro de um formulário que o usuário
 * pode preencher e que usa o recurso (M19): tarefa (canWork), abertura publicada (canStart) ou versão no editor e no
 * teste (quem lê definições).
 */
trait AuthorizesFormContext
{
    /**
     * Devolve a solicitação da tarefa, para o registro da integração (null na abertura e no editor).
     *
     * @param  Closure(array<int,array<string,mixed>>): bool  $uses  o formulário usa o recurso consultado?
     */
    private function authorizeContext(Request $request, Closure $uses): ?string
    {
        $user = $this->user();
        $taskId = (string) $request->query('taskId', '');
        $flowKey = (string) $request->query('flowKey', '');
        if ($taskId === '' && $flowKey === '') {
            // taskId/flowKey ausentes: o detalhe técnico fica no campo `missing`, não no texto para o usuário
            throw new ApiProblem(403, 'Consulta sem contexto', 'Não foi possível identificar o formulário que fez a consulta. Recarregue a página e tente de novo.', 'lookup_context_required', [], ['missing' => ['taskId', 'flowKey']]);
        }
        $forbidden = fn () => new ApiProblem(403, 'Consulta não permitida', 'Este formulário não usa esta consulta ou você não pode preenchê-lo.', 'lookup_forbidden');

        if ($taskId !== '') {
            $task = Str::isUuid($taskId) ? TaskProjection::with('stage.form')->find($taskId) : null;
            if (! $task || ! Access::canWork($user, $task) || ! $uses((array) ($task->stage?->form?->schema['components'] ?? []))) {
                throw $forbidden();
            }

            return $task->process_instance_id;
        }

        $catalog = ProcessCatalog::where('key', $flowKey)->where('kind', ProcessCatalog::KIND_PROCESS)->first() ?? throw $forbidden();
        if ($catalog->tour_owner_id !== null && $catalog->tour_owner_id !== $user->id) {
            throw $forbidden();
        }
        if ($request->filled('version')) {
            if (! $this->canReadDefinitions()) {
                throw $forbidden();
            }
            $version = ProcessDefinitionVersion::where('catalog_id', $catalog->id)->where('version', (int) $request->query('version'))->first() ?? throw $forbidden();
            $forms = $version->forms()->get(['schema']);
        } else {
            $version = $catalog->publishedVersion ?? throw $forbidden();
            if (! Access::canStart($user, $catalog)) {
                throw $forbidden();
            }
            $forms = array_filter([FlowGraph::load($version)->openingStage()?->form]);
        }
        foreach ($forms as $form) {
            if ($uses((array) ($form->schema['components'] ?? []))) {
                return null;
            }
        }
        throw $forbidden();
    }
}
