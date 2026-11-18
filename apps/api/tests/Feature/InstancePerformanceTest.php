<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Aba Desempenho do /monitor: indicadores reais de um fluxo, só sobre o que o usuário vê. */
class InstancePerformanceTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        $flow = fn (string $key, string $prefix, string $lane) => B::create([
            'key' => $key, 'name' => $key, 'category' => 'Qualidade', 'prefix' => $prefix,
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'analise', 'name' => 'Análise', 'type' => S::USER_TASK, 'lane' => $lane, 'form' => ['components' => [F::text('obs', 'Observação')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'analise'], ['analise', 'fim']],
        ], $this->dev('designer'));
        foreach ([$flow('homologacao', 'HF', 'CQ'), $flow('frete', 'AFE', 'SUP')] as $catalog) {
            app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        }
        $this->drainOutbox();
    }

    private function open(string $as, string $flow): ProcessInstance
    {
        $this->engine->nextTasksOnStart = ['analise'];
        $id = $this->as($as)->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => $flow, 'data' => []])->assertStatus(202)->json('instance.id');
        $this->drainOutbox();

        return ProcessInstance::find($id);
    }

    /** Encerra a solicitação "à mão" com tempos conhecidos: aberta há $age dias, etapa durou $days. */
    private function finish(ProcessInstance $i, int $age, int $days, bool $late = false): void
    {
        $start = now()->subDays($age);
        $i->update(['status' => ProcessInstance::COMPLETED, 'started_at' => $start, 'ended_at' => $start->copy()->addDays($days),
            'due_at' => $start->copy()->addDays($late ? $days - 1 : $days + 1)]);
        $i->tasks()->update(['status' => TaskProjection::COMPLETED, 'engine_created_at' => $start, 'claimed_at' => $start->copy()->addDay(),
            'completed_at' => $start->copy()->addDays($days), 'due_at' => $start->copy()->addDays($days + 1)]);
    }

    public function test_reports_real_indicators_for_the_flow_visible_to_the_user(): void
    {
        foreach ([2, 3, 4, 5, 6] as $n => $days) {
            $this->finish($this->open('cq', 'homologacao'), 20, $days, late: $n === 0);
        }
        $stalled = $this->open('cq', 'homologacao');
        $stalled->tasks()->update(['status' => TaskProjection::OPEN, 'engine_created_at' => now()->subDays(8)]);
        $this->open('sup', 'frete'); // outro fluxo e outro grupo: não entra

        $r = $this->as('cq')->getJson('/api/v1/process-instances/performance?flow=homologacao&period=30')->assertOk();

        $this->assertSame(4.0, (float) $r->json('summary.medianTotalDays'));
        $this->assertSame(80, $r->json('summary.onTimePercent'));
        $this->assertSame(6, $r->json('summary.opened'));
        $this->assertSame(5, $r->json('summary.completed'));
        $this->assertSame(0, $r->json('summary.reworkPercent'));
        $this->assertSame('Análise', $r->json('stages.0.name'));
        $this->assertSame(5, $r->json('stages.0.occurrences'));
        $this->assertSame(1.0, (float) $r->json('stages.0.waitingDays'));
        $this->assertSame(3.0, (float) $r->json('stages.0.executionDays'));
        $this->assertSame(1, $r->json('load.0.open'));
        $this->assertSame([$stalled->number], array_column($r->json('stalled'), 'number'));
        $this->assertSame(8, $r->json('stalled.0.idleDays'));
        $this->assertSame(6, array_sum(array_column($r->json('weekly'), 'opened')));
        $this->assertSame([1], $r->json('versions'));
    }

    public function test_hides_what_the_user_cannot_see_and_requires_a_flow(): void
    {
        $this->open('cq', 'homologacao');

        $r = $this->as('sup')->getJson('/api/v1/process-instances/performance?flow=homologacao')->assertOk();
        $this->assertSame(0, $r->json('summary.opened'));
        $this->assertNull($r->json('summary.medianTotalDays'), 'abaixo da amostra mínima não há mediana');
        $this->assertSame([], $r->json('stalled'));

        $this->as('cq')->getJson('/api/v1/process-instances/performance')->assertStatus(422);
    }
}
