<?php

namespace App\Runtime;

use App\Flow\StageVisibility as Rule;
use App\Models\AuditEvent;
use App\Models\FormSubmission;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use App\Models\TaskProjection;
use App\Models\User;
use App\Support\ApiProblem;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Visibilidade da etapa no runtime (ADR-0029): quais etapas de uma solicitação o usuário que lê **não** pode ver.
 *
 * Regra da etapa: `config.visibility` ({@see Rule}). Exceções, sempre visíveis para quem as tem:
 *  - administrador, auditor e gestor de processos (`Access::seesAll`);
 *  - quem executa a etapa na solicitação: responsável, membro do grupo candidato, quem concluiu e autor da submissão.
 * O solicitante não é exceção. Solicitação de teste de rascunho não passa por aqui (só quem testa a vê).
 *
 * Todo ponto de leitura que devolve algo de uma etapa (presenter, lista, busca, relatório, notificação, anexo) pergunta
 * a esta classe. Fluxo sem nenhuma etapa restrita custa uma consulta por versão e nada mais.
 */
final class StageVisibility
{
    public const MASKED_NAME = 'Etapa restrita';

    /** @var array<string,array<string,array<string,mixed>>> versão → [stage_key → regra]; versão publicada não muda */
    private static array $rules = [];

    public static function flush(): void
    {
        self::$rules = [];
    }

    /**
     * Regras completas de uma versão da definição.
     *
     * @return array<string,array<string,mixed>> stage_key → regra normalizada (só as etapas restritas)
     */
    public static function rulesFor(string $versionId): array
    {
        return self::$rules[$versionId] ??= self::loadRules($versionId);
    }

    /** A solicitação tem alguma etapa restrita? (caminho rápido: sem regra nada é filtrado) */
    public static function applies(ProcessInstance $instance): bool
    {
        return ! $instance->is_test && self::rulesFor((string) $instance->definition_version_id) !== [];
    }

    /** A chave da etapa quando ela é restrita nesta solicitação (a busca marca o campo preenchido nela); senão nulo. */
    public static function restrictedKey(ProcessInstance $instance, string $stageKey): ?string
    {
        return $instance->is_test || ! isset(self::rulesFor((string) $instance->definition_version_id)[$stageKey]) ? null : $stageKey;
    }

    /** @return list<string> chaves das etapas ocultas para este usuário nesta solicitação */
    public static function hiddenKeys(User $viewer, ProcessInstance $instance): array
    {
        return self::hiddenKeysFor($viewer, [$instance])[$instance->id] ?? [];
    }

    /**
     * Lote (listas): solicitação → chaves das etapas ocultas. Só aparecem as solicitações com alguma etapa oculta.
     *
     * @param  iterable<ProcessInstance>  $instances
     * @return array<string,list<string>>
     */
    public static function hiddenKeysFor(User $viewer, iterable $instances): array
    {
        if (Access::seesAll($viewer)) {
            return [];
        }
        /** @var array<string,ProcessInstance> $restricted */
        $restricted = [];
        foreach ($instances as $instance) {
            if (self::applies($instance)) {
                $restricted[$instance->id] = $instance;
            }
        }
        if ($restricted === []) {
            return [];
        }
        $exempt = self::exemptStages($viewer, array_keys($restricted));
        $hidden = [];
        foreach ($restricted as $id => $instance) {
            foreach (self::rulesFor((string) $instance->definition_version_id) as $stageKey => $rule) {
                if (isset($exempt[$id][$stageKey])) {
                    continue;
                }
                if (! Rule::allows($rule, $viewer, (array) $instance->data)) {
                    $hidden[$id][] = $stageKey;
                }
            }
        }

        return $hidden;
    }

    public static function isVisible(User $viewer, ProcessInstance $instance, string $stageKey): bool
    {
        return ! in_array($stageKey, self::hiddenKeys($viewer, $instance), true);
    }

