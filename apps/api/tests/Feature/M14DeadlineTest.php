<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

class M14DeadlineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        FakeFlowable::install();
    }

    public function test_deadline_hours_are_emitted_and_flow_target_is_snapshotted_on_instance(): void
    {
        $catalog = FlowBlueprint::create([
            'key' => 'prazo_compra', 'name' => 'Prazo compra', 'category' => 'Compras', 'prefix' => 'PC',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('assunto', 'Assunto', ['required' => true])]]],
                ['key' => 'analise', 'name' => 'Análise', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::copied(F::text('assunto', 'Assunto'))]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'analise'], ['analise', 'fim']],
        ], $this->dev('designer'));
        $draft = $catalog->latestVersion();
        $draft->settings = ['targetDurationDays' => 3];
        $draft->save();
        $this->takeEdit('prazo_compra', 1);

        $base = '/api/v1/definitions/prazo_compra/versions/1';
        $this->as('designer')->patchJson("$base/stages/analise", [
            'config' => ['slaValue' => 8, 'slaUnit' => 'hours'],
        ])->assertOk();
        $this->assertStringContainsString('flowable:dueDate="PT8H"', $this->as('designer')->get("$base/bpmn")->assertOk()->getContent());

        $published = app(PublishService::class)->publish($draft->fresh(), $this->dev('publisher'));
        $this->drainOutbox();
        $published = $published->fresh();
        $this->assertSame(3, (int) $published->settings['targetDurationDays']);
        $response = $this->as('cq')->withHeader('Idempotency-Key', 'm14-start-target')->postJson('/api/v1/process-instances', [
            'flowKey' => 'prazo_compra', 'data' => ['assunto' => 'Teste'],
        ])->assertStatus(202);

        $this->assertNotNull($response->json('instance.dueAt'));
        $publishedDueAt = $response->json('instance.dueAt');
        $instance = ProcessInstance::findOrFail($response->json('instance.id'));
        $this->assertSame($publishedDueAt, $instance->due_at?->toIso8601String());
        $this->assertEquals(3, $instance->started_at->diffInDays($instance->due_at));
    }

    public function test_legacy_sla_days_remains_valid_and_hours_outside_range_are_rejected(): void
    {
        $catalog = FlowBlueprint::create([
            'key' => 'prazo_legado', 'name' => 'Prazo legado', 'category' => 'Compras', 'prefix' => 'PL',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abertura', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('assunto', 'Assunto', ['required' => true])]], 'config' => ['slaDays' => 2]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abertura'], ['abertura', 'fim']],
        ], $this->dev('designer'));
        $this->takeEdit('prazo_legado', 1);
        $base = '/api/v1/definitions/prazo_legado/versions/1';
        $this->as('designer')->get("$base/bpmn")->assertOk()->assertSee('flowable:dueDate="P2D"', false);
        $this->as('designer')->patchJson("$base/stages/abertura", [
            'config' => ['slaValue' => 8761, 'slaUnit' => 'hours'],
        ])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
}
