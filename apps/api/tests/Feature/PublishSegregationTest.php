<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as S;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** M24: com a segregação ligada, nenhum autor do rascunho o publica; a regra é configuração auditada da organização. */
class PublishSegregationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        FakeFlowable::install();
    }

    private function draft(string $owner): void
    {
        B::create([
            'key' => 'segregacao', 'name' => 'Segregação', 'category' => 'Teste', 'prefix' => 'SEG',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::textarea('pedido', 'Pedido')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'fim']],
        ], $this->dev($owner));
    }

    private function publish(string $as)
    {
        $this->takeEdit('segregacao', 1, $as, handOver: true);

        return $this->as($as)->postJson('/api/v1/definitions/segregacao/versions/1/publish');
    }

    public function test_rule_off_lets_the_author_publish(): void
    {
        $this->draft('publisher');

        $this->as('admin')->getJson('/api/v1/admin/settings/publishing')->assertOk()->assertJsonPath('value.requireDistinctPublisher', false);
        $this->publish('publisher')->assertStatus(202);
    }

    public function test_any_author_of_the_draft_is_refused_and_told_who_can_publish(): void
    {
        $this->draft('designer');
        $this->as('admin')->putJson('/api/v1/admin/settings/publishing', ['requireDistinctPublisher' => true])->assertOk();
        $this->assertTrue(AuditEvent::where('action', 'settings.updated')->get()->contains(fn ($e) => ($e->data['setting'] ?? null) === 'flows.publishing'));

        // a publicadora mexeu no rascunho, mesmo sem ser a última a salvar
        $version = ProcessDefinitionVersion::sole();
        DefinitionVersionEvent::create([
            'definition_version_id' => $version->id, 'seq' => 1, 'at' => now(), 'user_id' => $this->dev('publisher')->id,
            'area' => DefinitionVersionEvent::AREA_FORM, 'kind' => 'field_added', 'summary' => 'Campo incluído', 'touches' => [],
        ]);

        $this->publish('publisher')->assertForbidden()->assertJsonPath('code', 'publisher_is_author')
            ->assertJsonPath('publishers', ['Ana Administradora'])
            ->assertJsonPath('detail', 'Você alterou este rascunho, e a regra da organização exige que outra pessoa o publique. Podem publicar: Ana Administradora.');
        $this->publish('admin')->assertStatus(202);
    }

    public function test_environment_value_is_the_default_and_drafts_without_history_count_their_creator(): void
    {
        config(['bpm.publish.require_distinct_publisher' => true]);
        $this->draft('publisher');

        $this->publish('publisher')->assertForbidden()->assertJsonPath('code', 'publisher_is_author');
        $this->as('admin')->putJson('/api/v1/admin/settings/publishing', ['requireDistinctPublisher' => 'sim'])->assertStatus(422);
        $this->as('designer')->putJson('/api/v1/admin/settings/publishing', ['requireDistinctPublisher' => false])->assertForbidden();
        $this->as('admin')->putJson('/api/v1/admin/settings/publishing', ['requireDistinctPublisher' => false])->assertOk();
        $this->publish('publisher')->assertStatus(202);
    }
}