    /** A tarefa de uma etapa oculta não existe para quem não a vê: 404, nunca 403. */
    public static function assertTaskVisible(User $viewer, TaskProjection $task): void
    {
        $instance = $task->relationLoaded('instance') ? $task->instance : $task->instance()->first();
        if ($instance !== null && ! self::isVisible($viewer, $instance, $task->stage_key)) {
            throw ApiProblem::notFound();
        }
    }

    /**
     * Ids das tarefas da solicitação que pertencem às etapas ocultas (anexos, auditoria e aprovações apontam para a tarefa).
     *
     * @param  list<string>  $hiddenKeys
     * @return list<string>
     */
    public static function hiddenTaskIds(ProcessInstance $instance, array $hiddenKeys): array
    {
        if ($hiddenKeys === []) {
            return [];
        }

        return TaskProjection::where('process_instance_id', $instance->id)->whereIn('stage_key', $hiddenKeys)->pluck('id')->all();
    }

    /**
     * Ids das tarefas de etapas ocultas para o usuário, nas solicitações informadas (caixa "Que abri", métricas, notificações).
     * Só carrega as solicitações de versões que têm alguma etapa restrita.
     *
     * @param  iterable<string>  $instanceIds
     * @return list<string>
     */
    public static function hiddenTaskIdsFor(User $viewer, iterable $instanceIds): array
    {
        $hidden = self::hiddenMapFor($viewer, $instanceIds);
        $out = [];
        foreach (array_chunk(array_keys($hidden), 1000) as $chunk) {
            foreach (TaskProjection::whereIn('process_instance_id', $chunk)->get(['id', 'process_instance_id', 'stage_key']) as $task) {
                if (in_array($task->stage_key, $hidden[$task->process_instance_id] ?? [], true)) {
                    $out[] = $task->id;
                }
            }
        }

        return $out;
    }

    /**
     * Ids das respostas (submissões) de etapas ocultas para o usuário, nas solicitações informadas (resultados).
     *
     * @param  iterable<string>  $instanceIds
     * @return list<string>
     */
    public static function hiddenSubmissionIdsFor(User $viewer, iterable $instanceIds): array
    {
        $hidden = self::hiddenMapFor($viewer, $instanceIds);
        $out = [];
        foreach (array_chunk(array_keys($hidden), 1000) as $chunk) {
            $rows = FormSubmission::query()->join('process_stage_version as stage', 'stage.id', '=', 'form_submission.stage_version_id')
                ->whereIn('form_submission.process_instance_id', $chunk)
                ->get(['form_submission.id as id', 'form_submission.process_instance_id as instance_id', 'stage.stage_key as stage_key']);
            foreach ($rows as $row) {
                if (in_array($row->getAttribute('stage_key'), $hidden[$row->getAttribute('instance_id')] ?? [], true)) {
                    $out[] = (string) $row->getAttribute('id');
                }
            }
        }

        return $out;
    }

