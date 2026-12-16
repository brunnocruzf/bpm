<?php

namespace Tests\Feature;

use App\Models\DocCollection;
use App\Models\DocPage;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A Base de conhecimento é dado de tenant: docs:import roda em UM tenant por vez, sem tocar nos demais. */
class DocsImportTenantTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
        config(['bpm.attachments.disk' => 'attachments_local']);
        config(['bpm.tenancy.enabled' => 'true']);
        $this->a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => Tenant::STATUS_ACTIVE]);
        $this->b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => Tenant::STATUS_ACTIVE]);
    }

    public function test_importa_no_tenant_informado_e_nao_toca_nos_outros(): void
    {
        $this->artisan('docs:import', ['--tenant' => 'a'])->assertSuccessful();

        app(TenantContext::class)->runAs($this->a, function () {
            $this->assertGreaterThan(0, DocCollection::count());
            $this->assertGreaterThan(0, DocPage::count());
        });
        app(TenantContext::class)->runAs($this->b, function () {
            $this->assertSame(0, DocCollection::count());
            $this->assertSame(0, DocPage::count());
        });
    }

    public function test_exige_tenant_existente_e_ativo(): void
    {
        $this->artisan('docs:import')->assertFailed();
        $this->artisan('docs:import', ['--tenant' => 'inexistente'])->assertFailed();
        $this->b->update(['status' => Tenant::STATUS_SUSPENDED]);
        $this->artisan('docs:import', ['--tenant' => 'b'])->assertFailed();
    }

    public function test_reimportar_sem_mudanca_e_idempotente(): void
    {
        $this->artisan('docs:import', ['--tenant' => 'a'])->assertSuccessful();
        $contar = fn () => app(TenantContext::class)->runAs($this->a, fn () => DocPage::count());
        $antes = $contar();

        $this->artisan('docs:import', ['--tenant' => 'a'])->assertSuccessful();

        $this->assertSame($antes, $contar());
    }

    public function test_desligada_a_multiempresa_importa_sem_tenant(): void
    {
        config(['bpm.tenancy.enabled' => 'false']);

        $this->artisan('docs:import')->assertSuccessful();
        $this->assertGreaterThan(0, DocCollection::count());
    }
}
