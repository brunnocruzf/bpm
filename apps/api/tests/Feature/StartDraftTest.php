<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint;
use App\Forms\FormioBuilder as F;
use App\Models\Attachment;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as S;
use App\Models\StartDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StartDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_draft_is_personal_expires_and_reports_when_published_form_changed(): void
    {
        $this->seedIdentity();
        $catalog = FlowBlueprint::create([
            'key' => 'start_draft_test', 'name' => 'Abertura', 'category' => 'Teste', 'prefix' => 'SDT',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START],
                ['key' => 'abrir', 'name' => 'Abertura', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item'), F::text('removed', 'Removido')]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'fim']],
        ], $this->dev('designer'));
        $version = $catalog->latestVersion();
        $version->update(['status' => ProcessDefinitionVersion::STATUS_PUBLISHED]);
        $catalog->update(['status' => 'active', 'current_published_version_id' => $version->id]);

        $payload = ['data' => ['item' => 'A-1', 'removed' => 'x', 'unknown' => 'ignored']];
        $this->as('cq')->putJson('/api/v1/flows/start_draft_test/start-draft', $payload)->assertOk()->assertJsonPath('draft.data.item', 'A-1');
        $draft = StartDraft::sole();
        $this->assertSame(['item' => 'A-1', 'removed' => 'x'], $draft->data);
        $this->assertTrue($draft->expires_at->isAfter(now()->addDays(29)));

        Storage::fake('attachments_local');
        Storage::disk('attachments_local')->put('attachments/old.txt', 'draft attachment');
        $attachment = Attachment::create(['disk' => 'attachments_local', 'object_key' => 'attachments/old.txt', 'original_name' => 'old.txt', 'content_type' => 'text/plain', 'size' => 16, 'sha256' => hash('sha256', 'draft attachment'), 'uploader_id' => $this->dev('cq')->id, 'start_draft_id' => $draft->id, 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);
        $this->artisan('bpm:cleanup-orphans')->assertExitCode(0);
        $this->assertDatabaseHas('attachment', ['id' => $attachment->id, 'start_draft_id' => $draft->id]);
        $this->assertTrue(Storage::disk('attachments_local')->exists('attachments/old.txt'));

        $this->as('auditor')->getJson('/api/v1/flows/start_draft_test/start-draft')->assertForbidden();
        $form = $version->stages()->where('stage_key', 'abrir')->first()->form;
        $form->update(['schema' => ['components' => [F::text('item', 'Item')]]]);
        $this->as('cq')->getJson('/api/v1/flows/start_draft_test/start-draft')
            ->assertOk()->assertJsonPath('draft.versionChanged', false)->assertJsonPath('draft.data.item', 'A-1')->assertJsonPath('draft.droppedFields.0', 'removed');
        $this->as('cq')->deleteJson('/api/v1/flows/start_draft_test/start-draft')->assertNoContent();
        $this->assertDatabaseCount('start_draft', 0);
    }
}
