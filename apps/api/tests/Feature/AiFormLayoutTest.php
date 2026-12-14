<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Flow\FormSchemaService;
use App\Flow\History\DraftSnapshot;
use App\Forms\FormioBuilder;
use App\Forms\FormioSchema;
use App\Forms\FormioSchemaSanitizer;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Packages\FormPackages;
use App\Settings\SettingsRepository;
use App\Settings\Types\FormPackagesSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agente de BPMN (B16): layout do formulário, pacotes prontos e campo de consulta externa. */
class AiFormLayoutTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

    private const SETTINGS = '/api/v1/admin/settings/ai-agent';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $res = $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Solicitação de compra', 'category' => 'Compras'])->assertCreated();
        $this->takeEdit($res->json('flow.key'), 1);
    }

    private function version(): ProcessDefinitionVersion
    {
        return ProcessCatalog::where('key', 'solicitacao_de_compra')->firstOrFail()->versions()->where('version', 1)->firstOrFail();
    }

    private function enable(): void
    {
        $body = ['enabled' => false, 'provider' => 'mock', 'model' => 'mock-1'];
        $this->as('admin')->putJson(self::SETTINGS, $body)->assertOk();
        $this->as('admin')->postJson(self::SETTINGS.'/test')->assertOk();
        $this->as('admin')->putJson(self::SETTINGS, ['enabled' => true] + $body)->assertOk();
        $this->as('designer')->postJson('/api/v1/me/ai-agent/consent')->assertNoContent();
    }

    /** @return array<string,mixed> */
    private function ask(string $prompt): array
    {
        $created = $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations', ['prompt' => $prompt])->assertStatus(202);
        app(AiAgentService::class)->process($created->json('id'));

        return $this->as('designer')->getJson(self::BASE.'/ai-agent/conversations/'.$created->json('id'))->assertOk()->json();
    }

    private function applyAll(array $conversation): void
    {
        $this->as('designer')->postJson(self::BASE.'/ai-agent/conversations/'.$conversation['id'].'/apply', ['selectedItemIds' => array_column($conversation['proposal']['items'], 'id')])->assertOk();
    }

    private function undoLast(): void
    {
        $event = DefinitionVersionEvent::where('kind', 'ai_applied')->latest('seq')->firstOrFail();
        $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
    }

    private function firstTask(): ProcessStageVersion
    {
        return ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_type', 'user_task')->orderBy('position')->firstOrFail();
    }

    /** @param list<string> $active */
    private function setPackages(array $active): void
    {
        app(SettingsRepository::class)->update(new FormPackagesSettings, ['active' => $active], $this->dev('admin'));
    }

    /** @param list<array<string,mixed>> $components */
    private function seedForm(array $components): void
    {
        $form = $this->firstTask()->fresh()->form;
        app(FormSchemaService::class)->save($form, ['display' => 'form', 'components' => $components], null, $this->dev('designer'));
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return (array) ($this->firstTask()->fresh()->form->schema ?? []);
    }

    // ------------------------------------------------------------ contexto do validador

    /**
     * @param  list<array<string,mixed>>  $fields
     * @param  list<array<string,mixed>>  $layout
     * @param  list<array<string,mixed>>  $packages
     * @return array<string,mixed>
     */
    private function context(array $fields, array $layout = [], ?array $packages = null, ?array $sources = null): array
    {
        $field = fn (string $key, string $label, string $type, array $extra = []) => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'description' => '', 'placeholder' => ''] + $extra;

        return [
            'flow' => ['name' => 'Despesas'],
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'description' => '', 'type' => 'start', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => []],
                ['key' => 'pedido', 'name' => 'Pedido', 'description' => '', 'type' => 'user_task', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => $fields,
                    'config' => ['sla' => null, 'reminders' => null, 'operation' => null, 'timer' => null], 'layout' => $layout],
                ['key' => 'fim', 'name' => 'Fim', 'description' => '', 'type' => 'end', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => []],
            ],
            'routes' => [
                ['from' => 'inicio', 'to' => 'pedido', 'label' => null, 'condition' => null, 'default' => false],
                ['from' => 'pedido', 'to' => 'fim', 'label' => null, 'condition' => null, 'default' => false],
            ],
            'groups' => [['key' => 'EV_COMPRAS', 'name' => 'Compras (avaliação)']],
            'userRefs' => [],
            'decisionTables' => [],
            'operations' => [],
            'businessCalendar' => false,
            'validation' => ['valid' => true, 'problems' => []],
            'formPackages' => $packages ?? [
                ['key' => 'ax2012', 'name' => 'AX 2012', 'description' => 'Consulta AX.', 'ready' => false],
                ['key' => 'action-plan', 'name' => 'Plano de ação', 'description' => 'Repetidor de ações.', 'ready' => true],
            ],
            'lookupSources' => $sources ?? [
                ['key' => 'item', 'label' => 'Código do item → Material', 'system' => 'AX', 'fields' => [
                    ['key' => 'itemDescription', 'label' => 'Descrição do material', 'serverOnly' => false],
                    ['key' => 'unit', 'label' => 'Unidade', 'serverOnly' => false],
                ]],
                ['key' => 'employee', 'label' => 'Matrícula → Colaborador', 'system' => 'cadastro de usuários', 'fields' => [
                    ['key' => 'name', 'label' => 'Nome do colaborador', 'serverOnly' => false],
                    ['key' => 'userId', 'label' => 'ID do colaborador', 'serverOnly' => true],
                    ['key' => 'managerUserId', 'label' => 'ID do gestor imediato', 'serverOnly' => true],
                ]],
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private function pedidoFields(): array
    {
        $field = fn (string $key, string $label, string $type, array $extra = []) => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'description' => '', 'placeholder' => ''] + $extra;

        return [
            $field('descricao', 'Descrição', 'textarea'),
            $field('valor', 'Valor', 'currency'),
            $field('data', 'Data', 'datetime'),
            $field('observacao', 'Observação', 'textfield'),
        ];
    }

    /** @param list<array<string,mixed>> $operations */
    private function rejectedMessage(array $operations, array $context): string
    {
        try {
            (new AiProposalValidator)->validate($operations, $context);
        } catch (AiProposalRejected $e) {
            return $e->getMessage();
        }
        $this->fail('a proposta devia ter sido recusada');
    }

    // ------------------------------------------------------------ layout_form

    public function test_layout_moves_fields_into_sections_and_reports_the_unplaced(): void
    {
        $items = (new AiProposalValidator)->validate([
            ['op' => 'layout_form', 'stage' => 'pedido', 'sections' => [
                ['title' => 'Dados do pedido', 'fieldKeys' => ['descricao', 'valor'], 'columns' => 2],
                ['title' => 'Dados de entrega', 'fieldKeys' => ['data']],
            ]],
        ], $this->context($this->pedidoFields()));

        $this->assertSame('changed', $items[0]['change']);
        $this->assertSame('form_field', $items[0]['type']);
        $this->assertSame(2, $items[0]['preview']['layout'][0]['columns']);
        $this->assertSame([['key' => 'observacao', 'label' => 'Observação']], $items[0]['preview']['unplaced']);
        $this->assertStringContainsString('1 campo(s) ficam no fim', $items[0]['description']);
        $this->assertSame(['descricao', 'valor'], $items[0]['op']['sections'][0]['fieldKeys']);
    }

    public function test_layout_with_unknown_or_repeated_field_is_rejected(): void
    {
        $this->assertStringContainsString('não existe', $this->rejectedMessage([
            ['op' => 'layout_form', 'stage' => 'pedido', 'sections' => [['title' => 'X', 'fieldKeys' => ['desconto', 'descricao']]]],
        ], $this->context($this->pedidoFields())));

        $this->assertStringContainsString('mais de uma vez', $this->rejectedMessage([
            ['op' => 'layout_form', 'stage' => 'pedido', 'sections' => [
                ['title' => 'X', 'fieldKeys' => ['descricao']],
                ['title' => 'Y', 'fieldKeys' => ['descricao']],
            ]],
        ], $this->context($this->pedidoFields())));
    }

    public function test_layout_over_a_conditional_container_is_rejected_without_touching_anything(): void
    {
        foreach (['panel', 'fieldset', 'columns', 'well'] as $kind) {
            $layout = [['kind' => $kind, 'title' => 'Detalhes', 'conditional' => true, 'children' => [
                ['kind' => 'field', 'key' => 'descricao', 'title' => 'Descrição'],
            ]]];
            $this->assertStringContainsString('condição de exibição', $this->rejectedMessage([
                ['op' => 'layout_form', 'stage' => 'pedido', 'sections' => [['title' => 'X', 'fieldKeys' => ['descricao']]]],
            ], $this->context($this->pedidoFields(), $layout)), $kind);
        }
    }

    public function test_layout_can_cite_a_field_created_in_the_same_proposal(): void
    {
        $items = (new AiProposalValidator)->validate([
            ['op' => 'add_form_field', 'stage' => 'pedido', 'field' => ['key' => 'desconto', 'label' => 'Desconto', 'type' => 'currency']],
            ['op' => 'layout_form', 'stage' => 'pedido', 'sections' => [['title' => 'Dados', 'fieldKeys' => ['descricao', 'desconto']]]],
        ], $this->context($this->pedidoFields()));

        $this->assertSame(['descricao', 'desconto'], $items[1]['op']['sections'][0]['fieldKeys']);
        $this->assertContains('i1', $items[1]['dependsOn']);
    }

    // ------------------------------------------------------------ use_form_package

    public function test_package_preview_lists_the_block_fields(): void
    {
        $items = (new AiProposalValidator)->validate([
            ['op' => 'use_form_package', 'stage' => 'pedido', 'package' => 'action-plan'],
        ], $this->context($this->pedidoFields()));

        $this->assertSame('new', $items[0]['change']);
        $this->assertSame('action-plan', $items[0]['preview']['package']['key']);
        $keys = array_column($items[0]['preview']['package']['fields'], 'key');
        $this->assertSame(['acoes', 'acao', 'responsavel', 'prazo', 'local', 'observacoes'], $keys);
    }

    public function test_package_recusals(): void
    {
        // AX 2012 não tem bloco pronto: indica add_lookup_field
        $this->assertStringContainsString('add_lookup_field', $this->rejectedMessage([
            ['op' => 'use_form_package', 'stage' => 'pedido', 'package' => 'ax2012'],
        ], $this->context($this->pedidoFields())));

        // pacote inativo (só o AX está ativo)
        $this->assertStringContainsString('não está ativo', $this->rejectedMessage([
            ['op' => 'use_form_package', 'stage' => 'pedido', 'package' => 'action-plan'],
        ], $this->context($this->pedidoFields(), [], [['key' => 'ax2012', 'name' => 'AX 2012', 'description' => '', 'ready' => false]])));

        // pacote que não existe
        $this->assertStringContainsString('não existe', $this->rejectedMessage([
            ['op' => 'use_form_package', 'stage' => 'pedido', 'package' => 'assinatura'],
        ], $this->context($this->pedidoFields())));
    }

    public function test_package_collision_is_scoped_to_the_block_key(): void
    {
        $field = fn (string $key, string $label, string $type, array $extra = []) => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'description' => '', 'placeholder' => ''] + $extra;

        // o repetidor já está no formulário
        $message = $this->rejectedMessage([
            ['op' => 'use_form_package', 'stage' => 'pedido', 'package' => 'action-plan'],
        ], $this->context([$field('descricao', 'Descrição', 'textarea'), $field('acoes', 'Plano de ação', 'datagrid'), $field('acao', 'Ação', 'textfield', ['parent' => 'acoes'])]));
        $this->assertStringContainsString('já está neste formulário', $message);

        // um campo comum chamado "acoes" colide com a chave do bloco (lista na recusa)
        $message = $this->rejectedMessage([
            ['op' => 'use_form_package', 'stage' => 'pedido', 'package' => 'action-plan'],
        ], $this->context([$field('acoes', 'Ações', 'textfield')]));
        $this->assertStringContainsString('acoes', $message);

        // as colunas internas vivem em escopo próprio: campo "acao" fora da tabela não colide
        $items = (new AiProposalValidator)->validate([
            ['op' => 'use_form_package', 'stage' => 'pedido', 'package' => 'action-plan'],
        ], $this->context([$field('acao', 'Ação avulsa', 'textfield'), $field('prazo', 'Prazo avulso', 'datetime')]));
        $this->assertSame('new', $items[0]['change']);
    }

    // ------------------------------------------------------------ add_lookup_field

    public function test_lookup_preview_names_the_source_and_the_fill(): void
    {
        $items = (new AiProposalValidator)->validate([
            ['op' => 'add_lookup_field', 'stage' => 'pedido', 'field' => ['key' => 'material', 'label' => 'Material (AX)'], 'source' => 'item', 'fill' => ['itemDescription' => 'descricao']],
        ], $this->context($this->pedidoFields()));

        $this->assertSame('new', $items[0]['change']);
        $lookup = $items[0]['preview']['lookup'];
        $this->assertSame('Código do item → Material', $lookup['sourceLabel']);
        $this->assertSame('AX', $lookup['system']);
        $this->assertSame([['sourceFieldLabel' => 'Descrição do material', 'targetKey' => 'descricao', 'targetLabel' => 'Descrição']], $lookup['fill']);
        $this->assertSame('axlookup', $items[0]['preview']['field']['type']);
    }

    public function test_lookup_requires_the_ax2012_package_even_for_internal_sources(): void
    {
        // fonte interna presente, mas o pacote AX 2012 não está ativo
        $context = $this->context($this->pedidoFields(), [], [['key' => 'action-plan', 'name' => 'Plano de ação', 'description' => '', 'ready' => true]]);
        $this->assertStringContainsString('pacote Integração ativo', $this->rejectedMessage([
            ['op' => 'add_lookup_field', 'stage' => 'pedido', 'field' => ['key' => 'colaborador', 'label' => 'Colaborador'], 'source' => 'employee', 'fill' => ['name' => 'descricao']],
        ], $context));
    }

    public function test_lookup_recusals(): void
    {
        // fonte inexistente / não autorizada
        $this->assertStringContainsString('não autorizada', $this->rejectedMessage([
            ['op' => 'add_lookup_field', 'stage' => 'pedido', 'field' => ['key' => 'material', 'label' => 'Material'], 'source' => 'estoque', 'fill' => ['itemDescription' => 'descricao']],
        ], $this->context($this->pedidoFields())));

        // campo de origem serverOnly fora do fill
        $this->assertStringContainsString('só no servidor', $this->rejectedMessage([
            ['op' => 'add_lookup_field', 'stage' => 'pedido', 'field' => ['key' => 'colaborador', 'label' => 'Colaborador'], 'source' => 'employee', 'fill' => ['userId' => 'descricao']],
        ], $this->context($this->pedidoFields())));

        // campo da fonte que não existe
        $this->assertStringContainsString('não tem o campo', $this->rejectedMessage([
            ['op' => 'add_lookup_field', 'stage' => 'pedido', 'field' => ['key' => 'material', 'label' => 'Material'], 'source' => 'item', 'fill' => ['estoque' => 'descricao']],
        ], $this->context($this->pedidoFields())));

        // destino que ainda não existe
        $this->assertStringContainsString('não existe (ainda)', $this->rejectedMessage([
            ['op' => 'add_lookup_field', 'stage' => 'pedido', 'field' => ['key' => 'material', 'label' => 'Material'], 'source' => 'item', 'fill' => ['itemDescription' => 'novo_campo']],
        ], $this->context($this->pedidoFields())));
    }

    public function test_lookup_fill_target_must_be_created_before_it_in_the_proposal(): void
    {
        // destino criado DEPOIS da consulta: recusa
        $this->assertStringContainsString('não existe (ainda)', $this->rejectedMessage([
            ['op' => 'add_lookup_field', 'stage' => 'pedido', 'field' => ['key' => 'material', 'label' => 'Material'], 'source' => 'item', 'fill' => ['itemDescription' => 'destino']],
            ['op' => 'add_form_field', 'stage' => 'pedido', 'field' => ['key' => 'destino', 'label' => 'Destino', 'type' => 'textfield']],
        ], $this->context($this->pedidoFields())));

        // destino criado antes: vale, e a consulta depende do item que o cria
        $items = (new AiProposalValidator)->validate([
            ['op' => 'add_form_field', 'stage' => 'pedido', 'field' => ['key' => 'destino', 'label' => 'Destino', 'type' => 'textfield']],
            ['op' => 'add_lookup_field', 'stage' => 'pedido', 'field' => ['key' => 'material', 'label' => 'Material'], 'source' => 'item', 'fill' => ['itemDescription' => 'destino']],
        ], $this->context($this->pedidoFields()));
        $this->assertContains('i1', $items[1]['dependsOn']);
    }

    public function test_context_packages_and_lookup_sources_carry_no_connection_data(): void
    {
        $this->setPackages(['ax2012', 'action-plan']);

        $packages = AiContextBuilder::formPackages();
        $byKey = collect($packages)->keyBy('key');
        $this->assertSame(['key' => 'ax2012', 'name' => 'Integração', 'description' => $byKey['ax2012']['description'], 'ready' => false], $byKey['ax2012']);
        $this->assertTrue($byKey['action-plan']['ready']);
        foreach ($packages as $package) {
            $this->assertSame(['key', 'name', 'description', 'ready'], array_keys($package));
        }

        $sources = AiContextBuilder::lookupSources();
        $this->assertNotSame([], $sources);
        foreach ($sources as $source) {
            $this->assertSame(['key', 'label', 'system', 'fields'], array_keys($source));
            foreach ($source['fields'] as $field) {
                $this->assertSame(['key', 'label', 'serverOnly'], array_keys($field));
            }
        }
        $employee = collect($sources)->firstWhere('key', 'employee');
        $this->assertNotNull($employee);
        $flags = collect($employee['fields'])->mapWithKeys(fn ($f) => [$f['key'] => $f['serverOnly']]);
        $this->assertFalse($flags['name']);
        $this->assertTrue($flags['userId']);
        $this->assertTrue($flags['managerUserId']);
    }

    // ------------------------------------------------------------ aplicação (mock)

    public function test_mock_layout_applies_panels_preserving_components_and_one_undo_restores(): void
    {
        $this->enable();
        $this->seedForm([
            FormioBuilder::text('descricao', 'Descrição', ['required' => true]),
            FormioBuilder::number('valor', 'Valor'),
            FormioBuilder::date('data_pedido', 'Data'),
        ]);
        $before = DraftSnapshot::take($this->version());
        $componentsBefore = FormioSchema::dataComponents((array) ($this->schema()['components'] ?? []));
        $hashBefore = FormioSchema::hash($this->schema());

        $c = $this->ask('#mock:layout organize o formulário');
        $this->assertSame('proposal', $c['status']);
        $this->applyAll($c);

        $schema = $this->schema();
        $this->assertNotSame($hashBefore, FormioSchema::hash($schema), 'o hash muda só pela posição');
        // cada componente de dado é idêntico ao original, exceto pela posição
        $this->assertSame($componentsBefore, FormioSchema::dataComponents((array) ($schema['components'] ?? [])));
        // o sanitizador aceita o resultado sem mudar a saída dele
        $this->assertSame($schema, (new FormioSchemaSanitizer)->sanitize($schema));
        // as seções viraram painéis no topo
        $panels = array_filter((array) ($schema['components'] ?? []), fn ($x) => ($x['type'] ?? null) === 'panel');
        $this->assertNotSame([], $panels);

        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_mock_package_inserts_the_editor_block_and_one_undo_restores(): void
    {
        $this->enable();
        $this->setPackages(['ax2012', 'action-plan']);
        $this->seedForm([FormioBuilder::text('descricao', 'Descrição', ['required' => true])]);
        $before = DraftSnapshot::take($this->version());

        $c = $this->ask('#mock:package inclua o plano de ação');
        $this->assertSame('proposal', $c['status']);
        $this->applyAll($c);

        $grid = collect(FormioSchema::dataComponents((array) ($this->schema()['components'] ?? [])))->firstWhere('key', 'acoes');
        $this->assertNotNull($grid);
        $block = (new FormioSchemaSanitizer)->sanitize(['components' => [FormPackages::blocks()[FormPackages::ACTION_PLAN]]])['components'][0];
        $this->assertSame($block, $grid, 'o bloco inserido é o mesmo que a paleta do editor insere');
        $this->assertSame(['acao', 'responsavel', 'prazo', 'local', 'observacoes'], array_column(FormioSchema::dataComponents((array) ($grid['components'] ?? [])), 'key'));

        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_mock_lookup_applies_the_fillmap_and_one_undo_restores(): void
    {
        $this->enable();
        $this->setPackages(['ax2012', 'action-plan']);
        $this->seedForm([FormioBuilder::text('nome', 'Nome do colaborador')]);
        $before = DraftSnapshot::take($this->version());

        $c = $this->ask('#mock:lookup consulte o colaborador');
        $this->assertSame('proposal', $c['status']);
        $this->applyAll($c);

        $lookup = collect(FormioSchema::dataComponents((array) ($this->schema()['components'] ?? [])))->firstWhere('type', 'axlookup');
        $this->assertNotNull($lookup);
        $contextSources = collect(AiContextBuilder::lookupSources())->keyBy('key');
        $this->assertTrue($contextSources->has($lookup['lookupSource']));
        $this->assertCount(1, $lookup['fillMap']);
        $this->assertSame('nome', $lookup['fillMap'][0]['to']);
        $from = collect($contextSources[$lookup['lookupSource']]['fields'])->firstWhere('key', $lookup['fillMap'][0]['from']);
        $this->assertNotNull($from);
        $this->assertFalse($from['serverOnly'], 'o preenchimento nunca usa campo serverOnly');

        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_context_carries_the_layout_tree_with_conditional_containers_marked(): void
    {
        $this->seedForm([
            FormioBuilder::text('tipo', 'Tipo'),
            FormioBuilder::panel('Detalhes', [FormioBuilder::text('descricao', 'Descrição')], ['when' => ['tipo' => 'x']]),
        ]);

        $context = app(AiContextBuilder::class)->build($this->version());
        $stage = collect($context['stages'])->firstWhere('key', $this->firstTask()->stage_key);
        $this->assertNotNull($stage);
        $this->assertArrayHasKey('layout', $stage);
        $panel = collect($stage['layout'])->firstWhere('kind', 'panel');
        $this->assertNotNull($panel);
        $this->assertTrue($panel['conditional'] ?? false);
        $this->assertSame('descricao', $panel['children'][0]['key']);
    }
}
