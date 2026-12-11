<?php

namespace Tests\Feature;

use App\Ai\AiAgentService;
use App\Ai\AiContextBuilder;
use App\Ai\AiFieldSpec;
use App\Ai\AiPrompt;
use App\Ai\AiProposalApplier;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Flow\FormSchemaService;
use App\Flow\History\DraftSnapshot;
use App\Flow\StageService;
use App\Forms\FormioSchema;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agente de BPMN (B06): campos com a paleta completa, validação, regra de exibição e campo calculado. */
class AiFieldsTest extends TestCase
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

    /** @return list<array<string,mixed>> componentes de dados do formulário da primeira tarefa */
    private function components(): array
    {
        return FormioSchema::dataComponents((array) ($this->firstTask()->fresh()->form->schema['components'] ?? []));
    }

    /** @return array<string,mixed> */
    private function field(string $key): array
    {
        return collect($this->components())->firstWhere('key', $key) ?? $this->fail('campo '.$key.' não existe');
    }

    // ------------------------------------------------------------ validador

    /** @return array<string,mixed> */
    private function context(): array
    {
        $field = fn (string $key, string $label, string $type, array $extra = []) => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'description' => '', 'placeholder' => ''] + $extra;
        $task = fn (string $key, string $name, array $fields) => ['key' => $key, 'name' => $name, 'description' => '', 'type' => 'user_task', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => $fields,
            'config' => ['sla' => null, 'reminders' => null, 'operation' => null, 'timer' => null]];
        $options = [['label' => 'Passagem', 'value' => 'passagem'], ['label' => 'Hospedagem', 'value' => 'hospedagem'], ['label' => 'Outro', 'value' => 'outro']];

        return [
            'flow' => ['name' => 'Despesas'],
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'description' => '', 'type' => 'start', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => []],
                $task('pedido', 'Pedido', [
                    $field('quantidade', 'Quantidade', 'number'),
                    $field('preco', 'Preço unitário', 'currency'),
                    $field('data_ida', 'Data de ida', 'datetime'),
                    $field('data_volta', 'Data de volta', 'datetime'),
                    $field('total', 'Total', 'currency', ['calculation' => ['op' => 'multiply', 'args' => [['field' => 'quantidade'], ['field' => 'preco']]]]),
                    $field('tipo', 'Tipo de despesa', 'select', ['options' => $options]),
                    $field('obs', 'Observação', 'textfield', ['validate' => ['minLength' => 3, 'maxLength' => 20]]),
                ]),
                $task('depois', 'Depois', []),
                ['key' => 'fim', 'name' => 'Fim', 'description' => '', 'type' => 'end', 'group' => null, 'assignment' => ['mode' => 'group'], 'fields' => [], 'config' => []],
            ],
            'routes' => [
                ['from' => 'inicio', 'to' => 'pedido', 'label' => null, 'condition' => null, 'default' => false],
                ['from' => 'pedido', 'to' => 'depois', 'label' => 'Passagem', 'condition' => ['match' => 'all', 'rules' => [['field' => 'tipo', 'operator' => 'eq', 'value' => 'passagem']]], 'default' => false],
                ['from' => 'depois', 'to' => 'fim', 'label' => null, 'condition' => null, 'default' => false],
            ],
            'groups' => [['key' => 'COMPRAS', 'name' => 'Compras']],
            'operations' => [],
            'businessCalendar' => false,
        ];
    }

    /** @param array<string,mixed> $field @return array<string,mixed> */
    private function add(array $field, ?array $context = null): array
    {
        return (new AiProposalValidator)->validate([['op' => 'add_form_field', 'stage' => 'pedido', 'field' => $field + ['required' => false]]], $context ?? $this->context())[0];
    }

    /** @param array<string,mixed> $op @return array<string,mixed> */
    private function update(array $op, ?array $context = null): array
    {
        return (new AiProposalValidator)->validate([['op' => 'update_form_field', 'stage' => 'pedido'] + $op], $context ?? $this->context())[0];
    }

    /** @param array<string,mixed> $op */
    private function rejects(array $op, ?array $context = null, string $code = 'invalid'): string
    {
        try {
            (new AiProposalValidator)->validate([$op], $context ?? $this->context());
        } catch (AiProposalRejected $e) {
            $this->assertSame($code, $e->kind);

            return $e->getMessage();
        }
        $this->fail('a operação devia ser recusada: '.json_encode($op));
    }

    private function rejectsAdd(array $field, ?array $context = null): string
    {
        return $this->rejects(['op' => 'add_form_field', 'stage' => 'pedido', 'field' => $field + ['required' => false]], $context);
    }

    private function rejectsUpdate(array $op, ?array $context = null): string
    {
        return $this->rejects(['op' => 'update_form_field', 'stage' => 'pedido'] + $op, $context);
    }

    public function test_every_new_type_becomes_a_form_field_item_with_a_normalized_operation(): void
    {
        foreach (['currency', 'phoneNumber', 'time', 'cpf', 'cnpj', 'cep', 'consent', 'file'] as $type) {
            $item = $this->add(['key' => 'campo_'.strtolower($type), 'label' => 'Campo '.$type, 'type' => $type, 'required' => true]);
            $this->assertSame(['form_field', 'new'], [$item['type'], $item['change']], $type);
            $this->assertSame($type, $item['preview']['field']['type']);
            $this->assertTrue($item['preview']['field']['required']);
            $this->assertSame($type, $item['op']['field']['type']);
        }
        $list = $this->add(['key' => 'categoria', 'label' => 'Categoria', 'type' => 'radio', 'options' => [['label' => 'Ação Única'], ['label' => 'Contínua', 'value' => 'cont']]]);
        $this->assertSame([['label' => 'Ação Única', 'value' => 'acao_unica'], ['label' => 'Contínua', 'value' => 'cont']], $list['preview']['field']['options']);
        $this->assertSame($list['preview']['field']['options'], $list['op']['field']['options']);
        foreach (['select', 'selectboxes'] as $type) {
            $this->assertSame($type, $this->add(['key' => 'lista_'.$type, 'label' => 'Lista', 'type' => $type, 'options' => ['Sim', 'Não']])['preview']['field']['type']);
        }
    }

    public function test_limits_visibility_and_calculation_are_described_in_portuguese(): void
    {
        $text = $this->add(['key' => 'codigo', 'label' => 'Código', 'type' => 'textfield', 'minLength' => 3, 'maxLength' => 20])['preview']['field'];
        $this->assertSame(['minLength' => 3, 'maxLength' => 20], $text['validate']);
        $this->assertSame('mínimo 3 e máximo 20 caracteres', $text['validateText']);
        $this->assertSame('máximo 10', $this->add(['key' => 'qtd', 'label' => 'Quantidade', 'type' => 'number', 'max' => 10])['preview']['field']['validateText']);

        $visible = $this->add(['key' => 'justificativa', 'label' => 'Justificativa', 'type' => 'textarea',
            'visible' => ['show' => true, 'conjunction' => 'all', 'conditions' => [['field' => 'tipo', 'operator' => 'isEqual', 'value' => 'Outro']]]]);
        $this->assertSame('Aparece quando Tipo de despesa é igual a Outro', $visible['preview']['field']['visible']);
        $this->assertSame('outro', $visible['op']['field']['visible']['conditions'][0]['value'], 'o rótulo da opção vira o valor');

        $any = $this->add(['key' => 'extra', 'label' => 'Extra', 'type' => 'textfield',
            'visible' => ['show' => false, 'conjunction' => 'any', 'conditions' => [['field' => 'quantidade', 'operator' => 'greaterThan', 'value' => 5], ['field' => 'obs', 'operator' => 'isEmpty']]]]);
        $this->assertSame('Fica escondido quando Quantidade é maior que 5 ou Observação está vazio', $any['preview']['field']['visible']);

        $calc = $this->add(['key' => 'dobro', 'label' => 'Dobro', 'type' => 'number', 'required' => true, 'calculation' => ['op' => 'multiply', 'args' => [['field' => 'quantidade'], ['number' => 2]]]]);
        $this->assertSame('= Quantidade × 2', $calc['preview']['field']['calculation']);
        $this->assertFalse($calc['op']['field']['required'], 'campo calculado nunca é preenchido à mão');
        $this->assertSame('= o menor entre Quantidade e Preço unitário', $this->add(['key' => 'menor', 'label' => 'Menor', 'type' => 'number', 'calculation' => ['op' => 'min', 'args' => [['field' => 'quantidade'], ['field' => 'preco']]]])['preview']['field']['calculation']);
        $this->assertSame('= dias entre Data de ida e Data de volta', $this->add(['key' => 'dias', 'label' => 'Dias', 'type' => 'number', 'calculation' => ['op' => 'dateDiffDays', 'from' => 'data_ida', 'to' => 'data_volta']])['preview']['field']['calculation']);
    }

    public function test_unsupported_unknown_and_free_form_properties_are_refused(): void
    {
        foreach (['person', 'axlookup', 'datagrid', 'panel'] as $type) {
            $message = $this->rejects(['op' => 'add_form_field', 'stage' => 'pedido', 'field' => ['key' => 'x', 'label' => 'X', 'type' => $type, 'required' => false]], null, 'unsupported');
            $this->assertStringContainsString(AiFieldSpec::typeName($type), $message);
        }
        $this->assertStringContainsString('não oferece', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'telepatia']));
        foreach (['pattern', 'custom', 'customConditional', 'calculateValue', 'inputMask', 'searchable', 'unique', 'validate'] as $prop) {
            $this->assertStringContainsString(AiFieldSpec::propName($prop), $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'textfield', $prop => 'qualquer coisa']), $prop);
        }
        // propriedade que existe para outro tipo
        $this->assertStringContainsString('mínimo de caracteres', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'number', 'minLength' => 3]));
        $this->assertStringContainsString('valor mínimo', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'min' => 3]));
        $this->assertStringContainsString('opções', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'options' => ['a', 'b']]));
        $this->assertStringContainsString('fórmula', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'calculation' => ['number' => 1]]));
        $this->assertStringContainsString('tamanho máximo do arquivo', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'maxSizeMb' => 5]));
        $this->assertStringContainsString('inválido', $this->rejectsAdd(['key' => 'tmsaX', 'label' => 'X', 'type' => 'textfield']));
        $this->assertStringContainsString('já existe', $this->rejectsAdd(['key' => 'quantidade', 'label' => 'X', 'type' => 'textfield']));
    }

    public function test_lists_limits_and_files_refuse_invalid_values(): void
    {
        $list = fn ($options) => $this->rejectsAdd(['key' => 'lista', 'label' => 'Lista', 'type' => 'select', 'options' => $options]);
        $this->assertStringContainsString('2 a 50', $list([]));
        $this->assertStringContainsString('2 a 50', $list([['label' => 'Só uma']]));
        $this->assertStringContainsString('2 a 50', $list(array_map(fn ($n) => ['label' => 'Item '.$n], range(1, 51))));
        $this->assertStringContainsString('repetida', $list([['label' => 'Passagem'], ['label' => 'Hospedagem'], ['label' => 'Passagem']]));
        $this->assertStringContainsString('repetida', $list([['label' => 'Um', 'value' => 'a'], ['label' => 'Dois', 'value' => 'a']]));
        $this->assertStringContainsString('repetida', $list([['label' => 'Ação'], ['label' => 'Acao']]), 'rótulos que só diferem no acento têm o mesmo valor');
        $this->assertStringContainsString('"label"', $list([['label' => 'A', 'cor' => 'azul'], ['label' => 'B']]));
        $this->assertStringContainsString('obrigatório', $list([['label' => ''], ['label' => 'B']]));
        $this->assertStringContainsString('2 a 50', $this->rejectsAdd(['key' => 'lista', 'label' => 'Lista', 'type' => 'radio']));

        $this->assertStringContainsString('0 a 5000', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'maxLength' => 9000]));
        $this->assertStringContainsString('0 a 5000', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'minLength' => -1]));
        $this->assertStringContainsString('mínimo não pode ser maior', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'minLength' => 10, 'maxLength' => 5]));
        $this->assertStringContainsString('mínimo não pode ser maior', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'number', 'min' => 10, 'max' => 5]));
        $this->assertStringContainsString('precisa ser um número', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'number', 'min' => 'dez']));
        $this->assertStringContainsString('1 a 20', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'file', 'maxSizeMb' => 500]));
        $this->assertStringContainsString('verdadeiro ou falso', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'file', 'multiple' => 'sim']));
    }

    public function test_visibility_rules_refuse_what_the_form_cannot_evaluate(): void
    {
        $visible = fn (array $c, string $key = 'novo') => $this->rejectsAdd(['key' => $key, 'label' => 'Novo', 'type' => 'textfield', 'visible' => $c]);
        $one = fn (array $cond) => ['show' => true, 'conjunction' => 'all', 'conditions' => [$cond]];

        $this->assertStringContainsString('não existe', $visible($one(['field' => 'fantasma', 'operator' => 'isEqual', 'value' => 'a'])));
        $this->assertStringContainsString('Operador', $visible($one(['field' => 'quantidade', 'operator' => 'parecido', 'value' => 'a'])));
        $this->assertStringContainsString('numérico', $visible($one(['field' => 'quantidade', 'operator' => 'greaterThan', 'value' => 'muito'])));
        $this->assertStringContainsString('valor simples', $visible($one(['field' => 'quantidade', 'operator' => 'isEqual', 'value' => ['a']])));
        $this->assertStringContainsString('não existe nas opções', $visible($one(['field' => 'tipo', 'operator' => 'isEqual', 'value' => 'Viagem'])));
        $this->assertStringContainsString('1 a 10', $visible(['show' => true, 'conjunction' => 'all', 'conditions' => []]));
        $this->assertStringContainsString('1 a 10', $visible(['show' => true, 'conjunction' => 'all', 'conditions' => array_fill(0, 11, ['field' => 'quantidade', 'operator' => 'isEmpty'])]));
        $this->assertStringContainsString('conjunção', $visible(['show' => true, 'conjunction' => 'xor', 'conditions' => [['field' => 'quantidade', 'operator' => 'isEmpty']]]));
        $this->assertStringContainsString('verdadeiro ou falso', $visible(['show' => 'sim', 'conjunction' => 'all', 'conditions' => [['field' => 'quantidade', 'operator' => 'isEmpty']]]));
        $this->assertStringContainsString('só "show"', $visible(['show' => true, 'js' => 'x', 'conditions' => [['field' => 'quantidade', 'operator' => 'isEmpty']]]));
        $this->assertStringContainsString('"field"', $visible($one(['field' => 'quantidade', 'operator' => 'isEmpty', 'custom' => 'x'])));
        // um campo não depende de si mesmo, e uma regra só enxerga o formulário da própria etapa
        $this->assertStringContainsString('si mesmo', $this->rejectsUpdate(['key' => 'quantidade', 'visible' => $one(['field' => 'quantidade', 'operator' => 'isEmpty'])]));
        $this->assertStringContainsString('não existe', $this->rejectsAdd(['key' => 'novo', 'label' => 'Novo', 'type' => 'textfield', 'visible' => $one(['field' => 'campo_de_outra_etapa', 'operator' => 'isEmpty'])]));
    }

    public function test_calculated_fields_refuse_invalid_formulas_references_and_cycles(): void
    {
        $calc = fn (array $formula, string $type = 'number', string $key = 'novo') => $this->rejectsAdd(['key' => $key, 'label' => 'Novo', 'type' => $type, 'calculation' => $formula]);

        $this->assertStringContainsString('fórmula', $this->rejectsAdd(['key' => 'x', 'label' => 'X', 'type' => 'datetime', 'calculation' => ['number' => 1]]));
        $this->assertStringContainsString('Fórmula inválida', $calc(['op' => 'js', 'args' => []]));
        $this->assertStringContainsString('Fórmula inválida', $calc(['op' => 'divide', 'args' => [['number' => 1]]]));
        $this->assertStringContainsString('não existe neste formulário', $calc(['op' => 'add', 'args' => [['field' => 'fantasma'], ['number' => 1]]]));
        $this->assertStringContainsString('só entram campos de número ou moeda', $calc(['op' => 'add', 'args' => [['field' => 'obs'], ['number' => 1]]]));
        $this->assertStringContainsString('campos de data', $calc(['op' => 'dateDiffDays', 'from' => 'quantidade', 'to' => 'data_volta']));
        $this->assertStringContainsString('soma de coluna', $calc(['op' => 'sumColumn', 'field' => 'tabela', 'column' => 'valor']));
        $this->assertStringContainsString('próprio campo', $calc(['op' => 'add', 'args' => [['field' => 'novo'], ['number' => 1]]]));
        // total já é calculado a partir de quantidade; fazer quantidade depender de total fecha um ciclo
        $this->assertStringContainsString('ciclo', $this->rejectsUpdate(['key' => 'quantidade', 'calculation' => ['op' => 'add', 'args' => [['field' => 'total'], ['number' => 1]]]]));
        $this->assertStringContainsString('o tipo não mudam', $this->rejectsUpdate(['key' => 'obs', 'calculation' => ['number' => 1]]));
    }

    public function test_updates_replace_options_keeping_values_and_describe_before_and_after(): void
    {
        $item = $this->update(['key' => 'tipo', 'options' => [['label' => 'Passagem'], ['label' => 'Refeição'], ['label' => 'Outro', 'value' => 'outro'], ['label' => 'Transporte']]]);
        // "Hospedagem" sai; ninguém a usa. O valor de "Passagem" e "Outro" continua.
        $this->assertSame(['options'], $item['preview']['changes']);
        $this->assertSame(['passagem', 'refeicao', 'outro', 'transporte'], array_column($item['op']['options'], 'value'));
        $this->assertSame(['passagem', 'hospedagem', 'outro'], array_column($item['preview']['before']['options'], 'value'));
        $this->assertSame(array_column($item['op']['options'], 'label'), array_column($item['preview']['after']['options'], 'label'));
        $this->assertSame('changed', $item['change']);
    }

    public function test_updates_change_limits_visibility_and_calculation_and_clear_them_with_null(): void
    {
        $limits = $this->update(['key' => 'obs', 'maxLength' => 40]);
        $this->assertSame(['validate'], $limits['preview']['changes']);
        $this->assertSame(['minLength' => 3, 'maxLength' => 20], $limits['preview']['before']['validate']);
        $this->assertSame(['minLength' => 3, 'maxLength' => 40], $limits['preview']['after']['validate']);
        $this->assertSame(40, $limits['op']['maxLength']);
        $this->assertSame(['validate'], $this->update(['key' => 'obs', 'minLength' => null])['preview']['changes']);

        $visible = $this->update(['key' => 'obs', 'visible' => ['show' => true, 'conjunction' => 'all', 'conditions' => [['field' => 'tipo', 'operator' => 'isNotEmpty']]]]);
        $this->assertNull($visible['preview']['before']['visible']);
        $this->assertSame('Aparece quando Tipo de despesa não está vazio', $visible['preview']['after']['visible']);
        $this->assertSame('Aparece quando Tipo de despesa não está vazio', $visible['preview']['field']['visible']);

        $context = $this->context();
        $context['stages'][1]['fields'][6]['visible'] = ['show' => true, 'conjunction' => 'all', 'conditions' => [['field' => 'tipo', 'operator' => 'isEqual', 'value' => 'outro']]];
        $cleared = $this->update(['key' => 'obs', 'visible' => null], $context);
        $this->assertSame('Aparece quando Tipo de despesa é igual a Outro', $cleared['preview']['before']['visible']);
        $this->assertNull($cleared['preview']['after']['visible']);
        $this->assertArrayNotHasKey('visible', $cleared['preview']['field']);

        $calc = $this->update(['key' => 'total', 'calculation' => ['op' => 'add', 'args' => [['field' => 'quantidade'], ['field' => 'preco']]]]);
        $this->assertSame('= Quantidade × Preço unitário', $calc['preview']['before']['calculation']);
        $this->assertSame('= Quantidade + Preço unitário', $calc['preview']['after']['calculation']);
        $this->assertNull($this->update(['key' => 'total', 'calculation' => null])['preview']['after']['calculation']);
    }

    public function test_updates_refuse_what_the_form_or_the_flow_depends_on(): void
    {
        // a rota "Passagem" usa o valor passagem
        $this->assertStringContainsString('condição da rota de "Pedido" para "Depois"', $this->rejectsUpdate(['key' => 'tipo', 'options' => [['label' => 'Hospedagem'], ['label' => 'Outro']]]));
        // renomear o rótulo mantendo o valor continua valendo
        $this->assertSame(['options'], $this->update(['key' => 'tipo', 'options' => [['label' => 'Passagem aérea', 'value' => 'passagem'], ['label' => 'Hospedagem'], ['label' => 'Outro']]])['preview']['changes']);

        // regra de exibição de outro campo
        $context = $this->context();
        $context['routes'][1]['condition'] = null;
        $context['stages'][1]['fields'][6]['visible'] = ['show' => true, 'conjunction' => 'all', 'conditions' => [['field' => 'tipo', 'operator' => 'isEqual', 'value' => 'outro']]];
        $this->assertStringContainsString('regra de exibição do campo "Observação"', $this->rejectsUpdate(['key' => 'tipo', 'options' => [['label' => 'Passagem'], ['label' => 'Hospedagem']]], $context));

        // regra de decisão
        $context = $this->context();
        $context['routes'][1]['condition'] = null;
        $context['decisionFields'] = ['tipo'];
        $this->assertStringContainsString('regra de decisão', $this->rejectsUpdate(['key' => 'tipo', 'options' => [['label' => 'Passagem'], ['label' => 'Hospedagem']]], $context));

        // lista cortada no contexto, campo que não é lista, tipo e chave
        $context = $this->context();
        $context['stages'][1]['fields'][5]['optionsTruncated'] = true;
        $this->assertStringContainsString('longa demais', $this->rejectsUpdate(['key' => 'tipo', 'options' => [['label' => 'A'], ['label' => 'B']]], $context));
        $this->assertStringContainsString('o tipo não mudam', $this->rejectsUpdate(['key' => 'obs', 'options' => [['label' => 'A'], ['label' => 'B']]]));
        $this->assertStringContainsString('o tipo não mudam', $this->rejectsUpdate(['key' => 'obs', 'type' => 'number']));
        $this->assertStringContainsString('o tipo não mudam', $this->rejectsUpdate(['key' => 'obs', 'minLength' => 1, 'min' => 2]));
        $this->assertStringContainsString('já está assim', $this->rejectsUpdate(['key' => 'obs', 'minLength' => 3, 'maxLength' => 20]));
        $this->assertStringContainsString('mínimo não pode ser maior', $this->rejectsUpdate(['key' => 'obs', 'minLength' => 30]));
    }

    public function test_a_field_created_earlier_in_the_proposal_can_feed_a_visibility_rule_and_a_formula(): void
    {
        $items = (new AiProposalValidator)->validate([
            ['op' => 'add_form_field', 'stage' => 'pedido', 'field' => ['key' => 'categoria', 'label' => 'Categoria', 'type' => 'radio', 'options' => ['Hardware', 'Software']]],
            ['op' => 'add_form_field', 'stage' => 'pedido', 'field' => ['key' => 'licencas', 'label' => 'Licenças', 'type' => 'number',
                'visible' => ['show' => true, 'conjunction' => 'all', 'conditions' => [['field' => 'categoria', 'operator' => 'isEqual', 'value' => 'Software']]]]],
            ['op' => 'add_form_field', 'stage' => 'pedido', 'field' => ['key' => 'custo', 'label' => 'Custo', 'type' => 'currency', 'calculation' => ['op' => 'multiply', 'args' => [['field' => 'licencas'], ['field' => 'preco']]]]],
        ], $this->context());
        $this->assertSame('Aparece quando Categoria é igual a Software', $items[1]['preview']['field']['visible']);
        $this->assertSame('software', $items[1]['op']['field']['visible']['conditions'][0]['value']);
        $this->assertSame('= Licenças × Preço unitário', $items[2]['preview']['field']['calculation']);
    }

    // ------------------------------------------------------------ contexto

    public function test_the_context_carries_options_limits_visibility_and_calculation_but_never_free_form_rules(): void
    {
        $task = $this->firstTask();
        $form = $task->form;
        $schema = (array) $form->schema;
        $schema['components'] = [
            ['type' => 'select', 'key' => 'tipo_despesa', 'label' => 'Tipo de despesa', 'input' => true, 'dataSrc' => 'values', 'data' => ['values' => [['label' => 'Passagem', 'value' => 'passagem'], ['label' => 'Outro', 'value' => 'outro']]]],
            ['type' => 'textfield', 'key' => 'obs', 'label' => 'Observação', 'input' => true, 'validate' => ['minLength' => 3, 'maxLength' => 20, 'pattern' => '^[A-Z]+$', 'custom' => 'valid = true', 'required' => true],
                'conditional' => ['show' => true, 'conjunction' => 'any', 'conditions' => [['component' => 'tipo_despesa', 'operator' => 'isEqual', 'value' => 'outro']]]],
            ['type' => 'number', 'key' => 'a', 'label' => 'A', 'input' => true],
            ['type' => 'number', 'key' => 'dobro', 'label' => 'Dobro', 'input' => true, 'calculation' => ['op' => 'multiply', 'args' => [['field' => 'a'], ['number' => 2]]]],
            ['type' => 'textfield', 'key' => 'antigo', 'label' => 'Antigo', 'input' => true, 'conditional' => ['show' => true, 'when' => 'tipo_despesa', 'eq' => 'passagem']],
        ];
        app(FormSchemaService::class)->save($form, $schema, null, $this->dev('designer'));

        $context = app(AiContextBuilder::class)->build($this->version());
        $fields = collect(collect($context['stages'])->firstWhere('key', $task->stage_key)['fields'])->keyBy('key');
        $this->assertSame([['label' => 'Passagem', 'value' => 'passagem'], ['label' => 'Outro', 'value' => 'outro']], $fields['tipo_despesa']['options']);
        $this->assertSame(['minLength' => 3, 'maxLength' => 20], $fields['obs']['validate']);
        $this->assertSame(['show' => true, 'conjunction' => 'any', 'conditions' => [['field' => 'tipo_despesa', 'operator' => 'isEqual', 'value' => 'outro']]], $fields['obs']['visible']);
        $this->assertSame(['show' => true, 'conjunction' => 'all', 'conditions' => [['field' => 'tipo_despesa', 'operator' => 'isEqual', 'value' => 'passagem']]], $fields['antigo']['visible'], 'o formato antigo (when/eq) vira a mesma regra');
        $this->assertSame(['op' => 'multiply', 'args' => [['field' => 'a'], ['number' => 2]]], $fields['dobro']['calculation']);
        $this->assertArrayNotHasKey('visible', $fields['a']);
        $json = (string) json_encode($context, JSON_UNESCAPED_UNICODE);
        foreach (['pattern', '^[A-Z]+$', '"custom":', 'valid = true'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json, $forbidden);
        }
    }

    public function test_long_lists_are_cut_in_the_context_and_the_agent_cannot_edit_them(): void
    {
        $stages = [];
        $field = fn (int $n) => ['key' => 'lista_'.$n, 'label' => 'Lista '.$n, 'type' => 'select', 'options' => array_map(fn ($i) => ['label' => 'Item '.$i, 'value' => 'i'.$i], range(1, 50))];
        foreach (range(1, 8) as $n) {
            $stages[] = $field($n);
        }
        $reflection = new \ReflectionMethod(AiContextBuilder::class, 'limitOptions');
        $cut = $reflection->invoke(null, [['key' => 'a', 'fields' => $stages]])[0]['fields'];
        $this->assertCount(50, $cut[5]['options'], '6 listas de 50 = 300, dentro do teto');
        $this->assertArrayNotHasKey('optionsTruncated', $cut[5]);
        $this->assertTrue($cut[6]['optionsTruncated']);
        $this->assertSame(50, $cut[6]['optionsCount']);
        $this->assertCount(AiFieldSpec::CONTEXT_OPTIONS_PER_FIELD_WHEN_CUT, $cut[6]['options']);
    }

    public function test_the_prompt_explains_the_new_types_and_the_free_form_limits(): void
    {
        $prompt = AiPrompt::system();
        foreach (['currency', 'phoneNumber', 'cpf', 'consent', 'selectboxes', 'visible', 'calculation', 'optionsTruncated', 'snake_case', 'NUNCA escreva JavaScript'] as $needle) {
            $this->assertStringContainsString($needle, $prompt, $needle);
        }
        $this->assertSame('2026-12-o', AiPrompt::VERSION);
    }

    // ------------------------------------------------------------ aplicação

    public function test_applying_a_list_creates_a_valid_component_and_one_undo_restores_the_draft(): void
    {
        $this->enable();
        $before = DraftSnapshot::take($this->version());
        $c = $this->ask('#mock:field_select Tipo de despesa');
        $this->assertSame('proposal', $c['status']);
        $this->assertSame('select', $c['proposal']['items'][0]['preview']['field']['type']);
        $this->applyAll($c);

        $field = $this->field('tipo_despesa');
        $this->assertSame('select', $field['type']);
        $this->assertSame([['label' => 'Passagem', 'value' => 'passagem'], ['label' => 'Hospedagem', 'value' => 'hospedagem'], ['label' => 'Alimentação', 'value' => 'alimentacao'], ['label' => 'Outro', 'value' => 'outro']], $field['data']['values']);
        $this->assertTrue($field['validate']['required']);
        $this->undoLast();
        $this->assertSame($before, DraftSnapshot::take($this->version()));
    }

    public function test_applying_cpf_creates_a_sensitive_field_and_calculated_and_visible_fields_survive_the_sanitizer(): void
    {
        $this->enable();
        $this->applyAll($this->ask('#mock:field_cpf'));
        $cpf = $this->field('cpf_solicitante');
        $this->assertSame(['cpf', 'true', true], [$cpf['type'], $cpf['properties']['tmsaSensitive'], $cpf['validate']['required']]);

        $this->applyAll($this->ask('#mock:field_calculated'));
        $total = $this->field('valor_total');
        $this->assertSame('currency', $total['type']);
        $this->assertSame(['op' => 'multiply', 'args' => [['field' => 'quantidade'], ['field' => 'preco_unitario']]], $total['calculation']);
        $this->assertTrue($total['disabled'], 'calculado nasce somente leitura');
        $this->assertFalse($total['validate']['required']);
        $this->assertSame(1, $this->field('quantidade')['validate']['min']);

        $this->applyAll($this->ask('#mock:field_visible'));
        $why = $this->field('justificativa');
        $this->assertSame(['show' => true, 'conjunction' => 'all', 'conditions' => [['component' => 'tipo_despesa', 'operator' => 'isEqual', 'value' => 'outro']]], $why['conditional']);
    }

    public function test_updating_keeps_the_rest_of_the_form_byte_for_byte_and_one_undo_restores_everything(): void
    {
        $this->enable();
        $this->applyAll($this->ask('#mock:field_visible'));
        $task = $this->firstTask();
        $context = app(AiContextBuilder::class)->build($this->version());
        $this->assertSame('select', collect(collect($context['stages'])->firstWhere('key', $task->stage_key)['fields'])->firstWhere('key', 'tipo_despesa')['type']);

        $before = collect($this->components())->keyBy('key')->all();
        $snapshot = DraftSnapshot::take($this->version());
        $item = $this->validateAgainstDraft(['op' => 'update_form_field', 'stage' => $task->stage_key, 'key' => 'tipo_despesa', 'options' => [['label' => 'Passagem'], ['label' => 'Hospedagem'], ['label' => 'Alimentação'], ['label' => 'Outro'], ['label' => 'Transporte']]]);
        app(AiProposalApplier::class)->apply($this->version(), $this->dev('designer'), [$item['op']]);

        $after = collect($this->components())->keyBy('key')->all();
        foreach (array_keys($before) as $key) {
            if ($key === 'tipo_despesa') {
                continue;
            }
            $this->assertSame($before[$key], $after[$key], 'campo intocado: '.$key);
        }
        $this->assertCount(5, $after['tipo_despesa']['data']['values']);
        $this->assertSame('transporte', $after['tipo_despesa']['data']['values'][4]['value']);
        $this->assertSame($before['tipo_despesa']['validate'], $after['tipo_despesa']['validate']);

        $limit = $this->validateAgainstDraft(['op' => 'update_form_field', 'stage' => $task->stage_key, 'key' => 'justificativa', 'maxLength' => 300, 'visible' => null]);
        app(AiProposalApplier::class)->apply($this->version(), $this->dev('designer'), [$limit['op']]);
        $why = $this->field('justificativa');
        $this->assertSame(300, $why['validate']['maxLength']);
        $this->assertArrayNotHasKey('conditional', $why);
        $this->assertNotSame($snapshot, DraftSnapshot::take($this->version()));
    }

    /** @param array<string,mixed> $op */
    private function validateAgainstDraft(array $op): array
    {
        return (new AiProposalValidator)->validate([$op], app(AiContextBuilder::class)->build($this->version()))[0];
    }

    public function test_a_published_form_hash_only_changes_for_the_touched_field(): void
    {
        $this->enable();
        $this->applyAll($this->ask('#mock:field_select'));
        $task = $this->firstTask();
        $withList = collect($this->components())->keyBy('key');

        $item = $this->validateAgainstDraft(['op' => 'update_form_field', 'stage' => $task->stage_key, 'key' => 'tipo_despesa', 'label' => 'Tipo da despesa']);
        app(AiProposalApplier::class)->apply($this->version(), $this->dev('designer'), [$item['op']]);
        $this->assertSame('Tipo da despesa', $this->field('tipo_despesa')['label']);
        $this->assertSame($withList['tipo_despesa']['data'], $this->field('tipo_despesa')['data']);
        $this->assertNotSame(FormioSchema::hash(['components' => [$withList['tipo_despesa']]]), FormioSchema::hash(['components' => [$this->field('tipo_despesa')]]));
    }

    public function test_stage_update_service_is_not_involved_in_field_edits(): void
    {
        // o formulário é salvo só por FormSchemaService: a configuração da etapa não muda
        $this->enable();
        $task = $this->firstTask();
        app(StageService::class)->update($task, ['config' => ['slaDays' => 5]], $this->dev('designer'));
        $config = $task->fresh()->config;
        $this->applyAll($this->ask('#mock:field_select'));
        $this->assertSame($config, $task->fresh()->config);
    }
}
