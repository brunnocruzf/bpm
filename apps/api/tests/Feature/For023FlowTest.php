<?php

namespace Tests\Feature;

use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Models\BpmGroup;
use App\Models\EngineCommand;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use Database\Seeders\Blueprints\For023;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

class For023FlowTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_11_13_000100_install_for023_banco_horas.php';

    private FakeFlowable $engine;

    private function migrate(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    private function install(): ProcessCatalog
    {
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        $this->migrate();
        $this->drainOutbox();

        return ProcessCatalog::where('key', For023::KEY)->sole();
    }

    private function employee(string $name, string $registration): User
    {
        return User::factory()->create([
            'name' => $name,
            'registration_number' => $registration,
            'roles' => [],
            'groups' => [],
            'auth_source' => User::SOURCE_ENTRA,
        ]);
    }

    private function start(array $data, string $as = 'solicitante')
    {
        return $this->as($as)->withHeader('Idempotency-Key', 'for023-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => For023::KEY, 'data' => $data]);
    }

    private function requestData(array $rows = []): array
    {
        return [
            'horas' => $rows,
            'justificativa' => 'Necessidade de atendimento da operação.',
            'tipoTrabalho' => 'presencial',
        ];
    }

    public function test_migration_skips_empty_install_and_installs_the_blueprint_idempotently(): void
    {
        $this->migrate();
        $this->assertFalse(ProcessCatalog::where('key', For023::KEY)->exists());
        $this->assertFalse(BpmGroup::where('key', 'BH_GESTOR')->exists());

        $catalog = $this->install();
        $this->migrate();

        $this->assertSame('FOR-023 - Banco de Horas', $catalog->name);
        $this->assertSame('BCH', $catalog->instance_prefix);
        $this->assertSame(1, $catalog->versions()->count());
        $version = $catalog->latestVersion();
        $this->assertSame(ProcessDefinitionVersion::STATUS_PUBLISHED, $version->status);
        $this->assertSame(EngineCommand::CONFIRMED, EngineCommand::where('definition_version_id', $version->id)
            ->where('command', EngineCommand::DEPLOY)->sole()->state);
        foreach (array_keys(For023::GROUPS) as $group) {
            $this->assertTrue(BpmGroup::where('key', $group)->exists(), $group);
        }

        $problems = app(FlowValidator::class)->validate(FlowGraph::load($version));
        $this->assertFalse(FlowValidator::hasErrors($problems), json_encode($problems, JSON_UNESCAPED_UNICODE));
        $xml = (string) $version->bpmn_xml;
        $this->assertStringContainsString('<timeDuration>P2D</timeDuration>', $xml);
        $this->assertStringContainsString('flowable:candidateGroups="BH_GESTOR"', $xml);
        $this->assertStringContainsString('flowable:candidateGroups="RH"', $xml);
        $this->assertStringNotContainsString('<serviceTask', $xml);
        $this->assertSame(3, substr_count($xml, '<terminateEventDefinition'));
        $this->assertSame(1, $catalog->versions()->count(), 'rodar a migration de novo não cria versão');
    }

    public function test_opening_requeries_each_employee_row_and_assigns_the_requesters_manager(): void
    {
        $catalog = $this->install();
        $manager = User::factory()->create([
            'username' => 'gestor_bh', 'name' => 'Gestora Imediata', 'roles' => ['Bpm.TaskWorker'], 'groups' => [],
        ]);
        User::factory()->create([
            'username' => 'solicitante', 'name' => 'Solicitante', 'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'],
            'groups' => ['BH_SOLICITANTE'], 'manager_user_id' => $manager->id,
        ]);
        $first = $this->employee('Ana Colaboradora', '01014085');
        $second = $this->employee('Bruno Colaborador', '02020987');
        $this->engine->nextTasksOnStart = ['registrar_horas'];
        $this->engine->nextTasksOnComplete = ['aprovar_gestor'];

        $this->start($this->requestData([
            ['matricula' => '014085', 'nome' => 'Nome forjado 1', 'dataHora' => '2026-11-12', 'inicio' => '18:00', 'fim' => '20:00', 'cafe' => false, 'almoco' => false],
            ['matricula' => '020987', 'nome' => 'Nome forjado 2', 'dataHora' => '2026-11-12', 'inicio' => '19:00', 'fim' => '21:00', 'cafe' => true, 'almoco' => false],
        ]))->assertStatus(202);
        $this->drainOutbox();

        $instance = ProcessInstance::where('catalog_id', $catalog->id)->sole();
        $this->assertStringStartsWith('BCH-', $instance->number);
        $this->assertSame('Solicitante', $instance->data['criadoPor']);
        $this->assertSame($instance->number, $instance->data['numeroSolicitacao']);
        $this->assertSame($manager->id, TaskProjection::where('stage_key', 'aprovar_gestor')->sole()->assignee_id);
        $this->assertNull(TaskProjection::where('stage_key', 'aprovar_gestor')->sole()->candidate_group);
        $this->assertSame($first->name, $instance->data['horas'][0]['nome']);
        $this->assertSame($second->name, $instance->data['horas'][1]['nome']);
    }

    public function test_invalid_employee_in_a_row_returns_the_indexed_field_error_before_starting(): void
    {
        $this->install();
        User::factory()->create([
            'username' => 'solicitante', 'name' => 'Solicitante', 'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'],
            'groups' => ['BH_SOLICITANTE'],
        ]);
        $this->employee('Ana Colaboradora', '01014085');

        $this->start($this->requestData([
            ['matricula' => '014085', 'nome' => 'forjado', 'dataHora' => '2026-11-12', 'inicio' => '18:00', 'fim' => '20:00'],
            ['matricula' => 'NAOEXISTE-2', 'nome' => 'forjado', 'dataHora' => '2026-11-12', 'inicio' => '18:00', 'fim' => '20:00'],
        ]))->assertStatus(422)->assertJsonValidationErrors(['horas[1].matricula'], 'errors');

        $this->assertSame([], $this->engine->instances);
    }

    public function test_missing_manager_falls_back_to_bh_gestor(): void
    {
        $this->install();
        User::factory()->create([
            'username' => 'solicitante', 'name' => 'Solicitante', 'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'],
            'groups' => ['BH_SOLICITANTE'], 'manager_user_id' => null,
        ]);
        $this->employee('Ana Colaboradora', '01014085');
        $this->engine->nextTasksOnStart = ['registrar_horas'];
        $this->engine->nextTasksOnComplete = ['aprovar_gestor'];

        $this->start($this->requestData([
            ['matricula' => '014085', 'dataHora' => '2026-11-12', 'inicio' => '18:00', 'fim' => '20:00'],
        ]))->assertStatus(202);
        $this->drainOutbox();

        $task = TaskProjection::where('stage_key', 'aprovar_gestor')->sole();
        $this->assertNull($task->assignee_id);
        $this->assertSame('BH_GESTOR', $task->candidate_group);
    }

    public function test_approval_and_manual_senior_registration_reach_the_expected_tasks(): void
    {
        $this->install();
        $manager = User::factory()->create([
            'username' => 'gestor_bh', 'name' => 'Gestora Imediata', 'roles' => ['Bpm.TaskWorker'], 'groups' => [],
        ]);
        User::factory()->create([
            'username' => 'solicitante', 'name' => 'Solicitante', 'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'],
            'groups' => ['BH_SOLICITANTE'], 'manager_user_id' => $manager->id,
        ]);
        User::factory()->create([
            'username' => 'rh_bh', 'name' => 'Pessoa RH', 'roles' => ['Bpm.TaskWorker'], 'groups' => ['RH'],
        ]);
        $this->employee('Ana Colaboradora', '01014085');
        $this->engine->nextTasksOnStart = ['registrar_horas'];
        $this->engine->nextTasksOnComplete = ['aprovar_gestor'];

        $this->start($this->requestData([
            ['matricula' => '014085', 'dataHora' => '2026-11-12', 'inicio' => '18:00', 'fim' => '20:00'],
        ]))->assertStatus(202);
        $this->drainOutbox();

        $managerTask = TaskProjection::where('stage_key', 'aprovar_gestor')->sole();
        $this->engine->nextTasksOnComplete = ['aprovar_rh'];
        $this->as('gestor_bh')->postJson("/api/v1/tasks/{$managerTask->id}/complete", [
            'data' => ['decisaoGestor' => 'aprovado', 'parecerGestor' => 'Aprovado.'],
        ])->assertStatus(202);
        $this->drainOutbox();

        $rhTask = TaskProjection::where('stage_key', 'aprovar_rh')->sole();
        $this->assertSame('RH', $rhTask->candidate_group);
        $this->engine->nextTasksOnComplete = ['registrar_senior'];
        $this->as('rh_bh')->postJson("/api/v1/tasks/{$rhTask->id}/complete", [
            'data' => ['decisaoRh' => 'aprovado', 'parecerRh' => 'Aprovado pelo RH.'],
        ])->assertStatus(202);
        $this->drainOutbox();

        $registrationTask = TaskProjection::where('stage_key', 'registrar_senior')->sole();
        $this->assertSame('RH', $registrationTask->candidate_group);
        $this->engine->nextTasksOnComplete = [];
        $this->as('rh_bh')->postJson("/api/v1/tasks/{$registrationTask->id}/complete", [
            'data' => ['resultadoRegistro' => 'registrado', 'confirmaRegistroSenior' => true],
        ])->assertStatus(202);
        $this->drainOutbox();

        $this->assertSame('registrado', ProcessInstance::sole()->data['resultadoRegistro']);
        $this->assertSame('Pessoa RH', ProcessInstance::sole()->data['registradoPor']);
    }

    public function test_manager_can_return_the_request_to_the_requester_for_correction_and_cancellation(): void
    {
        $this->install();
        $manager = User::factory()->create([
            'username' => 'gestor_bh', 'name' => 'Gestora Imediata', 'roles' => ['Bpm.TaskWorker'], 'groups' => [],
        ]);
        User::factory()->create([
            'username' => 'solicitante', 'name' => 'Solicitante', 'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'],
            'groups' => ['BH_SOLICITANTE'], 'manager_user_id' => $manager->id,
        ]);
        $this->employee('Ana Colaboradora', '01014085');
        $this->engine->nextTasksOnStart = ['registrar_horas'];
        $this->engine->nextTasksOnComplete = ['aprovar_gestor'];

        $this->start($this->requestData([
            ['matricula' => '014085', 'dataHora' => '2026-11-12', 'inicio' => '18:00', 'fim' => '20:00'],
        ]))->assertStatus(202);
        $this->drainOutbox();

        $managerTask = TaskProjection::where('stage_key', 'aprovar_gestor')->sole();
        $this->engine->nextTasksOnComplete = ['corrigir_horas'];
        $this->as('gestor_bh')->postJson("/api/v1/tasks/{$managerTask->id}/complete", [
            'data' => ['decisaoGestor' => 'correcao', 'motivoCorrecao' => 'Informe o horário revisado.'],
        ])->assertStatus(202);
        $this->drainOutbox();

        $correctionTask = TaskProjection::where('stage_key', 'corrigir_horas')->sole();
        $this->assertSame(User::where('username', 'solicitante')->value('id'), $correctionTask->assignee_id);
        $this->as('solicitante')->postJson("/api/v1/tasks/{$correctionTask->id}/complete", [
            'data' => [
                'horas' => [['matricula' => '014085', 'nome' => 'Nome adulterado', 'dataHora' => '2026-11-12', 'inicio' => '18:30', 'fim' => '20:30']],
                'justificativa' => 'Necessidade revisada.',
                'tipoTrabalho' => 'home_office',
                'acaoCorrecao' => 'cancelar',
            ],
        ])->assertStatus(202);

        $this->assertSame('Necessidade revisada.', ProcessInstance::sole()->data['justificativa']);
        $this->assertSame('Ana Colaboradora', ProcessInstance::sole()->data['horas'][0]['nome']);
        $this->assertSame('cancelar', ProcessInstance::sole()->data['acaoCorrecao']);
    }
}
