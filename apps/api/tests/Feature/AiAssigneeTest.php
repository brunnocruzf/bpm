<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiPrompt;
use App\Ai\AiProposalApplier;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Flow\FlowBlueprint as B;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Flow\History\DraftSnapshot;
use App\Flow\StageService;
use App\Forms\FormioBuilder as F;
use App\Identity\EmployeeDirectory;
use App\Models\DecisionTable;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as S;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agente de BPMN (B05): "Quem executa" nos cinco modos, com regra de decisão e referência de usuário. */
class AiAssigneeTest extends TestCase
{
    use RefreshDatabase;

    private const FLOW = 'compras_b05';

    private string $tableId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->tableId = $this->as('admin')->postJson('/api/v1/admin/decision-tables', [
            'name' => 'Nível de aprovação B05',
            'description' => 'Quem aprova conforme o valor',
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'number'], ['key' => 'categoria', 'label' => 'Categoria', 'type' => 'string']],
            'output' => ['key' => 'nivel', 'label' => 'Nível', 'type' => 'string'],
            'rows' => [
                ['id' => 'r1', 'conditions' => ['valor' => '<= 5000', 'categoria' => null], 'result' => 'Gestor'],
                ['id' => 'r2', 'conditions' => ['valor' => '> 20000', 'categoria' => null], 'result' => 'Diretoria'],
            ],
            'defaultRow' => ['result' => 'Gerência'],
        ])->assertCreated()->json('id');
        $this->as('admin')->postJson("/api/v1/admin/decision-tables/{$this->tableId}/publish")->assertOk();
        // uma segunda regra que ficou só em rascunho: o agente não a enxerga
        $this->as('admin')->postJson('/api/v1/admin/decision-tables', [
            'name' => 'Regra em rascunho B05',
            'inputs' => [['key' => 'valor', 'label' => 'Valor', 'type' => 'number']],
            'output' => ['key' => 'nivel', 'label' => 'Nível', 'type' => 'string'],
            'rows' => [['id' => 'r1', 'conditions' => ['valor' => '<= 5'], 'result' => 'Gestor']],
            'defaultRow' => ['result' => 'Gestor'],
        ])->assertCreated();

        $spec = [
            'key' => self::FLOW, 'name' => 'Compras B05', 'category' => 'Teste', 'prefix' => 'CB5',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [
                    F::lookup('matricula', 'Matrícula', EmployeeDirectory::SOURCE, ['userId' => 'colaboradorId', 'managerUserId' => 'gestorId'], ['required' => true]),
                    F::number('valor_total', 'Valor total'),
                    F::text('categoria_compra', 'Categoria'),
                ]]],
                ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'revisar', 'name' => 'Revisar', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::textarea('revisao', 'Revisão')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'revisar'], ['revisar', 'fim']],
        ];
        B::create($spec, $this->dev('designer'));
        $this->takeEdit(self::FLOW, 1);
    }

    private function version(): ProcessDefinitionVersion
    {
        return ProcessDefinitionVersion::whereHas('catalog', fn ($q) => $q->where('key', self::FLOW))->where('version', 1)->firstOrFail();
    }

    /** @return array<string,mixed> */
    private function context(): array
    {
        return app(AiContextBuilder::class)->build($this->version());
    }

    /** @param array<string,mixed> $op */
    private function validate(array $op): array
    {
        return (new AiProposalValidator)->validate([$op], $this->context());
    }

    /** @param array<string,mixed> $op */
    private function rejects(array $op): string
    {
        try {
            $this->validate($op);
        } catch (AiProposalRejected $e) {
            return $e->getMessage();
        }
        $this->fail('a operação devia ser recusada: '.json_encode($op));
    }

    /** @return list<string> códigos de erro do FlowValidator para a versão atual do rascunho */
    private function problemCodes(): array
    {
        $codes = [];
        foreach ((new FlowValidator)->validate(FlowGraph::load($this->version()->fresh())) as $p) {
            if (($p['severity'] ?? 'error') === 'error') {
                $codes[] = (string) $p['code'];
            }
        }

        return $codes;
    }

    private function apply(array $item): void
    {
        app(AiProposalApplier::class)->apply($this->version(), $this->dev('designer'), [$item['op']]);
    }

    private function stage(string $key): S
    {
        return S::where('definition_version_id', $this->version()->id)->where('stage_key', $key)->firstOrFail();
    }

    /** @return array<string,mixed> */
    private function decisionOp(array $extra = []): array
    {
        return array_replace(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'decision_table', 'decisionTableId' => $this->tableId,
            'inputs' => ['valor' => 'valor_total', 'categoria' => 'categoria_compra']], $extra);
    }

    private const FULL_MAP = ['Gestor' => 'CQ', 'Diretoria' => 'COMITE', 'Gerência' => 'GEF'];

    // ------------------------------------------------------------ contexto

    public function test_the_context_exposes_published_rules_and_user_references_without_people_data(): void
    {
        $context = $this->context();

        $this->assertCount(1, $context['decisionTables'], 'só a regra publicada aparece');
        $table = $context['decisionTables'][0];
        $this->assertSame($this->tableId, $table['id']);
        $this->assertSame('Nível de aprovação B05', $table['name']);
        $this->assertSame(['valor', 'categoria'], array_column($table['inputs'], 'key'));
        $this->assertEqualsCanonicalizing(['Gestor', 'Diretoria', 'Gerência'], $table['results']);

        $keys = array_column($context['userRefs'], 'key');
        $this->assertContains('colaboradorId', $keys);
        $this->assertContains('gestorId', $keys);
        $ref = collect($context['userRefs'])->firstWhere('key', 'gestorId');
        $this->assertTrue($ref['userRef']);
        $this->assertSame(['abrir'], $ref['stages']);
        $this->assertSame(['key', 'label', 'userRef', 'stages'], array_keys($ref), 'só metadados da definição');

        $this->assertSame(['mode' => 'group'], collect($context['stages'])->firstWhere('key', 'aprovar')['assignment']);
        $this->assertStringContainsString('decision_table', AiPrompt::system());
        $this->assertStringContainsString('decisionTables', AiPrompt::system());
    }

    public function test_the_context_carries_the_complete_rule_of_a_stage_that_already_uses_one(): void
    {
        app(StageService::class)->update($this->stage('aprovar'), ['config' => ['assignment' => [
            'mode' => 'decision_table', 'decisionTableId' => $this->tableId, 'fallbackGroup' => 'SUP',
            'inputs' => ['valor' => 'valor_total', 'categoria' => 'categoria_compra'], 'resultGroupMap' => self::FULL_MAP,
        ]]], $this->dev('designer'));

        $assignment = collect($this->context()['stages'])->firstWhere('key', 'aprovar')['assignment'];
        $this->assertSame('decision_table', $assignment['mode']);
        $this->assertSame('SUP', $assignment['fallbackGroup']);
        $this->assertSame($this->tableId, $assignment['decisionTableId']);
        $this->assertSame(self::FULL_MAP, $assignment['resultGroupMap']);
    }

    // ------------------------------------------------------------ validador: aceitação e pendências

    public function test_the_manager_with_a_fallback_has_no_pending_and_without_it_asks_for_one(): void
    {
        $withFallback = $this->validate(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'requester_manager', 'fallbackGroup' => 'SUP', 'excludeRequester' => true])[0];
        $this->assertSame([], $withFallback['pending']);
        $this->assertEquals(['mode' => 'requester_manager', 'fallbackGroup' => 'SUP', 'excludeRequester' => true], array_intersect_key($withFallback['op'], array_flip(['mode', 'fallbackGroup', 'excludeRequester'])));
        $this->assertSame('changed', $withFallback['change']);
        $this->assertSame('assignee', $withFallback['type']);
        $this->assertSame('group', $withFallback['preview']['before']['kind']);
        $this->assertSame(['kind' => 'requester_manager', 'name' => $withFallback['preview']['after']['name'], 'fallbackGroup' => ['key' => 'SUP', 'name' => 'Suprimentos'], 'excludeRequester' => true], $withFallback['preview']['after']);

        $without = $this->validate(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'requester_manager'])[0];
        $this->assertCount(1, $without['pending']);
        $this->assertStringContainsString('contingência', $without['pending'][0]);
        $this->assertNull($without['preview']['after']['fallbackGroup']);
    }

    public function test_the_field_mode_accepts_references_from_an_earlier_stage_even_without_a_physical_component(): void
    {
        $item = $this->validate(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'field', 'fields' => ['gestorId', 'colaboradorId'], 'fallbackGroup' => 'SUP', 'excludeRequester' => true])[0];
        $this->assertSame([], $item['pending']);
        $this->assertSame('field', $item['preview']['after']['kind']);
        $this->assertSame(['gestorId', 'colaboradorId'], array_column($item['preview']['after']['fields'], 'key'));
        $this->assertEquals(['mode' => 'field', 'fields' => ['gestorId', 'colaboradorId'], 'fallbackGroup' => 'SUP', 'excludeRequester' => true], array_intersect_key($item['op'], array_flip(['mode', 'fields', 'fallbackGroup', 'excludeRequester'])));

        // gestorId não é componente do formulário (vem da consulta): mesmo assim é referência válida
        $this->assertNotContains('gestorId', array_column(collect($this->context()['stages'])->firstWhere('key', 'abrir')['fields'], 'key'));
    }

    public function test_the_decision_mode_reports_pending_per_missing_result_and_the_fallback_independently(): void
    {
        $pending = fn (array $extra) => $this->validate($this->decisionOp($extra))[0]['pending'];
        $fallbackWarnings = fn (array $p) => count(array_filter($p, fn ($m) => str_contains($m, 'contingência')));
        $resultWarnings = fn (array $p) => count(array_filter($p, fn ($m) => str_contains($m, 'Escolha o grupo do resultado')));

        $complete = $pending(['fallbackGroup' => 'SUP', 'resultGroupMap' => self::FULL_MAP]);
        $this->assertSame([], $complete);

        $completeNoFallback = $pending(['resultGroupMap' => self::FULL_MAP]);
        $this->assertSame([1, 0], [$fallbackWarnings($completeNoFallback), $resultWarnings($completeNoFallback)]);

        $partialWithFallback = $pending(['fallbackGroup' => 'SUP', 'resultGroupMap' => ['Gestor' => 'CQ']]);
        $this->assertSame([0, 2], [$fallbackWarnings($partialWithFallback), $resultWarnings($partialWithFallback)]);

        $partialNoFallback = $pending(['resultGroupMap' => ['Gestor' => 'CQ']]);
        $this->assertSame([1, 2], [$fallbackWarnings($partialNoFallback), $resultWarnings($partialNoFallback)]);

        $noneWithFallback = $pending(['fallbackGroup' => 'SUP']);
        $this->assertSame([0, 3], [$fallbackWarnings($noneWithFallback), $resultWarnings($noneWithFallback)]);

        $noneNoFallback = $pending([]);
        $this->assertSame([1, 3], [$fallbackWarnings($noneNoFallback), $resultWarnings($noneNoFallback)]);

        $item = $this->validate($this->decisionOp(['fallbackGroup' => 'SUP', 'resultGroupMap' => ['Gestor' => 'CQ']]))[0];
        $after = $item['preview']['after'];
        $this->assertSame(['id' => $this->tableId, 'name' => 'Nível de aprovação B05'], $after['decisionTable']);
        $this->assertSame(['key' => 'SUP', 'name' => 'Suprimentos'], $after['fallbackGroup']);
        $byResult = collect($after['resultGroupMap'])->keyBy('result');
        $this->assertSame('CQ', $byResult['Gestor']['group']['key']);
        $this->assertNull($byResult['Diretoria']['group']);
    }

    public function test_add_stage_accepts_the_same_assignment_shapes(): void
    {
        $item = (new AiProposalValidator)->validate([[
            'op' => 'add_stage', 'ref' => 'new:1', 'name' => 'Nova aprovação', 'type' => 'user_task', 'after' => 'aprovar',
            'assignment' => ['mode' => 'requester_manager', 'fallbackGroup' => 'SUP'],
        ]], $this->context())[0];
        $this->assertSame([], $item['pending']);
        $this->assertSame('requester_manager', $item['preview']['assignee']['kind']);

        $this->assertStringContainsString('Propriedade', (function () {
            try {
                (new AiProposalValidator)->validate([['op' => 'add_stage', 'ref' => 'new:1', 'name' => 'X', 'type' => 'user_task', 'after' => 'aprovar',
                    'assignment' => ['mode' => 'requester', 'segredo' => true]]], $this->context());
            } catch (AiProposalRejected $e) {
                return $e->getMessage();
            }

            return '';
        })());
    }

    // ------------------------------------------------------------ validador: recusas

    public function test_refusals_never_fill_gaps_by_inference(): void
    {
        $this->assertStringContainsString('Modo', $this->rejects(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'por_telepatia']));
        $this->assertStringContainsString('Propriedade', $this->rejects(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'requester', 'excludeFields' => ['x']]));
        $this->assertStringContainsString('incompatível', $this->rejects(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'requester', 'fields' => ['gestorId']]));
        $this->assertStringContainsString('incompatível', $this->rejects(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'requester_manager', 'resultGroupMap' => []]));
        $this->assertStringContainsString('contingência', $this->rejects(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'requester', 'fallbackGroup' => 'GRUPO_QUE_NAO_EXISTE']));
        $this->assertStringContainsString('Só tarefas', $this->rejects(['op' => 'set_assignee', 'stage' => 'fim', 'mode' => 'requester']));
    }

    public function test_the_field_mode_refuses_what_is_not_a_reachable_user_reference(): void
    {
        $base = ['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'field', 'fallbackGroup' => 'SUP'];
        $this->assertStringContainsString('1 a 3', $this->rejects($base + ['fields' => []]));
        $this->assertStringContainsString('1 a 3', $this->rejects($base + ['fields' => ['colaboradorId', 'gestorId', 'a', 'b']]));
        $this->assertStringContainsString('1 a 3', $this->rejects($base + ['fields' => 'gestorId']));
        $this->assertStringContainsString('repita', mb_strtolower($this->rejects($base + ['fields' => ['gestorId', 'gestorId']])));
        // campo comum do formulário, que não vem de consulta de colaborador
        $this->assertStringContainsString('não é uma referência de usuário', $this->rejects($base + ['fields' => ['valor_total']]));
        $this->assertStringContainsString('inexistente', $this->rejects($base + ['fields' => ['nao_existe']]));
        // a referência precisa ser preenchida em etapa anterior que chegue até a etapa de destino
        $this->assertStringContainsString('etapa anterior', $this->rejects(['stage' => 'abrir'] + $base + ['fields' => ['gestorId']]));
    }

    public function test_a_pure_person_field_does_not_enable_assignment_by_field(): void
    {
        $context = $this->context();
        foreach ($context['stages'] as $n => $s) {
            if ($s['key'] === 'abrir') {
                $context['stages'][$n]['fields'][] = ['key' => 'quem_vai', 'label' => 'Quem vai', 'type' => 'person', 'required' => false, 'description' => '', 'placeholder' => '', 'userRef' => true];
            }
        }
        $context['userRefs'][] = ['key' => 'quem_vai', 'label' => 'Quem vai', 'userRef' => true, 'stages' => ['abrir']];
        try {
            (new AiProposalValidator)->validate([['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'field', 'fields' => ['quem_vai'], 'fallbackGroup' => 'SUP']], $context);
            $this->fail('person puro devia ser recusado');
        } catch (AiProposalRejected $e) {
            $this->assertStringContainsString('referência de usuário', $e->getMessage());
        }
    }

    public function test_the_decision_mode_refuses_unknown_rules_columns_results_and_groups(): void
    {
        $this->assertStringContainsString('não existe', $this->rejects($this->decisionOp(['decisionTableId' => '00000000-0000-4000-8000-000000000000'])));
        $this->assertStringContainsString('não existe', $this->rejects($this->decisionOp(['decisionTableId' => 'regra-que-eu-inventei'])));

        // a regra que só existe como rascunho não pode ser usada
        $draftId = DecisionTable::where('name', 'Regra em rascunho B05')->value('id');
        $this->assertStringContainsString('não existe', $this->rejects($this->decisionOp(['decisionTableId' => $draftId, 'inputs' => ['valor' => 'valor_total']])));

        $this->assertStringContainsString('mapeamento', $this->rejects(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'decision_table', 'decisionTableId' => $this->tableId]));
        $this->assertStringContainsString('categoria', mb_strtolower($this->rejects($this->decisionOp(['inputs' => ['valor' => 'valor_total']]))), 'coluna sem campo mapeado');
        $this->assertStringContainsString('não existe na regra', $this->rejects($this->decisionOp(['inputs' => ['valor' => 'valor_total', 'categoria' => 'categoria_compra', 'extra' => 'valor_total']])));
        $this->assertStringContainsString('campo existente', $this->rejects($this->decisionOp(['inputs' => ['valor' => 'valor_total', 'categoria' => 'campo_fantasma']])));
        $this->assertStringContainsString('não existe na regra', $this->rejects($this->decisionOp(['resultGroupMap' => ['Resultado inventado' => 'CQ']])));
        $this->assertStringContainsString('não existe. O agente não cria grupos', $this->rejects($this->decisionOp(['resultGroupMap' => ['Gestor' => 'GRUPO_QUE_NAO_EXISTE']])));
        $this->assertStringContainsString('contingência', $this->rejects($this->decisionOp(['fallbackGroup' => 'GRUPO_QUE_NAO_EXISTE'])));
        $this->assertStringContainsString('inválido', $this->rejects($this->decisionOp(['resultGroupMap' => 'Gestor=CQ'])));
    }

    public function test_the_decision_mode_refuses_sensitive_fields_as_rule_inputs(): void
    {
        $context = $this->context();
        foreach ($context['stages'] as $n => $s) {
            foreach ($s['fields'] as $m => $f) {
                if ($f['key'] === 'categoria_compra') {
                    $context['stages'][$n]['fields'][$m]['sensitive'] = true;
                }
            }
        }
        try {
            (new AiProposalValidator)->validate([$this->decisionOp()], $context);
            $this->fail('campo sensível devia ser recusado');
        } catch (AiProposalRejected $e) {
            $this->assertStringContainsString('sensível', $e->getMessage());
        }
    }

    // ------------------------------------------------------------ aplicador e validação do fluxo

    public function test_a_complete_decision_rule_is_written_whole_and_the_flow_validator_accepts_it(): void
    {
        $item = $this->validate($this->decisionOp(['fallbackGroup' => 'SUP', 'resultGroupMap' => self::FULL_MAP]))[0];
        $this->assertSame([], $item['pending']);
        $this->apply($item);

        $rule = $this->stage('aprovar')->config['assignment'];
        $this->assertSame('decision_table', $rule['mode']);
        $this->assertSame($this->tableId, $rule['decisionTableId']);
        $this->assertSame(['valor' => 'valor_total', 'categoria' => 'categoria_compra'], $rule['inputs']);
        $this->assertSame(self::FULL_MAP, $rule['resultGroupMap']);
        $this->assertSame('SUP', $rule['fallbackGroup']);
        $this->assertNotContains('assignment_fallback', $this->problemCodes());
        $this->assertNotContains('decision_group', $this->problemCodes());
    }

    public function test_incomplete_decision_rules_can_be_applied_but_keep_blocking_publication_until_completed(): void
    {
        // sem contingência e com mapa parcial: os dois avisos continuam valendo no FlowValidator
        $this->apply($this->validate($this->decisionOp(['resultGroupMap' => ['Gestor' => 'CQ']]))[0]);
        $codes = $this->problemCodes();
        $this->assertContains('assignment_fallback', $codes);
        $this->assertContains('decision_group', $codes);

        // informar só a contingência remove só o aviso de contingência
        $this->apply($this->validate($this->decisionOp(['fallbackGroup' => 'SUP', 'resultGroupMap' => ['Gestor' => 'CQ']]))[0]);
        $codes = $this->problemCodes();
        $this->assertNotContains('assignment_fallback', $codes);
        $this->assertContains('decision_group', $codes);

        // completar só o mapa (sem contingência) remove só os avisos de resultado
        $this->apply($this->validate($this->decisionOp(['resultGroupMap' => self::FULL_MAP]))[0]);
        $codes = $this->problemCodes();
        $this->assertContains('assignment_fallback', $codes);
        $this->assertNotContains('decision_group', $codes);

        $this->apply($this->validate($this->decisionOp(['fallbackGroup' => 'SUP', 'resultGroupMap' => self::FULL_MAP]))[0]);
        $this->assertNotContains('assignment_fallback', $this->problemCodes());
        $this->assertNotContains('decision_group', $this->problemCodes());
    }

    public function test_the_manager_and_field_modes_are_written_whole_and_complete_ones_validate(): void
    {
        $this->apply($this->validate(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'requester_manager', 'fallbackGroup' => 'SUP', 'excludeRequester' => true])[0]);
        $this->assertSame(['mode' => 'requester_manager', 'fallbackGroup' => 'SUP', 'excludeRequester' => true], $this->stage('aprovar')->config['assignment']);
        $this->assertNotContains('assignment_fallback', $this->problemCodes());

        $this->apply($this->validate(['op' => 'set_assignee', 'stage' => 'revisar', 'mode' => 'field', 'fields' => ['gestorId'], 'fallbackGroup' => 'CQ'])[0]);
        $rule = $this->stage('revisar')->config['assignment'];
        $this->assertEquals(['mode' => 'field', 'fields' => ['gestorId'], 'fallbackGroup' => 'CQ'], array_intersect_key($rule, array_flip(['mode', 'fields', 'fallbackGroup'])));
        $this->assertNotContains('assignment_fallback', $this->problemCodes());

        // sem contingência, o FlowValidator segue exigindo o grupo
        $this->apply($this->validate(['op' => 'set_assignee', 'stage' => 'revisar', 'mode' => 'requester_manager'])[0]);
        $this->assertContains('assignment_fallback', $this->problemCodes());
    }

    public function test_changing_the_mode_replaces_the_whole_rule_and_the_group_mode_removes_it(): void
    {
        $this->apply($this->validate(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'field', 'fields' => ['gestorId'], 'fallbackGroup' => 'SUP', 'excludeRequester' => true])[0]);
        $this->assertArrayHasKey('assignment', $this->stage('aprovar')->config);

        // de campo para gestor: nada do modo anterior sobra
        $this->apply($this->validate(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'requester_manager', 'fallbackGroup' => 'CQ'])[0]);
        $rule = $this->stage('aprovar')->config['assignment'];
        $this->assertSame('requester_manager', $rule['mode']);
        $this->assertArrayNotHasKey('fields', $rule);
        $this->assertSame('CQ', $rule['fallbackGroup']);

        // de volta para grupo: a regra some e a raia vale
        $this->apply($this->validate(['op' => 'set_assignee', 'stage' => 'aprovar', 'mode' => 'group', 'group' => 'COMITE'])[0]);
        $stage = $this->stage('aprovar');
        $this->assertArrayNotHasKey('assignment', $stage->config ?? []);
        $this->assertSame('COMITE', $stage->lane);
    }

    public function test_the_exclusion_of_fields_and_the_conditions_survive_while_the_mode_stays_the_same(): void
    {
        app(StageService::class)->update($this->stage('revisar'), ['config' => ['assignment' => [
            'mode' => 'field', 'fields' => ['gestorId', 'colaboradorId'], 'fallbackGroup' => 'SUP', 'excludeFields' => ['colaboradorId'],
        ]]], $this->dev('designer'));

        $this->apply($this->validate(['op' => 'set_assignee', 'stage' => 'revisar', 'mode' => 'field', 'fields' => ['gestorId'], 'fallbackGroup' => 'CQ'])[0]);
        $rule = $this->stage('revisar')->config['assignment'];
        $this->assertSame(['gestorId'], $rule['fields']);
        $this->assertSame('CQ', $rule['fallbackGroup']);
        $this->assertSame(['colaboradorId'], $rule['excludeFields'], 'o que o agente não edita fica como estava');

        // mudar de modo troca a regra inteira, inclusive a exclusão
        $this->apply($this->validate(['op' => 'set_assignee', 'stage' => 'revisar', 'mode' => 'requester', 'fallbackGroup' => 'CQ'])[0]);
        $this->assertArrayNotHasKey('excludeFields', $this->stage('revisar')->config['assignment']);
    }

    public function test_the_agent_proposes_by_mock_applies_and_one_undo_restores_the_draft(): void
    {
        $body = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $settings = '/api/v1/admin/settings/ai-agent';
        $this->as('admin')->putJson($settings, $body)->assertOk();
        $this->as('admin')->postJson($settings.'/test')->assertOk();
        $this->as('admin')->putJson($settings, ['enabled' => true] + $body)->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
        $base = '/api/v1/definitions/'.self::FLOW.'/versions/1';
        $before = DraftSnapshot::take($this->version());

        foreach (['#mock:assignee_decision' => 'decision_table', '#mock:assignee_field' => 'field'] as $marker => $kind) {
            $created = $this->as('designer')->postJson($base.'/ai-agent/conversations', ['prompt' => $marker.' Quem executa'])->assertStatus(202);
            app(AiAgentService::class)->process($created->json('id'));
            $c = $this->as('designer')->getJson($base.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
            $this->assertSame('proposal', $c['status'], $marker);
            $item = $c['proposal']['items'][0];
            $this->assertSame(['assignee', 'changed'], [$item['type'], $item['change']]);
            $this->assertSame($kind, $item['preview']['after']['kind']);
            $this->assertSame('group', $item['preview']['before']['kind']);

            $this->as('designer')->postJson($base.'/ai-agent/conversations/'.$c['id'].'/apply', ['selectedItemIds' => [$item['id']]])->assertOk();
            $applied = S::where('definition_version_id', $this->version()->id)->get()->first(fn ($s) => isset(($s->config ?? [])['assignment']));
            $this->assertSame($kind, $applied->config['assignment']['mode']);

            $event = DefinitionVersionEvent::where('kind', 'ai_applied')->latest('seq')->firstOrFail();
            $this->as('designer')->postJson($base.'/history/'.$event->id.'/undo')->assertOk();
            $this->assertSame($before, DraftSnapshot::take($this->version()), 'um desfazer devolve o rascunho: '.$marker);
        }
    }
}
