<?php

namespace Tests\Feature;

use App\Flow\CatalogAreas;
use App\Models\AuditEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Settings\Types\CategoriesSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CatalogAreasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
    }

    private function flow(string $key, string $category = 'Qualidade'): ProcessCatalog
    {
        return ProcessCatalog::create(['key' => $key, 'name' => $key, 'category' => $category, 'status' => 'active', 'instance_prefix' => 'QA']);
    }

    private function snapshot(string $area = 'Qualidade'): string
    {
        return $this->as('admin')->getJson('/api/v1/admin/catalog/areas/'.rawurlencode($area).'/flows')->assertOk()->json('snapshot');
    }

    public function test_all_routes_require_settings_manage(): void
    {
        foreach (['cq', 'designer'] as $user) {
            $this->as($user)->getJson('/api/v1/admin/catalog/areas')->assertForbidden();
            $this->as($user)->getJson('/api/v1/admin/catalog/areas/Qualidade/flows')->assertForbidden();
            $this->as($user)->deleteJson('/api/v1/admin/catalog/areas/Qualidade')->assertForbidden();
            $this->as($user)->patchJson('/api/v1/admin/catalog/areas/Qualidade')->assertForbidden();
        }
    }

    public function test_counts_include_all_states_and_exclude_tour(): void
    {
        $c = $this->flow('published');
        $v = ProcessDefinitionVersion::create(['catalog_id' => $c->id, 'version' => 1, 'status' => 'published']);
        $c->update(['current_published_version_id' => $v->id]);
        ProcessDefinitionVersion::create(['catalog_id' => $c->id, 'version' => 2, 'status' => 'draft']);
        $this->flow('building');
        $this->flow('archived')->update(['status' => 'archived']);
        $this->flow('tour')->update(['tour_owner_id' => User::where('username', 'admin')->firstOrFail()->id]);
        $this->flow('legacy', 'Geral');
        $r = $this->as('admin')->getJson('/api/v1/admin/catalog/areas')->assertOk();
        $this->assertSame(['total' => 3, 'published' => 1, 'building' => 1, 'archived' => 1, 'withDraft' => 1], $r->json('data.0.counts'));
        $r->assertJsonPath('other.counts.total', 1);
        $this->as('admin')->getJson('/api/v1/admin/catalog/areas/Outros/flows')->assertOk()->assertJsonPath('data.0.key', 'legacy');
        $this->assertSame($r->json('data.0.snapshot'), $this->snapshot());
    }

    public function test_delete_moves_all_flows_without_changing_versions_or_instances_and_audits(): void
    {
        $c = $this->flow('published');
        $v = ProcessDefinitionVersion::create(['catalog_id' => $c->id, 'version' => 1, 'status' => 'published', 'hash' => str_repeat('a', 64)]);
        $c->update(['current_published_version_id' => $v->id]);
        $this->flow('archived')->update(['status' => 'archived']);
        $before = $v->fresh()->getAttributes();
        $instances = ProcessInstance::count();
        $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['snapshot' => $this->snapshot(), 'destination' => 'Compras'])
            ->assertOk()->assertExactJson(['moved' => 2, 'destination' => 'Compras']);
        $this->assertSame($before, $v->fresh()->getAttributes());
        $this->assertSame($instances, ProcessInstance::count());
        $this->assertSame(2, ProcessCatalog::where('category', 'Compras')->count());
        $this->assertNotContains('Qualidade', app(CatalogAreas::class)->names());
        $event = AuditEvent::where('action', 'catalog.area_deleted')->firstOrFail();
        $this->assertSame(2, $event->data['moved']);
        $this->assertSame(['archived', 'published'], $event->data['keys']);
    }

    public function test_stale_snapshot_returns_current_flows_without_mutating_and_allows_reconfirmation(): void
    {
        $snapshot = $this->snapshot();
        $this->flow('arrived');
        $r = $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['snapshot' => $snapshot, 'destination' => 'Outros'])
            ->assertConflict()->assertJsonPath('code', 'area_changed')->assertJsonPath('counts.total', 1)->assertJsonPath('flows.0.key', 'arrived');
        $this->assertSame('Qualidade', ProcessCatalog::firstOrFail()->category);
        $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['snapshot' => $r->json('snapshot'), 'destination' => 'Outros'])->assertOk();
    }

    public function test_rename_is_atomic_updates_archived_and_rejects_duplicate_reserved_and_long_names(): void
    {
        $c = $this->flow('archived');
        $c->update(['status' => 'archived']);
        foreach (['compras', 'OUTROS', 'Todas', str_repeat('a', 41)] as $name) {
            $this->as('admin')->patchJson('/api/v1/admin/catalog/areas/Qualidade', ['name' => $name, 'snapshot' => $this->snapshot()])->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        $this->as('admin')->patchJson('/api/v1/admin/catalog/areas/Qualidade', ['name' => 'Gestão', 'snapshot' => $this->snapshot()])->assertOk()->assertJsonPath('moved', 1);
        $this->assertSame('Gestão', $c->fresh()->category);
        $this->assertSame(1, AuditEvent::where('action', 'catalog.area_renamed')->count());
    }

    public function test_reserved_last_destination_and_snapshot_protections(): void
    {
        foreach (['Outros', 'Todas'] as $area) {
            $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/'.$area, ['destination' => null, 'snapshot' => str_repeat('a', 64)])->assertUnprocessable()->assertJsonPath('code', 'area_reserved');
        }
        $this->flow('one');
        $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['destination' => null, 'snapshot' => $this->snapshot()])->assertUnprocessable()->assertJsonPath('code', 'destination_required');
        foreach (['Qualidade', 'inexistente'] as $destination) {
            $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['destination' => $destination, 'snapshot' => $this->snapshot()])->assertUnprocessable()->assertJsonPath('code', 'destination_invalid');
        }
        $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['destination' => 'Outros'])->assertUnprocessable();
        app(SettingsRepository::class)->update(new CategoriesSettings, ['items' => ['Qualidade']], User::where('username', 'admin')->firstOrFail());
        $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['destination' => 'Outros', 'snapshot' => $this->snapshot()])->assertUnprocessable()->assertJsonPath('code', 'area_last');
    }

    public function test_settings_cannot_orphan_flows_and_editor_cannot_revive_area(): void
    {
        $c = $this->flow('editor');
        $this->as('admin')->putJson('/api/v1/admin/settings/categories', ['items' => ['Compras']])->assertConflict()->assertJsonPath('code', 'area_has_flows');
        $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['destination' => 'Outros', 'snapshot' => $this->snapshot()])->assertOk();
        $this->as('designer')->patchJson('/api/v1/flows/editor', ['category' => 'Qualidade'])->assertUnprocessable()->assertJsonPath('currentCategory', 'Outros')->assertJsonValidationErrors('category');
        $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Fluxo novo', 'category' => 'Qualidade'])->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->assertSame('Outros', $c->fresh()->category);
    }

    public function test_failure_rolls_back_flows_settings_and_audit(): void
    {
        $c = $this->flow('rollback');
        $snapshot = $this->snapshot();
        AuditEvent::creating(function ($event) {
            if ($event->action === 'catalog.area_deleted') {
                throw new RuntimeException('falha simulada');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['destination' => 'Outros', 'snapshot' => $snapshot]);
            $this->fail('Deveria falhar');
        } catch (RuntimeException $e) {
            $this->assertSame('falha simulada', $e->getMessage());
        }
        $this->assertSame('Qualidade', $c->fresh()->category);
        $this->assertContains('Qualidade', app(CatalogAreas::class)->names());
        $this->assertSame(0, AuditEvent::where('action', 'catalog.area_deleted')->count());
    }

    public function test_legacy_normalization_is_idempotent_and_excludes_tour(): void
    {
        $c = $this->flow('legacy', 'Geral');
        $tour = $this->flow('tour', 'Geral');
        $tour->update(['tour_owner_id' => User::where('username', 'admin')->firstOrFail()->id]);
        $migration = require database_path('migrations/2026_12_09_000100_normalize_catalog_areas.php');
        $migration->up();
        $migration->up();
        $this->assertSame('Outros', $c->fresh()->category);
        $this->assertSame('Geral', $tour->fresh()->category);
    }

    public function test_empty_area_can_be_deleted_and_meta_reflects_change_immediately(): void
    {
        $this->as('admin')->getJson('/api/v1/meta')->assertJsonPath('categories.0', 'Qualidade');
        $this->as('admin')->deleteJson('/api/v1/admin/catalog/areas/Qualidade', ['snapshot' => $this->snapshot(), 'destination' => null])->assertOk()->assertExactJson(['moved' => 0, 'destination' => null]);
        $this->as('admin')->getJson('/api/v1/meta')->assertOk()->assertJsonPath('categories', ['Compras', 'Operações', 'Financeiro', 'Outros']);
    }

    public function test_snapshot_detects_replaced_flow_even_when_count_is_unchanged_and_rename_conflicts(): void
    {
        $c = $this->flow('old');
        $token = $this->snapshot();
        $c->delete();
        $this->flow('new');
        $this->as('admin')->patchJson('/api/v1/admin/catalog/areas/Qualidade', ['snapshot' => $token, 'name' => 'Renomeada'])
            ->assertConflict()->assertJsonPath('counts.total', 1)->assertJsonPath('flows.0.key', 'new');
        $this->assertContains('Qualidade', app(\App\Flow\CatalogAreas::class)->names());
    }
}