    /**
     * Só carrega as solicitações de versões que têm alguma etapa restrita.
     *
     * @param  iterable<string>  $instanceIds
     * @return array<string,list<string>> solicitação → chaves ocultas
     */
    private static function hiddenMapFor(User $viewer, iterable $instanceIds): array
    {
        $ids = collect($instanceIds)->values()->all();
        if ($ids === [] || Access::seesAll($viewer)) {
            return [];
        }
        $versions = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $versions = [...$versions, ...ProcessInstance::whereIn('id', $chunk)->distinct()->pluck('definition_version_id')->all()];
        }
        $restricted = array_values(array_filter(array_unique($versions), fn ($version) => self::rulesFor((string) $version) !== []));
        if ($restricted === []) {
            return [];
        }
        $hidden = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $instances = ProcessInstance::whereIn('id', $chunk)->whereIn('definition_version_id', $restricted)->get(['id', 'definition_version_id', 'is_test', 'data']);
            $hidden += self::hiddenKeysFor($viewer, $instances);
        }

        return $hidden;
    }

    /**
     * O evento de auditoria fala de uma etapa oculta? Olha a etapa gravada no evento, a tarefa e as chaves de origem/destino
     * de uma devolução.
     *
     * @param  list<string>  $hiddenKeys
     * @param  list<string>  $hiddenTaskIds
     */
    public static function eventHidden(AuditEvent $event, array $hiddenKeys, array $hiddenTaskIds): bool
    {
        if ($hiddenKeys === []) {
            return false;
        }
        $data = (array) $event->data;
        foreach ([$event->stage_key, $data['stageKey'] ?? null, $data['fromStageKey'] ?? null, $data['toStageKey'] ?? null] as $key) {
            if (is_string($key) && in_array($key, $hiddenKeys, true)) {
                return true;
            }
        }
        foreach ([$event->task_id, $event->entity_type === 'task_projection' ? $event->entity_id : null] as $taskId) {
            if (is_string($taskId) && in_array($taskId, $hiddenTaskIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Diagrama sem o que identifica a etapa oculta: o nó fica (o desenho não quebra), mas perde o nome, a documentação
     * e a configuração (`extensionElements`, onde ficam grupos e regras).
     *
     * @param  list<string>  $hiddenKeys
     */
    public static function maskDiagram(string $bpmnXml, ProcessInstance $instance, array $hiddenKeys): string
    {
        if ($hiddenKeys === [] || $bpmnXml === '') {
            return $bpmnXml;
        }
        $elementIds = ProcessStageVersion::where('definition_version_id', $instance->definition_version_id)->whereIn('stage_key', $hiddenKeys)->pluck('element_id')->all();
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($bpmnXml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            return '';
        }
        $xpath = new DOMXPath($doc);
        foreach ($xpath->query('//*[@id]') ?: [] as $node) {
            if (! $node instanceof DOMElement || ! in_array($node->getAttribute('id'), $elementIds, true)) {
                continue;
            }
            $node->setAttribute('name', self::MASKED_NAME);
            foreach (iterator_to_array($node->childNodes) as $child) {
                if ($child instanceof DOMElement && in_array($child->localName, ['extensionElements', 'documentation'], true)) {
                    $node->removeChild($child);
                }
            }
        }

        return (string) $doc->saveXML();
    }

    /** @return array<string,array<string,array<string,mixed>>> */
    private static function loadRules(string $versionId): array
    {
        $rules = [];
        foreach (ProcessStageVersion::where('definition_version_id', $versionId)->whereNotNull('config->visibility')->get(['id', 'stage_key', 'stage_type', 'config']) as $stage) {
            $rule = Rule::normalize($stage->configValue('visibility'));
            if ($rule !== null && ! Rule::isIncomplete($rule) && Rule::appliesTo($stage->stage_type)) {
                $rules[$stage->stage_key] = $rule;
            }
        }

        return $rules;
    }

    /**
     * Etapas em que o usuário executa na solicitação (responsável, grupo candidato, quem concluiu, autor da submissão).
     *
     * @param  list<string>  $instanceIds
     * @return array<string,array<string,true>> solicitação → [stage_key → true]
     */
    private static function exemptStages(User $viewer, array $instanceIds): array
    {
        $groups = array_values((array) ($viewer->groups ?? []));
        $exempt = [];
        $tasks = TaskProjection::whereIn('process_instance_id', $instanceIds)
            ->where(function ($q) use ($viewer, $groups) {
                $q->where('assignee_id', $viewer->id)->orWhere('completed_by', $viewer->id);
                if ($groups !== []) {
                    $q->orWhereIn('candidate_group', $groups);
                }
            })->get(['process_instance_id', 'stage_key']);
        foreach ($tasks as $task) {
            $exempt[$task->process_instance_id][$task->stage_key] = true;
        }
        $submissions = FormSubmission::query()
            ->join('process_stage_version as stage', 'stage.id', '=', 'form_submission.stage_version_id')
            ->whereIn('form_submission.process_instance_id', $instanceIds)
            ->where('form_submission.author_id', $viewer->id)
            ->get(['form_submission.process_instance_id as instance_id', 'stage.stage_key as stage_key']);
        foreach ($submissions as $row) {
            $exempt[$row->getAttribute('instance_id')][$row->getAttribute('stage_key')] = true;
        }

        return $exempt;
    }
}
