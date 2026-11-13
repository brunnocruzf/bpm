<?php

namespace Tests\Feature;

use App\Models\UserView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_views_are_personal_and_one_saved_view_can_be_default_per_screen(): void
    {
        $this->seedIdentity();
        $payload = ['screen' => 'tasks', 'name' => 'Aguardando compras', 'query' => ['status' => 'open', 'sort' => 'due'], 'isDefault' => true];
        $id = $this->as('cq')->postJson('/api/v1/me/views', $payload)->assertCreated()->assertJsonPath('isDefault', true)->json('id');

        $other = $this->as('designer')->getJson('/api/v1/me/views?screen=tasks')->assertOk()->assertJsonCount(0, 'data');
        $this->as('cq')->postJson('/api/v1/me/views', ['screen' => 'tasks', 'name' => 'Concluídas', 'query' => ['status' => 'completed'], 'isDefault' => true])->assertCreated()->assertJsonPath('isDefault', true);

        $this->assertFalse(UserView::findOrFail($id)->is_default);
        $this->as('cq')->putJson('/api/v1/me/views/default', ['screen' => 'tasks', 'viewId' => $id])->assertNoContent();
        $this->assertTrue(UserView::findOrFail($id)->is_default);
        $this->as('designer')->deleteJson('/api/v1/me/views/'.$id)->assertNotFound();
    }

    public function test_view_rejects_filters_not_supported_by_the_selected_screen(): void
    {
        $this->seedIdentity();
        $this->as('cq')->postJson('/api/v1/me/views', ['screen' => 'tasks', 'name' => 'Inválida', 'query' => ['assigneeToMe' => 'true']])->assertUnprocessable();
    }
}
