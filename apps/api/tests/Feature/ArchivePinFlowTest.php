<?php

namespace Tests\Feature;

use App\Flow\FlowFactory;
use App\Models\AuditEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArchivePinFlowTest extends TestCase
{
    use RefreshDatabase;

    private ProcessCatalog $flow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->flow = app(FlowFactory::class)->create(['name' => 'Fluxo teste', 'key' => 'archive_test', 'category' => 'Qualidade'], $this->dev('designer'));
        $version = $this->flow->latestVersion();
        $version->update(['status' => ProcessDefinitionVersion::STATUS_PUBLISHED, 'engine_definition_id' => 'test-engine']);
        $this->flow->update(['current_published_version_id' => $version->id]);
    }

    public function test_archive_permissions_visibility_and_idempotency(): void
    {
        $url = '/api/v1/flows/archive_test';
        $this->as('designer')->postJson($url.'/archive')->assertForbidden();
        $this->as('designer')->postJson($url.'/unarchive')->assertForbidden();
        $this->as('admin')->postJson($url.'/archive')->assertOk()->assertJsonPath('flow.archived.by.id', $this->dev('admin')->id);
        $this->as('admin')->postJson($url.'/archive')->assertOk();
        $this->assertSame(1, AuditEvent::where('action', 'flow.archived')->count());
        foreach (['admin', 'designer', 'cq'] as $user) {
            $this->as($user)->getJson('/api/v1/catalog/processes')->assertOk()->assertJsonCount(0, 'data');
        }
        $this->as('designer')->getJson('/api/v1/catalog/processes?includeArchived=1')->assertJsonCount(0, 'data');
        $this->as('admin')->getJson('/api/v1/catalog/processes?includeArchived=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.canStart', false)->assertJsonPath('data.0.startDraft', null);
        $this->as('admin')->getJson($url)->assertOk()->assertJsonPath('flow.openInstances', 0);
        $this->as('admin')->postJson($url.'/unarchive')->assertOk()->assertJsonPath('flow.archived', null);
        $this->as('admin')->postJson($url.'/unarchive')->assertOk();
        $this->assertSame(1, AuditEvent::where('action', 'flow.unarchived')->count());
        $this->as('cq')->getJson('/api/v1/catalog/processes')->assertJsonPath('data.0.canStart', true);
    }

    public function test_archived_blocks_new_requests(): void
    {
        $this->as('admin')->postJson('/api/v1/flows/archive_test/archive')->assertOk();
        $this->as('cq')->getJson('/api/v1/flows/archive_test/start-form')->assertConflict()->assertJsonPath('code', 'flow_archived')
            ->assertJsonPath('detail', 'Este fluxo está arquivado e não aceita novas solicitações. Peça a um administrador para desarquivá-lo.');
        $this->as('cq')->putJson('/api/v1/flows/archive_test/start-draft', ['data' => ['x' => 'y']])->assertConflict()->assertJsonPath('code', 'flow_archived');
        $this->as('cq')->withHeader('Idempotency-Key', 'archived-start')->postJson('/api/v1/process-instances', ['flowKey' => 'archive_test', 'data' => []])->assertConflict()->assertJsonPath('code', 'flow_archived');
        $this->assertDatabaseCount('process_instance', 0);
    }

    public function test_pins_are_personal_idempotent_and_survive_archival_without_audit(): void
    {
        $url = '/api/v1/flows/archive_test/pin';
        $count = AuditEvent::where('entity_type', 'process_catalog')->count();
        $this->as('cq')->putJson($url)->assertNoContent();
        $this->as('cq')->putJson($url)->assertNoContent();
        $this->assertDatabaseCount('user_pinned_flows', 1);
        $this->as('cq')->getJson('/api/v1/catalog/processes')->assertJsonPath('data.0.pinned', true);
        $this->as('admin')->getJson('/api/v1/catalog/processes')->assertJsonPath('data.0.pinned', false);
        $this->as('admin')->deleteJson($url)->assertNoContent();
        $this->assertSame($count, AuditEvent::where('entity_type', 'process_catalog')->count());
        $this->as('admin')->postJson('/api/v1/flows/archive_test/archive')->assertOk();
        $this->as('cq')->putJson($url)->assertNotFound();
        $this->as('admin')->deleteJson($url)->assertNotFound();
        $this->as('admin')->postJson('/api/v1/flows/archive_test/unarchive')->assertOk();
        $this->as('cq')->getJson('/api/v1/catalog/processes')->assertJsonPath('data.0.pinned', true);
        $this->as('cq')->deleteJson($url)->assertNoContent();
        $this->as('cq')->deleteJson($url)->assertNoContent();
        $this->assertDatabaseCount('user_pinned_flows', 0);
        $this->flow->update(['current_published_version_id' => null]);
        $this->as('cq')->putJson($url)->assertNotFound();
        $this->as('designer')->putJson($url)->assertNoContent();
    }
}
