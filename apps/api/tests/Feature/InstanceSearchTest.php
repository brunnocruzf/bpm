<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Forms\FormioSchemaSanitizer;
use App\Models\InstanceSearchEntry;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Runtime\InstanceSearch;
use App\Support\ApiProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** M11: busca global por protocolo, solicitante, fluxo e campos pesquisáveis, sempre filtrada por quem vê. */
class InstanceSearchTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        $flow = fn (string $key, string $name, string $prefix, string $lane) => B::create([
            'key' => $key, 'name' => $name, 'category' => 'Qualidade', 'prefix' => $prefix,
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => $lane, 'form' => ['components' => [
                    F::text('codigoItem', 'Código do item', ['properties' => ['tmsaSearchable' => 'true']]),
                    F::text('obs', 'Observação'),
                ]]],
                ['key' => 'analise', 'name' => 'Análise', 'type' => S::USER_TASK, 'lane' => $lane, 'form' => ['components' => [F::text('lote', 'Lote', ['properties' => ['tmsaSearchable' => 'true']])]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'analise'], ['analise', 'fim']],
        ], $this->dev('designer'));
        foreach ([$flow('homologacao', 'Homologação de fornecedor', 'HF', 'CQ'), $flow('frete', 'Aprovação de frete especial', 'AFE', 'SUP')] as $catalog) {
            app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        }
        $this->drainOutbox();
    }

    private function open(string $as, string $flow, array $data): ProcessInstance
    {
        $this->engine->nextTasksOnStart = ['abertura'];
        $this->engine->nextTasksOnComplete = ['analise'];
        $id = $this->as($as)->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => $flow, 'data' => $data])->assertStatus(202)->json('instance.id');
        $this->drainOutbox();

        return ProcessInstance::find($id);
    }

    public function test_finds_by_protocol_requester_and_searchable_field_only_what_the_user_can_see(): void
    {
        $mine = $this->open('cq', 'homologacao', ['codigoItem' => 'PAR-7781', 'obs' => 'segredo comercial']);
        $this->open('cq', 'homologacao', ['codigoItem' => 'ARR-1000']);
        $other = $this->open('sup', 'frete', ['codigoItem' => 'PAR-7781']);

        // protocolo: exato primeiro, prefixo; só do que vê
        $r = $this->as('cq')->getJson('/api/v1/search?q='.urlencode('hf-000001/26'))->assertOk();
        $this->assertSame([$mine->number], array_column($r->json('data'), 'number'));
        $this->assertSame(['kind' => 'number', 'label' => null, 'value' => $mine->number], $r->json('data.0.match'));
        $this->assertSame(['Análise'], $r->json('data.0.currentStages'));
        $this->assertSame(2, $this->as('cq')->getJson('/api/v1/search?q=HF-0000')->json('meta.total'));
        $this->assertSame([], $this->as('cq')->getJson('/api/v1/search?q='.urlencode($other->number))->json('data'), 'outro grupo não acha nem pelo número');
        $this->assertSame([], $this->as('cq')->getJson('/api/v1/search?q=000001')->json('data'), 'protocolo só por prefixo');

        // campo pesquisável (sem acento, sem caixa), nunca campo comum
        $r = $this->as('cq')->getJson('/api/v1/search?q=par-77')->assertOk();
        $this->assertSame([$mine->id], array_column($r->json('data'), 'id'));
        $this->assertSame(['kind' => 'field', 'label' => 'Código do item', 'value' => 'PAR-7781'], $r->json('data.0.match'));
        $this->assertSame([], $this->as('cq')->getJson('/api/v1/search?q=segredo')->json('data'));
        $this->assertSame(2, $this->as('admin')->getJson('/api/v1/search?q=par-7781')->json('meta.total'), 'quem vê tudo acha as duas');

        // solicitante, sem acento
        $this->assertSame(2, $this->as('cq')->getJson('/api/v1/search?q=carla')->json('meta.total'));
        $this->assertSame('requester', $this->as('cq')->getJson('/api/v1/search?q=CARLA')->json('data.0.match.kind'));

        // fluxos à parte, pelo nome, com o que está em andamento e visível
        $flows = $this->as('cq')->getJson('/api/v1/search?q=homolog')->json('flows');
        $this->assertSame([['key' => 'homologacao', 'name' => 'Homologação de fornecedor', 'runningCount' => 2]], $flows);
        $this->assertSame(0, $this->as('cq')->getJson('/api/v1/search?q=frete especial')->json('flows.0.runningCount'));
    }

    public function test_later_stage_field_is_indexed_with_the_latest_value_and_pagination_works(): void
    {
        $instance = $this->open('cq', 'homologacao', ['codigoItem' => 'XPT-1']);
        $task = $instance->tasks()->where('stage_key', 'analise')->first();
        $this->as('cq')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        $this->as('cq')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['lote' => 'Lote Ação 42']])->assertStatus(202);
        $this->assertSame('Lote', $this->as('cq')->getJson('/api/v1/search?q=lote acao')->json('data.0.match.label'));

        for ($i = 0; $i < 6; $i++) {
            $this->open('cq', 'homologacao', ['codigoItem' => 'PAG-'.$i]);
        }
        $page = $this->as('cq')->getJson('/api/v1/search?q=pag-&perPage=5&page=2')->assertOk();
        $this->assertSame(['page' => 2, 'total' => 6, 'totalCapped' => false, 'lastPage' => 2], $page->json('meta'));
        $this->assertCount(1, $page->json('data'));
        $this->assertSame([], $page->json('flows'), 'fluxos só na primeira página');
        $this->assertFalse($page->json('meta.totalCapped'));

        // topo: contagem limitada (aqui com limite 5 direto no serviço; a rota usa 100)
        $top = app(InstanceSearch::class)->search($this->dev('cq'), 'pag-', 1, 20, 5);
        $this->assertSame(['page' => 1, 'total' => 5, 'totalCapped' => true, 'lastPage' => 1], $top['meta']);
        $this->assertCount(6, $top['data']);
        $this->assertFalse($this->as('cq')->getJson('/api/v1/search?q=pag-&scope=top')->assertOk()->json('meta.totalCapped'));
    }

    public function test_short_query_test_instances_and_sensitive_searchable_fields_are_refused(): void
    {
        $this->as('cq')->getJson('/api/v1/search?q=ab')->assertStatus(422)->assertJsonValidationErrors('q');
        $this->as('cq')->getJson('/api/v1/search?q=%20%20ab%20')->assertStatus(422);

        $instance = $this->open('cq', 'homologacao', ['codigoItem' => 'TST-999']);
        $instance->update(['is_test' => true]);
        $this->assertSame([], $this->as('admin')->getJson('/api/v1/search?q=tst-999')->json('data'), 'teste nunca aparece');
        InstanceSearch::indexInstance(ProcessInstance::find($instance->id));
        $this->assertSame(0, InstanceSearchEntry::where('value', 'TST-999')->where('process_instance_id', '!=', $instance->id)->count());

        try {
            app(FormioSchemaSanitizer::class)->sanitize(F::form([
                F::text('telefoneContato', 'Telefone', ['properties' => ['tmsaSearchable' => 'true']]),
                F::text('cnpjFornecedor', 'CNPJ', ['properties' => ['tmsaSearchable' => 'true', 'tmsaSensitive' => 'true']]),
                F::text('codigo', 'Código', ['properties' => ['tmsaSearchable' => 'true']]),
            ]));
            $this->fail('campo sensível pesquisável deveria ser recusado');
        } catch (ApiProblem $e) {
            $errors = collect($e->errors ?? [])->flatten()->all();
            $this->assertContains('O campo "Telefone" é sensível e não pode ser pesquisável.', $errors);
            $this->assertContains('O campo "CNPJ" é sensível e não pode ser pesquisável.', $errors);
            $this->assertCount(2, $errors);
        }
    }

    public function test_normalize_ignores_case_accents_and_extra_spaces(): void
    {
        $this->assertSame('joao da conceicao', InstanceSearch::normalize('  João   da CONCEIÇÃO '));
    }
}
