<?php

namespace Tests\Integration;

use App\Engine\FlowableRestClient;
use App\Flow\FlowBlueprint as B;
use App\Flow\PublishService;
use App\Flow\VersionService;
use App\Forms\FormioBuilder as F;
use App\Migration\InstanceMigrations;
use App\Models\InstanceMigration;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion as S;
use App\Models\TaskProjection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * N14 contra um Flowable REST REAL: a migração do motor leva a solicitação para a definição nova sem trocar a tarefa
 * aberta, o fluxo termina na versão nova e o "desfazer" volta para a anterior.
 * Executar com: FLOWABLE_IT_URL=http://127.0.0.1:18090/flowable-rest FLOWABLE_IT_USER=... FLOWABLE_IT_PASSWORD=... php artisan test --testsuite=Integration
 */
#[Group('flowable')]
class InstanceMigrationEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private ProcessCatalog $catalog;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('FLOWABLE_IT_URL')) {
            $this->markTestSkipped('Defina FLOWABLE_IT_URL para rodar contra um Flowable REST real.');
        }
        config([
            'bpm.engine.base_url' => rtrim((string) getenv('FLOWABLE_IT_URL'), '/'),
            'bpm.engine.username' => getenv('FLOWABLE_IT_USER'),
            'bpm.engine.password' => getenv('FLOWABLE_IT_PASSWORD'),
        ]);
        Storage::fake('attachments_local');
        $this->seedIdentity();
        $this->key = 'migra_'.Str::lower(Str::random(6));
        $this->catalog = B::create(['key' => $this->key, 'name' => 'Migração IT', 'category' => 'T', 'prefix' => 'MIG', 'stages' => [
            ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
            ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
            ['key' => 'analisar', 'name' => 'Analisar', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::text('parecer', 'Parecer')]]],
            ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'COMITE', 'form' => ['components' => [F::text('ok', 'De acordo')]]],
            ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
        ], 'transitions' => [['inicio', 'abrir'], ['abrir', 'analisar'], ['analisar', 'aprovar'], ['aprovar', 'fim']]], $this->dev('designer'));
        app(PublishService::class)->publish($this->catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
    }

    private function start(): string
    {
        $id = $this->as('cq')->withHeader('Idempotency-Key', 'it-'.Str::random(12))->postJson('/api/v1/process-instances', ['flowKey' => $this->key, 'data' => ['item' => 'X']])->assertStatus(202)->json('instance.id');
        $this->drainOutbox();

        return $id;
    }

    private function completeOpen(string $instanceId, string $stage, string $user, array $data): void
    {
        $task = TaskProjection::where('process_instance_id', $instanceId)->where('stage_key', $stage)->whereIn('status', TaskProjection::ACTIVE)->firstOrFail();
        if ($task->status === TaskProjection::OPEN) {
            $this->as($user)->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        }
        $this->as($user)->withHeader('Idempotency-Key', 'it-'.Str::random(12))->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => $data])->assertStatus(202);
        $this->drainOutbox();
    }

    /** @return list<string> */
    private function engineTaskIds(string $instanceId): array
    {
        return array_column(app(FlowableRestClient::class)->activeTasks((string) ProcessInstance::find($instanceId)->engine_process_instance_id), 'id');
    }

    public function test_migrate_to_the_new_version_finish_there_and_undo(): void
    {
        $a = $this->start();
        $b = $this->start();
        $taskA = TaskProjection::where('process_instance_id', $a)->where('stage_key', 'analisar')->firstOrFail();
        $engineIdsBefore = $this->engineTaskIds($a);

        $draft = app(VersionService::class)->createDraft($this->catalog->fresh(), $this->dev('designer'));
        $stage = $draft->stages()->where('stage_key', 'analisar')->firstOrFail();
        $stage->update(['description' => 'Texto novo', 'config' => ['slaDays' => 5]]);
        $schema = $stage->form->schema;
        $schema['components'][] = F::text('obs', 'Observação');
        $stage->form->update(['schema' => $schema]);
        $this->takeEdit($this->key, $draft->version, 'publisher', handOver: true);

        $res = $this->as('publisher')->postJson("/api/v1/definitions/{$this->key}/versions/{$draft->version}/publish", ['migrate' => true])->assertStatus(202);
        $migrationId = $res->json('migration.id');
        $this->assertNotNull($migrationId);
        $this->drainOutbox();
        $this->assertNotNull($draft->fresh()->engine_definition_id, 'Deploy da v2 não confirmado');

        app(InstanceMigrations::class)->runPending();

        $migration = InstanceMigration::findOrFail($migrationId);
        $this->assertSame([InstanceMigration::DONE, 2, 0], [$migration->status, app(InstanceMigrations::class)->counts($migration)['migrated'], app(InstanceMigrations::class)->counts($migration)['failed']], (string) json_encode(app(InstanceMigrations::class)->present($migration)['items']));
        $this->assertSame($draft->fresh()->id, ProcessInstance::find($a)->definition_version_id);
        $this->assertSame($engineIdsBefore, $this->engineTaskIds($a), 'a migração do motor mantém a tarefa aberta');
        $this->assertSame($taskA->id, TaskProjection::where('process_instance_id', $a)->where('stage_key', 'analisar')->value('id'));

        // a solicitação segue e termina na versão nova
        $this->completeOpen($a, 'analisar', 'gef', ['parecer' => 'ok', 'obs' => 'nova']);
        $this->completeOpen($a, 'aprovar', 'comite', ['ok' => 'sim']);
        $this->assertSame(ProcessInstance::COMPLETED, ProcessInstance::find($a)->status);

        // desfazer: a outra solicitação ainda está em "analisar" e volta para a versão 1
        $res = $this->as('publisher')->postJson("/api/v1/definitions/{$this->key}/migrations/$migrationId/undo")->assertOk();
        $v1 = $this->catalog->versions()->where('version', 1)->firstOrFail();
        $this->assertSame($v1->id, ProcessInstance::find($b)->definition_version_id, (string) json_encode($res->json('items')));
        $this->completeOpen($b, 'analisar', 'gef', ['parecer' => 'ok']);
        $this->assertSame(['aprovar'], array_column(app(FlowableRestClient::class)->activeTasks((string) ProcessInstance::find($b)->engine_process_instance_id), 'taskDefinitionKey'));
    }
}
