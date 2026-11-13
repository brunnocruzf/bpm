<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\FormSchemaVersion;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as S;
use App\Models\ProcessTransitionVersion;
use App\Notifications\NotificationTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** M03: o que muda da versão publicada para o rascunho, por chave estável, com selo "incompatível". */
class VersionDiffTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/definitions/compra/versions';

    private ProcessDefinitionVersion $v2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        FakeFlowable::install();
        $catalog = FlowBlueprint::create([
            'key' => 'compra', 'name' => 'Compra', 'category' => 'Compras', 'prefix' => 'CMP',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'config' => ['slaDays' => 3], 'form' => ['components' => [F::text('item', 'Item', ['required' => true]), F::text('obs', 'Observação')]]],
                ['key' => 'analise', 'name' => 'Análise', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::yesNo('ok', 'OK?', ['required' => true]), F::text('nota', 'Nota')]]],
                ['key' => 'planilha', 'name' => 'Registrar em planilha', 'type' => S::USER_TASK, 'lane' => 'SUP', 'form' => ['components' => [F::text('linha', 'Linha')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'analise'], ['analise', 'planilha'], ['planilha', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->as('designer')->postJson(self::BASE, ['sessionId' => self::EDIT_SESSION])->assertCreated();
        $this->v2 = ProcessDefinitionVersion::where('catalog_id', $catalog->id)->where('version', 2)->firstOrFail();
    }

    private function stage(string $key): S
    {
        return S::where('definition_version_id', $this->v2->id)->where('stage_key', $key)->firstOrFail();
    }

    private function form(string $stageKey): FormSchemaVersion
    {
        return FormSchemaVersion::where('definition_version_id', $this->v2->id)->where('stage_version_id', $this->stage($stageKey)->id)->firstOrFail();
    }

    /** O rascunho muda do jeito que o editor mudaria: renomeia, troca grupo e prazo, mexe em campos, remove uma etapa e acrescenta outra. */
    private function editDraft(): void
    {
        $this->stage('analise')->update(['name' => 'Análise do GEF', 'lane' => 'COMITE', 'config' => ['slaValue' => 5, 'slaUnit' => 'business_days', 'notifyAssignee' => ['enabled' => true, 'subject' => 'Novo assunto', 'body' => 'Novo corpo']]]);
        $this->stage('abertura')->update(['config' => ['slaDays' => 3]]);

        // parte do schema salvo (já saneado) e muda só o que o editor mudaria
        $abertura = $this->form('abertura');
        $schema = $abertura->schema;
        $schema['components'] = [$schema['components'][0], F::text('motivo', 'Motivo da devolução', ['required' => true])];
        $abertura->update(['schema' => $schema]);
        $analise = $this->form('analise');
        $schema = $analise->schema;
        $schema['components'][0]['label'] = 'Está OK?';
        $schema['components'][1]['validate']['required'] = true;
        $analise->update(['schema' => $schema]);

        // a etapa "planilha" sai; o caminho de "analise" passa a ir direto ao fim
        $planilha = $this->stage('planilha');
        $fim = $this->stage('fim');
        $analiseToPlanilha = ProcessTransitionVersion::where('definition_version_id', $this->v2->id)->where('source_stage_id', $this->stage('analise')->id)->firstOrFail();
        ProcessTransitionVersion::where('definition_version_id', $this->v2->id)->where('source_stage_id', $planilha->id)->delete();
        $analiseToPlanilha->update(['target_stage_id' => $fim->id]);
        FormSchemaVersion::where('stage_version_id', $planilha->id)->delete();
        $planilha->delete();

        S::create(['definition_version_id' => $this->v2->id, 'stage_key' => 'conferir', 'element_id' => 'Task_conferir', 'name' => 'Conferir devolução', 'stage_type' => S::USER_TASK, 'lane' => 'GEF', 'position' => 9, 'config' => ['slaValue' => 2, 'slaUnit' => 'business_days']]);
    }

    private function items(array $json, string $section): array
    {
        return collect($json['sections'])->firstWhere('key', $section)['items'];
    }

    public function test_draft_is_compared_with_the_published_version_by_stable_key(): void
    {
        $this->editDraft();
        $json = $this->as('designer')->getJson(self::BASE.'/2/diff')->assertOk()->assertJsonPath('version', 2)->assertJsonPath('against', 1)->json();

        $stages = collect($this->items($json, 'stages'));
        $added = $stages->firstWhere('kind', 'added');
        $this->assertSame('Conferir devolução', $added['title']);
        $this->assertSame('Tarefa humana · GEF · prazo de 2 dias úteis', $added['detail']);
        $this->assertFalse($added['incompatible']);

        $removed = $stages->firstWhere('kind', 'removed');
        $this->assertSame('Registrar em planilha', $removed['title']);
        $this->assertTrue($removed['incompatible'], 'etapa removida não se aplica sozinha a solicitação em andamento');

        $changed = $stages->first(fn ($i) => $i['kind'] === 'changed' && $i['stageKey'] === 'analise');
        $this->assertSame('Análise do GEF', $changed['title'], 'renomear é alteração, não remover e adicionar');
        $this->assertSame('Nome: Análise → Análise do GEF · Responsável: GEF → Comitê · Prazo: sem prazo → 5 dias úteis', $changed['detail']);
        $this->assertFalse($changed['incompatible']);

        $route = $stages->firstWhere('kind', 'route_changed');
        $this->assertSame('Depois da etapa Análise do GEF', $route['title']);
        $this->assertSame('O caminho agora segue para Fim (antes: Registrar em planilha)', $route['detail']);
        $this->assertTrue($route['incompatible']);

        $fields = collect($this->items($json, 'forms'));
        $new = $fields->firstWhere('kind', 'field_added');
        $this->assertStringEndsWith('Motivo da devolução', $new['title']);
        $this->assertSame('Texto · obrigatório', $new['detail']);
        $this->assertStringEndsWith('Observação', $fields->firstWhere('kind', 'field_removed')['title']);
        $required = $fields->firstWhere('kind', 'field_required');
        $this->assertStringEndsWith('Nota', $required['title']);
        $this->assertSame('Passou a ser obrigatório', $required['detail']);
        $this->assertTrue($fields->contains(fn ($i) => $i['kind'] === 'changed' && str_contains($i['detail'], 'Rótulo: OK? → Está OK?')), 'renomear campo é alteração');
        $this->assertTrue($fields->contains(fn ($i) => $i['kind'] === 'removed' && str_contains($i['title'], 'Formulário')), 'o formulário da etapa removida sai junto');

        $notes = $this->items($json, 'notifications');
        $this->assertCount(1, $notes);
        $this->assertSame('text_changed', $notes[0]['kind']);
        $this->assertSame('O e-mail foi ligado.', $notes[0]['detail']);
        $this->assertStringContainsString('Análise do GEF', $notes[0]['title']);

        // contagens por categoria e selo
        $s = $json['summary'];
        $this->assertSame(['added' => 2, 'removed' => 3, 'changed' => 5, 'incompatible' => 2], $s);
    }

    public function test_differences_that_only_the_sanitizer_makes_are_not_changes_and_property_changes_are_named(): void
    {
        // a versão publicada guarda o schema como era antes de o saneador acrescentar `inputFormat` e tirar o `widget`
        $v1 = ProcessDefinitionVersion::where('catalog_id', $this->v2->catalog_id)->where('version', 1)->firstOrFail();
        foreach (FormSchemaVersion::where('definition_version_id', $v1->id)->get() as $form) {
            $schema = $form->schema;
            $schema['components'] = array_map(function ($c) {
                unset($c['inputFormat']);
                $c['widget'] = ['type' => 'calendar', 'format' => 'dd/MM/yyyy'];

                return $c;
            }, $schema['components']);
            $form->update(['schema' => $schema]);
        }
        $json = $this->as('designer')->getJson(self::BASE.'/2/diff')->assertOk()->json();
        $this->assertSame([], $this->items($json, 'forms'), 'ruído de normalização não aparece');

        $abertura = $this->form('abertura');
        $schema = $abertura->schema;
        $schema['components'][0]['label'] = 'Código do item';
        $schema['components'][0]['description'] = 'Informe o código do ERP';
        $schema['components'][1]['disabled'] = true;
        $abertura->update(['schema' => $schema]);
        $items = collect($this->items($this->as('designer')->getJson(self::BASE.'/2/diff')->json(), 'forms'));
        $this->assertSame('Alterados: rótulo e texto de ajuda', $items->first(fn ($i) => str_contains($i['title'], 'Código do item'))['detail']);
        $this->assertSame('Passou a ser somente leitura', $items->first(fn ($i) => str_contains($i['title'], 'Observação'))['detail']);
    }

    public function test_defaults_the_saneador_writes_are_not_changes(): void
    {
        $v1 = ProcessDefinitionVersion::where('catalog_id', $this->v2->catalog_id)->where('version', 1)->firstOrFail();
        // versão publicada gravada antes dos padrões: sem onDue, sem lembretes, sem e-mail configurado
        foreach (S::where('definition_version_id', $v1->id)->get() as $stage) {
            $config = (array) $stage->config;
            unset($config['onDue'], $config['reminders'], $config['notifyAssignee']);
            $stage->update(['config' => $config]);
        }
        foreach (S::where('definition_version_id', $this->v2->id)->where('stage_type', S::USER_TASK)->get() as $stage) {
            $stage->update(['config' => [...(array) $stage->config, 'onDue' => 'none', 'reminders' => ['enabled' => false, 'before' => ['mode' => 'percent', 'value' => 80], 'overdue' => true],
                'notifyAssignee' => ['enabled' => false, 'groupPolicy' => 'members', 'onReassign' => true, 'subject' => NotificationTemplate::DEFAULT_SUBJECT, 'body' => NotificationTemplate::DEFAULT_BODY]]]);
        }
        $json = $this->as('designer')->getJson(self::BASE.'/2/diff')->assertOk()->json();
        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'incompatible' => 0], $json['summary']);

        // mudança de verdade continua aparecendo, com a gramática certa
        $this->stage('abertura')->update(['config' => ['slaDays' => 3, 'reminders' => ['enabled' => true, 'before' => ['mode' => 'percent', 'value' => 50], 'overdue' => true], 'onDue' => 'auto_complete']]);
        $detail = collect($this->items($this->as('designer')->getJson(self::BASE.'/2/diff')->json(), 'stages'))->firstWhere('stageKey', 'abertura')['detail'];
        $this->assertStringContainsString('Lembretes alterados', $detail);
        $this->assertStringContainsString('O que ocorre ao vencer o prazo alterado', $detail);
    }

    public function test_first_version_has_nothing_to_compare(): void
    {
        $this->as('designer')->getJson(self::BASE.'/1/diff')->assertOk()->assertJsonPath('against', null)
            ->assertJsonPath('summary', ['added' => 0, 'removed' => 0, 'changed' => 0, 'incompatible' => 0])
            ->assertJsonPath('sections.0.items', [])->assertJsonPath('sections.1.items', [])->assertJsonPath('sections.2.items', []);
    }

    public function test_explicit_against_validates_and_untouched_draft_has_no_changes(): void
    {
        $json = $this->as('designer')->getJson(self::BASE.'/2/diff?against=1')->assertOk()->json();
        $this->assertSame(['added' => 0, 'removed' => 0, 'changed' => 0, 'incompatible' => 0], $json['summary']);
        $this->as('designer')->getJson(self::BASE.'/2/diff?against=2')->assertStatus(422);
        $this->as('designer')->getJson(self::BASE.'/2/diff?against=9')->assertNotFound();
    }

    public function test_only_who_reads_definitions_compares_versions(): void
    {
        $this->as('cq')->getJson(self::BASE.'/2/diff')->assertForbidden();
        $this->as('auditor')->getJson(self::BASE.'/2/diff')->assertOk();
        $this->as('publisher')->getJson(self::BASE.'/2/diff')->assertOk();
    }

    public function test_the_comparison_exports_as_a_pdf(): void
    {
        $this->editDraft();
        $res = $this->as('designer')->get(self::BASE.'/2/diff.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('mudancas-compra-v2.pdf', (string) $res->headers->get('Content-Disposition'));
        $this->as('cq')->get(self::BASE.'/2/diff.pdf')->assertForbidden();
        $this->as('designer')->get(self::BASE.'/1/diff.pdf')->assertOk(); // primeira versão: PDF com "sem versão anterior"
        $this->assertSame(ProcessCatalog::where('key', 'compra')->count(), 1);
    }
}
