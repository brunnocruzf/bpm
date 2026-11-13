<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\FlowGraph;
use App\Forms\FieldCatalog;
use App\Forms\FormioSchema;
use App\Identity\EmployeeDirectory;
use App\Integrations\IntegrationUnavailable;
use App\Integrations\LookupAmbiguous;
use App\Integrations\LookupRunner;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\TaskProjection;
use App\Runtime\Access;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Consultas sob demanda para os formulários (AX e endpoints publicados no catálogo; o servidor reconsulta ao salvar). */
class LookupController extends ApiController
{
    public function show(Request $request, string $source, LookupRunner $lookups): JsonResponse
    {
        $def = FieldCatalog::lookupSources()[$source] ?? throw ApiProblem::notFound('Fonte de consulta inexistente.');
        $value = trim((string) $request->query('value', ''));
        if ($value === '' || mb_strlen($value) > 60) {
            throw ApiProblem::validation(['value' => ['Informe o valor a consultar.']]);
        }
        $instanceId = $this->authorizeContext($request, $source);
        try {
            $result = $lookups->run($source, $value, $instanceId);
        } catch (LookupAmbiguous $e) {
            throw ApiProblem::validation(['value' => [$e->getMessage()]]);
        } catch (IntegrationUnavailable $e) {
            if ($e->reason === 'not_configured') {
                throw ApiProblem::unavailable("A consulta \"{$def['label']}\" não está ativa no momento. Avise o administrador das integrações; seus dados não foram perdidos.");
            }
            throw ApiProblem::unavailable('O '.($def['system'] ?? 'AX').' não respondeu. Tente novamente; seus dados não foram perdidos.');
        }

        return response()->json([
            'found' => $result !== null,
            'data' => $result !== null ? EmployeeDirectory::withoutUserRefs($source, $result) : (object) [],
            'source' => $source,
            'transport' => $lookups->transportName($source),
            'at' => now('UTC')->toIso8601String(),
        ]);
    }

    /**
     * A consulta só vale dentro de um formulário que o usuário pode preencher e que usa a fonte (M19):
     * tarefa (canWork), abertura publicada (canStart) ou versão no editor e no teste (quem lê definições).
     * Devolve a solicitação da tarefa, para o registro da integração.
     */
    private function authorizeContext(Request $request, string $source): ?string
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
            if (! $task || ! Access::canWork($user, $task) || ! FormioSchema::usesLookupSource((array) ($task->stage?->form?->schema['components'] ?? []), $source)) {
                throw $forbidden();
            }

            return $task->process_instance_id;
        }

        $catalog = ProcessCatalog::where('key', $flowKey)->first() ?? throw $forbidden();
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
            if (FormioSchema::usesLookupSource((array) ($form->schema['components'] ?? []), $source)) {
                return null;
            }
        }
        throw $forbidden();
    }
}
