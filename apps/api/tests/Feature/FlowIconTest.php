<?php

namespace Tests\Feature;

use App\Flow\FlowIcons;
use App\Models\AuditEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FlowIconTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
    }

    private function create(array $extra = []): string
    {
        return $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Fluxo com ícone', 'category' => 'Qualidade', ...$extra])
            ->assertCreated()->json('flow.key');
    }

    /** Os 74 ids da primeira entrega: já podem estar gravados, nunca podem sair nem mudar de nome. */
    private const FIRST_74 = [
        'workflow', 'file-text', 'clipboard-list', 'clipboard-check', 'folder-open', 'inbox', 'send', 'mail',
        'calendar-days', 'bell', 'star', 'flag', 'bookmark', 'tag', 'wallet', 'banknote', 'credit-card',
        'receipt', 'landmark', 'piggy-bank', 'calculator', 'hand-coins', 'chart-no-axes-combined',
        'badge-dollar-sign', 'shopping-cart', 'package', 'truck', 'warehouse', 'boxes', 'store', 'container',
        'forklift', 'package-check', 'route', 'users', 'user-plus', 'user-check', 'id-card', 'briefcase',
        'graduation-cap', 'heart-pulse', 'plane', 'building-2', 'umbrella', 'shield-check', 'badge-check',
        'siren', 'hard-hat', 'flask-conical', 'search-check', 'scale', 'gavel', 'file-pen', 'lock-keyhole',
        'laptop', 'server', 'wrench', 'settings', 'key-round', 'monitor', 'headset', 'bug', 'cpu', 'database',
        'handshake', 'megaphone', 'target', 'leaf', 'factory', 'fuel', 'zap', 'gauge', 'hammer', 'lightbulb',
    ];

    public function test_the_list_is_fixed_at_329_unique_kebab_case_ids(): void
    {
        $this->assertCount(74, self::FIRST_74);
        $this->assertCount(329, FlowIcons::ALL);
        $this->assertSame(FlowIcons::ALL, array_values(array_unique(FlowIcons::ALL)));
        foreach (FlowIcons::ALL as $id) {
            $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $id);
            $this->assertLessThanOrEqual(40, strlen($id));
        }
        $this->assertContains('workflow', FlowIcons::ALL);
    }

    public function test_the_first_74_ids_are_still_accepted(): void
    {
        foreach (self::FIRST_74 as $id) {
            $this->assertTrue(FlowIcons::isValid($id), $id);
        }
        $key = $this->create();
        foreach ([self::FIRST_74[0], self::FIRST_74[40], self::FIRST_74[73], 'trophy', 'thumbs-up', 'git-pull-request'] as $id) {
            $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => $id])->assertOk()->assertJsonPath('flow.icon', $id);
        }
    }

    public function test_the_openapi_enum_mirrors_the_list(): void
    {
        $this->assertSame(1, preg_match('/^    FlowIconId:\n(?:.*\n){2}      enum: \[(.+)\]$/m', (string) file_get_contents(base_path('openapi.yaml')), $m));
        $this->assertSame(FlowIcons::ALL, array_map('trim', explode(',', $m[1])));
    }

    public function test_create_with_a_valid_icon_returns_it_in_the_flow_and_in_the_catalog(): void
    {
        $key = $this->create(['icon' => 'truck']);
        $this->assertSame('truck', ProcessCatalog::where('key', $key)->value('icon'));
        $this->as('designer')->getJson("/api/v1/flows/$key")->assertOk()->assertJsonPath('flow.icon', 'truck');
        $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Outro', 'category' => 'Qualidade', 'icon' => 'bug'])->assertCreated()->assertJsonPath('flow.icon', 'bug');
    }

    public function test_create_without_an_icon_leaves_it_null_everywhere(): void
    {
        $key = $this->create();
        $this->as('designer')->getJson("/api/v1/flows/$key")->assertOk()->assertJsonPath('flow.icon', null);
        $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Com nulo', 'category' => 'Qualidade', 'icon' => null])->assertCreated()->assertJsonPath('flow.icon', null);
    }

    public function test_an_icon_outside_the_list_is_a_422_in_portuguese(): void
    {
        foreach (['inexistente', '<svg/>', 'https://x/y.svg', 'Truck', ['truck'], 12] as $bad) {
            $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Fluxo ruim', 'category' => 'Qualidade', 'icon' => $bad])
                ->assertUnprocessable()->assertJsonPath('errors.icon.0', 'Ícone inválido.');
        }
        $this->assertSame(0, ProcessCatalog::where('name', 'Fluxo ruim')->count());
        $key = $this->create();
        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => 'nao-existe'])->assertUnprocessable()->assertJsonPath('errors.icon.0', 'Ícone inválido.');
        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => ['truck']])->assertUnprocessable()->assertJsonPath('errors.icon.0', 'Ícone inválido.');
        $this->assertNull(ProcessCatalog::where('key', $key)->value('icon'));
    }

    public function test_patch_sets_clears_and_preserves_the_icon(): void
    {
        $key = $this->create(['icon' => 'truck']);
        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => 'wallet'])->assertOk()->assertJsonPath('flow.icon', 'wallet');
        $this->as('designer')->patchJson("/api/v1/flows/$key", ['name' => 'Novo nome do fluxo'])->assertOk()->assertJsonPath('flow.icon', 'wallet');
        $this->assertSame('wallet', ProcessCatalog::where('key', $key)->value('icon'));
        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => null])->assertOk()->assertJsonPath('flow.icon', null);
        $this->assertNull(ProcessCatalog::where('key', $key)->value('icon'));
        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => 'workflow'])->assertOk()->assertJsonPath('flow.icon', 'workflow');
    }

    public function test_changing_the_icon_creates_no_version_and_changes_no_hash_or_lock_version(): void
    {
        $key = $this->create(['icon' => 'truck']);
        $catalog = ProcessCatalog::where('key', $key)->firstOrFail();
        $version = $catalog->latestVersion();
        $version->update(['status' => ProcessDefinitionVersion::STATUS_PUBLISHED, 'hash' => str_repeat('a', 64), 'engine_definition_id' => 'test-engine']);
        $catalog->update(['current_published_version_id' => $version->id]);
        $snapshot = fn () => ProcessDefinitionVersion::where('catalog_id', $catalog->id)->orderBy('version')->get(['version', 'status', 'hash', 'lock_version', 'updated_at'])->toArray();
        $before = $snapshot();

        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => 'wallet'])->assertOk();
        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => null])->assertOk();

        $this->assertSame($before, $snapshot());
        $this->assertCount(1, $before);
    }

    public function test_roles_without_permission_keep_getting_the_current_error(): void
    {
        $key = $this->create();
        $this->as('cq')->patchJson("/api/v1/flows/$key", ['icon' => 'truck'])->assertForbidden();
        $this->as('cq')->postJson('/api/v1/flows', ['name' => 'Sem permissão', 'category' => 'Qualidade', 'icon' => 'truck'])->assertForbidden();
        $this->assertNull(ProcessCatalog::where('key', $key)->value('icon'));
    }

    public function test_the_audit_diff_of_flow_updated_records_the_icon_change(): void
    {
        $key = $this->create(['icon' => 'truck']);
        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => 'wallet'])->assertOk();
        $event = AuditEvent::where('action', 'flow.updated')->latest('occurred_at')->firstOrFail();
        $this->assertSame(['from' => 'truck', 'to' => 'wallet'], $event->diff['icon']);
        $this->assertContains('icon', $event->data['fields']);

        $this->as('designer')->patchJson("/api/v1/flows/$key", ['icon' => null])->assertOk();
        $cleared = AuditEvent::where('action', 'flow.updated')->get()->last();
        $this->assertSame(['from' => 'wallet', 'to' => null], $cleared->diff['icon']);
    }

    public function test_the_catalog_listing_carries_icon_for_every_flow(): void
    {
        $key = $this->create(['icon' => 'truck']);
        $plain = $this->create(['name' => 'Sem ícone']);
        $this->as('designer')->getJson('/api/v1/catalog/processes')->assertOk()
            ->assertJsonFragment(['key' => $key, 'icon' => 'truck'])->assertJsonFragment(['key' => $plain, 'icon' => null]);
    }
}
