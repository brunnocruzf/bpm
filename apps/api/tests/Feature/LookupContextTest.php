<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Forms\FormioBuilder as F;
use App\Identity\EmployeeDirectory;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** M19: a consulta só vale dentro de um formulário que o usuário pode preencher e que usa a fonte. */
class LookupContextTest extends TestCase
{
    use RefreshDatabase;

    private const FLOW = 'consulta_contexto';

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
    }

    /** Abertura com a consulta de colaborador dentro de uma grade; a etapa seguinte não consulta nada. */
    private function publish(): void
    {
        $catalog = B::create([
            'key' => self::FLOW, 'name' => 'Contexto', 'category' => 'Teste', 'prefix' => 'CTX',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [
                    F::datagrid('pessoas', 'Pessoas', [F::lookup('matricula', 'Matrícula', EmployeeDirectory::SOURCE, [])]),
                ]]],
                ['key' => 'avaliar', 'name' => 'Avaliar', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'avaliar'], ['avaliar', 'fim']],
        ], $this->dev('designer'));
        $this->engine = FakeFlowable::install();
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    private function lookup(string $as, string $context = '', string $source = EmployeeDirectory::SOURCE)
    {
        return $this->as($as)->getJson("/api/v1/lookups/{$source}?value=4085{$context}");
    }

    public function test_lookup_without_context_is_refused(): void
    {
        $this->lookup('cq')->assertStatus(403)->assertJsonPath('code', 'lookup_context_required');
    }

    public function test_opening_form_allows_who_can_start_and_only_for_sources_it_uses(): void
    {
        $this->publish();

        $this->lookup('cq', '&flowKey='.self::FLOW)->assertOk()->assertJsonPath('source', EmployeeDirectory::SOURCE);
        $this->lookup('auditor', '&flowKey='.self::FLOW)->assertStatus(403)->assertJsonPath('code', 'lookup_forbidden');
        $this->lookup('cq', '&flowKey='.self::FLOW, 'supplier')->assertStatus(403)->assertJsonPath('code', 'lookup_forbidden');
        $this->lookup('cq', '&flowKey=nao_existe')->assertStatus(403);
    }

    public function test_task_context_requires_working_on_a_task_whose_form_uses_the_source(): void
    {
        $this->publish();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['avaliar'];
        // a abertura é concluída na própria solicitação; a etapa seguinte é do grupo CQ
        $this->as('ppcpm')->withHeader('Idempotency-Key', 'k-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => self::FLOW, 'data' => ['pessoas' => []]])->assertStatus(202);
        $this->drainOutbox();

        $next = TaskProjection::where('stage_key', 'avaliar')->sole();
        $this->lookup('cq', '&taskId='.$next->id)->assertStatus(403)->assertJsonPath('code', 'lookup_forbidden');
        $this->lookup('cq', '&taskId=nao-e-uuid')->assertStatus(403);

        $next->stage->form->update(['schema' => ['components' => [F::lookup('matricula', 'Matrícula', EmployeeDirectory::SOURCE, [])]]]);
        $this->lookup('cq', '&taskId='.$next->id)->assertOk();
        $this->lookup('ppcpm', '&taskId='.$next->id)->assertStatus(403);
    }

    public function test_editor_and_draft_test_use_the_version_for_who_reads_definitions(): void
    {
        $context = $this->lookupContext(EmployeeDirectory::SOURCE);

        $this->lookup('designer', $context)->assertOk();
        $this->lookup('cq', $context)->assertStatus(403)->assertJsonPath('code', 'lookup_forbidden');
        $this->lookup('designer', '&flowKey=consulta_ctx&version=9')->assertStatus(403);
    }
}
