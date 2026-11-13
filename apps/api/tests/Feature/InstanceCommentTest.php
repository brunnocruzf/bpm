<?php

namespace Tests\Feature;

use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InstanceCommentTest extends TestCase
{
    use RefreshDatabase;

    public function test_visible_user_can_comment_and_mention_another_visible_user(): void
    {
        $this->seedIdentity();
        $requester = $this->dev('cq');
        $mentioned = $this->dev('admin');
        $catalog = ProcessCatalog::create(['key' => 'comentarios', 'name' => 'Comentários', 'category' => 'Teste', 'instance_prefix' => 'COM', 'status' => 'published', 'created_by' => $requester->id]);
        $version = ProcessDefinitionVersion::create(['catalog_id' => $catalog->id, 'version' => 1, 'status' => 'published', 'settings' => []]);
        $instance = ProcessInstance::create([
            'catalog_id' => $catalog->id, 'definition_version_id' => $version->id, 'number' => 'COM-000001/26', 'sequence_year' => 2026, 'sequence_value' => 1,
            'requester_id' => $requester->id, 'requester_name' => $requester->name, 'requester_area' => $requester->area,
            'status' => ProcessInstance::RUNNING, 'data' => [], 'started_at' => now(), 'is_test' => false,
        ]);

        $response = $this->as('cq')->postJson("/api/v1/process-instances/{$instance->id}/comments", [
            'body' => 'Gabriel, veja este ponto.',
            'mentionedUserIds' => [$mentioned->id],
        ]);

        $response->assertCreated()->assertJsonPath('comment.body', 'Gabriel, veja este ponto.');
        $this->assertDatabaseHas('audit_event', ['action' => 'instance.commented', 'process_instance_id' => $instance->id]);
        $this->as('cq')->getJson("/api/v1/process-instances/{$instance->id}/comments")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_process_manager_can_hide_comment_and_other_viewers_do_not_see_text(): void
    {
        $this->seedIdentity();
        $requester = $this->dev('cq');
        $manager = $this->dev('admin');
        $catalog = ProcessCatalog::create(['key' => 'ocultar', 'name' => 'Ocultar', 'category' => 'Teste', 'instance_prefix' => 'OCL', 'status' => 'published', 'created_by' => $requester->id]);
        $version = ProcessDefinitionVersion::create(['catalog_id' => $catalog->id, 'version' => 1, 'status' => 'published', 'settings' => []]);
        $instance = ProcessInstance::create([
            'catalog_id' => $catalog->id, 'definition_version_id' => $version->id, 'number' => 'OCL-000001/26', 'sequence_year' => 2026, 'sequence_value' => 1,
            'requester_id' => $requester->id, 'requester_name' => $requester->name, 'status' => ProcessInstance::RUNNING,
            'data' => [], 'started_at' => now(), 'is_test' => false,
        ]);
        $comment = $this->as('cq')->postJson("/api/v1/process-instances/{$instance->id}/comments", ['body' => 'Texto a ocultar'])->json('comment.id');

        $this->as('admin')->postJson("/api/v1/process-instances/{$instance->id}/comments/{$comment}/hide", ['reason' => 'Contém dado pessoal.'])->assertOk();
        $this->as('cq')->getJson("/api/v1/process-instances/{$instance->id}/comments")->assertJsonPath('data.0.body', 'Comentário oculto por Ana Administradora: Contém dado pessoal.');
        $this->assertDatabaseHas('audit_event', ['action' => 'instance.comment_hidden', 'process_instance_id' => $instance->id]);
    }
}
