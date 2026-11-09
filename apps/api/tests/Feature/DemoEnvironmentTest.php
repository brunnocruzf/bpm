<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Instância de demonstração (ADR-0022): banco próprio, preenchido só com perfis, raias e fluxos fictícios. */
class DemoEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_organization_is_seeded_with_the_fictitious_content(): void
    {
        config(['bpm.organization.key' => 'demo', 'bpm.organization.name' => 'TMSA (demonstração)', 'bpm.auth.demo.url' => null]);
        $this->seed(DatabaseSeeder::class);

        $this->assertTrue(BpmGroup::where('key', 'CQ')->exists());
        $this->assertNotNull(ProcessCatalog::where('key', 'item_reprovado_recebimento')->value('current_published_version_id'), 'PO 159 publicado');
        $this->assertTrue(ProcessCatalog::where('key', 'homologacao_fornecedor')->exists());
        $this->assertSame(User::SOURCE_DEMO, User::where('username', 'cq')->value('auth_source'));
        // a trilha de auditoria da demonstração se identifica como tal (separada das organizações reais)
        $this->assertSame(['demo'], AuditEvent::distinct()->pluck('organization_key')->all());

        $this->getJson('/api/v1/public/auth-config')->assertJsonPath('demoInstance', true)->assertJsonPath('methods.demo', true);
        $this->getJson('/api/v1/dev/users')->assertOk()->assertJsonFragment(['username' => 'cq']);
    }

    public function test_other_organizations_start_without_demo_flows(): void
    {
        config(['bpm.organization.key' => 'acme']);
        $this->seed(DatabaseSeeder::class);

        $this->assertFalse(ProcessCatalog::exists());
        $this->assertFalse(BpmGroup::where('key', 'CQ')->exists());
    }
}
