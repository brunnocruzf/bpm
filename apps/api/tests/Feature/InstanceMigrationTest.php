<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Flow\StageService;
use App\Flow\VersionService;
use App\Forms\FormioBuilder as F;
use App\Migration\InstanceMigrations;
use App\Models\AuditEvent;
use App\Models\InstanceMigration;
use App\Models\InstanceMigrationItem;
use App\Models\NotificationMessage;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskDraft;
use App\Models\TaskProjection;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** N14: migrar solicitações em andamento para a versão nova (compatível) ou só publicar para as novas (incompatível). */
class InstanceMigrationTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    private ProcessCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        $this->catalog = B::create([
            'key' => 'migra', 'name' => 'Migração', 'category' => 'Teste', 'prefix' => 'MIG',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                ['key' => 'analisar', 'name' => 'Analisar', 'type' => S::USER_TASK, 'lane' => 'GEF', 'config' => ['slaDays' => 3], 'form' => ['components' => [F::text('parecer', 'Parecer')]]],
                ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'COMITE', 'form' => ['components' => [F::text('ok', 'De acordo')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'analisar'], ['analisar', 'aprovar'], ['aprovar', 'fim']],
        ], $this->dev('designer'));
        app(PublishService::class)->publish($this->catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    /** Abre uma solicitação e a deixa na etapa "analisar". */
    private function running(): ProcessInstance
    {
        $before = ProcessInstance::pluck('id')->all();
        $this->engine->nextTasksOnStart = ['abrir'];
        $this->engine->nextTasksOnComplete = ['analisar'];
        $this->as('cq')->withHeader('Idempotency-Key', 'k-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => 'migra', 'data' => ['item' => 'Parafuso']])->assertStatus(202);
        $this->drainOutbox();

        return ProcessInstance::whereNotIn('id', $before)->firstOrFail();
    }

    /** Rascunho da v2 com uma mudança compatível (texto, prazo e campo novo opcional). */
    private function compatibleDraft()
    {
        $draft = app(VersionService::class)->createDraft($this->catalog->fresh(), $this->dev('designer'));
        $stage = $draft->stages()->where('stage_key', 'analisar')->firstOrFail();
        $stage->update(['description' => 'Texto novo da etapa', 'config' => ['slaDays' => 5]]);
        $form = $stage->form;
        $schema = $form->schema;
        $schema['components'][] = F::text('obs', 'Observação');
        $form->update(['schema' => $schema]);
        $this->takeEdit('migra', $draft->version, 'publisher', handOver: true);

        return $draft;
    }

    public function test_check_is_compatible_for_text_deadline_and_optional_fields(): void
    {
        $this->running();
        $draft = $this->compatibleDraft();

        $res = $this->as('publisher')->getJson("/api/v1/definitions/migra/versions/{$draft->version}/migration-check")->assertOk();

        $res->assertJsonPath('compatible', true)->assertJsonPath('runningCount', 1)->assertJsonPath('fromVersion', 1)->assertJsonPath('toVersion', 2)->assertJsonPath('reasons', []);
        $this->assertNotEmpty($res->json('changes'));
    }

    public function test_check_lists_each_incompatible_reason_with_the_affected_count(): void
    {
        $this->running();
        $this->running();
        $draft = app(VersionService::class)->createDraft($this->catalog->fresh(), $this->dev('designer'));
        app(StageService::class)->delete($draft->stages()->where('stage_key', 'analisar')->firstOrFail(), $this->dev('designer'));
        $this->takeEdit('migra', $draft->version, 'publisher', handOver: true);

        $res = $this->as('publisher')->getJson("/api/v1/definitions/migra/versions/{$draft->version}/migration-check")->assertOk();

        $res->assertJsonPath('compatible', false)->assertJsonPath('runningCount', 2);
        $codes = collect($res->json('reasons'))->pluck('code')->all();
        $this->assertContains('stage_removed', $codes);
        $this->assertSame([2], array_values(array_unique(array_column($res->json('reasons'), 'count'))));
        $this->assertSame('Etapa removida: «Analisar»', collect($res->json('reasons'))->firstWhere('code', 'stage_removed')['text']);

        // pedir a migração de uma mudança incompatível é recusado, e nada é publicado
        $this->as('publisher')->postJson("/api/v1/definitions/migra/versions/{$draft->version}/publish", ['migrate' => true])->assertStatus(422)->assertJsonPath('code', 'migration_incompatible');
        $this->assertTrue($draft->fresh()->isDraft());
    }

    public function test_a_new_required_field_only_blocks_when_the_stage_has_an_open_task(): void
    {
        $this->running(); // tarefa aberta em "analisar"
        $draft = app(VersionService::class)->createDraft($this->catalog->fresh(), $this->dev('designer'));
        $addRequired = function (string $stageKey) use ($draft) {
            $form = $draft->stages()->where('stage_key', $stageKey)->firstOrFail()->form;
            $schema = $form->schema;
            $schema['components'][] = F::text('novo_'.$stageKey, 'Novo '.$stageKey, ['required' => true]);
            $form->update(['schema' => $schema]);
        };

        $addRequired('aprovar'); // etapa que ninguém abriu ainda
        $this->as('publisher')->getJson("/api/v1/definitions/migra/versions/{$draft->version}/migration-check")->assertJsonPath('compatible', true);

        $addRequired('analisar'); // etapa com tarefa aberta
        $res = $this->as('publisher')->getJson("/api/v1/definitions/migra/versions/{$draft->version}/migration-check")->assertOk();
        $res->assertJsonPath('compatible', false)->assertJsonPath('reasons.0.code', 'required_field')->assertJsonPath('reasons.0.count', 1);
        $this->assertStringContainsString('Novo analisar', $res->json('reasons.0.text'));
    }

    public function test_publish_with_migrate_moves_the_running_requests_and_keeps_the_draft_and_the_deadline(): void
    {
        $a = $this->running();
        $b = $this->running();
        $task = TaskProjection::where('process_instance_id', $a->id)->where('stage_key', 'analisar')->firstOrFail();
        $dueAt = $task->due_at;
        TaskDraft::create(['task_projection_id' => $task->id, 'user_id' => $this->dev('gef')->id, 'payload' => ['parecer' => 'rascunho']]);
        $draft = $this->compatibleDraft();

        $res = $this->as('publisher')->postJson("/api/v1/definitions/migra/versions/{$draft->version}/publish", ['migrate' => true])->assertStatus(202);
        $res->assertJsonPath('migration.status', 'pending')->assertJsonPath('migration.counts.total', 2)->assertJsonPath('migration.fromVersion', 1)->assertJsonPath('migration.toVersion', 2);
        $migrationId = $res->json('migration.id');

        $this->assertSame(0, app(InstanceMigrations::class)->runPending()); // a versão nova ainda não está no motor
        $this->drainOutbox();
        $this->assertSame(2, app(InstanceMigrations::class)->runPending());

        $report = $this->as('publisher')->getJson("/api/v1/definitions/migra/migrations/$migrationId")->assertOk();
        $report->assertJsonPath('status', 'done')->assertJsonPath('counts.migrated', 1)->assertJsonPath('counts.migratedDraftKept', 1)->assertJsonPath('counts.failed', 0)->assertJsonPath('canUndo', true);
        $this->assertCount(2, $this->engine->migrations);
        $v2 = $draft->fresh();
        $this->assertSame([$v2->id, $v2->id], [$a->fresh()->definition_version_id, $b->fresh()->definition_version_id]);
        $this->assertSame($v2->stages()->where('stage_key', 'analisar')->value('id'), $task->fresh()->stage_version_id);
        $this->assertSame($dueAt?->toIso8601String(), $task->fresh()->due_at?->toIso8601String());
        $this->assertSame('rascunho', TaskDraft::where('task_projection_id', $task->id)->firstOrFail()->payload['parecer']);
        $this->assertSame(1, AuditEvent::where('action', 'instance.migrated')->where('process_instance_id', $a->id)->count());

        // aviso só por e-mail (o sino exige uma solicitação): a quem pediu, e nenhum sino
        $mail = NotificationMessage::where('event', 'migration.finished')->where('recipient_user_id', $this->dev('publisher')->id)->sole();
        $this->assertSame('Migração para a v2 concluída', $mail->subject);
        $this->assertStringContainsString('/flows/migra/migrations/'.$migrationId, $mail->body);
        $this->assertSame(0, UserNotification::where('type', 'migration_finished')->count());

        $event = collect($this->as('admin')->getJson("/api/v1/process-instances/{$a->id}/timeline")->json('data'))->firstWhere('type', 'instance.migrated');
        $this->assertSame('Passou para a versão 2', $event['title']);
    }

    public function test_one_failure_does_not_stop_the_others_and_can_be_retried(): void
    {
        $a = $this->running();
        $b = $this->running();
        // "a" está processando uma ação: não pode ser migrada agora
        TaskProjection::where('process_instance_id', $a->id)->where('stage_key', 'analisar')->update(['status' => TaskProjection::COMPLETING]);
        $draft = $this->compatibleDraft();
        $migrationId = $this->as('publisher')->postJson("/api/v1/definitions/migra/versions/{$draft->version}/publish", ['migrate' => true])->assertStatus(202)->json('migration.id');
        $this->drainOutbox();
        app(InstanceMigrations::class)->runPending();

        $report = $this->as('publisher')->getJson("/api/v1/definitions/migra/migrations/$migrationId")->assertOk();
        $report->assertJsonPath('counts.migrated', 1)->assertJsonPath('counts.failed', 1);
        $failed = collect($report->json('items'))->firstWhere('status', 'failed');
        $this->assertSame($a->number, $failed['number']);
        $this->assertSame(InstanceMigrations::TEXTS['busy'], $failed['reason']);
        $this->assertSame($draft->fresh()->id, $b->fresh()->definition_version_id);

        TaskProjection::where('process_instance_id', $a->id)->where('stage_key', 'analisar')->update(['status' => TaskProjection::OPEN]);
        $this->as('publisher')->postJson("/api/v1/definitions/migra/migrations/$migrationId/retry")->assertStatus(202);
        app(InstanceMigrations::class)->runPending();
        $this->as('publisher')->getJson("/api/v1/definitions/migra/migrations/$migrationId")->assertJsonPath('counts.migrated', 2)->assertJsonPath('counts.failed', 0);
    }

    public function test_undo_returns_the_requests_to_the_previous_version(): void
    {
        $a = $this->running();
        $draft = $this->compatibleDraft();
        $migrationId = $this->as('publisher')->postJson("/api/v1/definitions/migra/versions/{$draft->version}/publish", ['migrate' => true])->json('migration.id');
        $this->drainOutbox();
        app(InstanceMigrations::class)->runPending();
        $v1 = $this->catalog->versions()->where('version', 1)->firstOrFail();

        $res = $this->as('publisher')->postJson("/api/v1/definitions/migra/migrations/$migrationId/undo")->assertOk();

        $res->assertJsonPath('status', 'undone')->assertJsonPath('counts.undone', 1)->assertJsonPath('canUndo', false);
        $this->assertSame($v1->id, $a->fresh()->definition_version_id);
        $this->assertSame($v1->stages()->where('stage_key', 'analisar')->value('id'), TaskProjection::where('process_instance_id', $a->id)->where('stage_key', 'analisar')->value('stage_version_id'));
        $this->assertSame(1, AuditEvent::where('action', 'instance.migration_undone')->count());
        $this->as('publisher')->postJson("/api/v1/definitions/migra/migrations/$migrationId/undo")->assertStatus(409);
    }

    public function test_publish_without_migrate_leaves_the_running_requests_where_they_are(): void
    {
        $a = $this->running();
        $draft = $this->compatibleDraft();

        $this->as('publisher')->postJson("/api/v1/definitions/migra/versions/{$draft->version}/publish")->assertStatus(202)->assertJsonPath('migration', null);
        $this->drainOutbox();

        $this->assertSame(0, InstanceMigration::count());
        $this->assertSame($this->catalog->versions()->where('version', 1)->value('id'), $a->fresh()->definition_version_id);
        $this->assertSame(0, InstanceMigrationItem::count());
    }
}
