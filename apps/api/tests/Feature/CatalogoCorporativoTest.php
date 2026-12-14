<?php

namespace Tests\Feature;

use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\Blueprints\CatalogoCorporativo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Catálogo de 15 fluxos reutilizáveis instalado em UM tenant (dinamize), sem tocar nos demais. */
class CatalogoCorporativoTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $dinamize;

    private Tenant $outro;

    protected function setUp(): void
    {
        parent::setUp();
        config(['bpm.tenancy.enabled' => 'true']);
        $this->dinamize = Tenant::create(['slug' => 'dinamize', 'name' => 'Dinamize', 'status' => Tenant::STATUS_ACTIVE]);
        $this->outro = Tenant::create(['slug' => 'outro', 'name' => 'Outro', 'status' => Tenant::STATUS_ACTIVE]);
        app(TenantContext::class)->runAs($this->dinamize, fn () => User::factory()->create(['username' => 'admin_dinamize', 'roles' => ['Bpm.Admin']]));
        FakeFlowable::install();
    }

    private function chaves(): array
    {
        return array_column(CatalogoCorporativo::specs(), 'key');
    }

    public function test_instala_os_15_fluxos_publicados_no_tenant_e_nao_toca_nos_outros(): void
    {
        $this->artisan('bpm:catalogo:instalar', ['--tenant' => 'dinamize'])->assertSuccessful();

        app(TenantContext::class)->runAs($this->dinamize, function () {
            $this->assertSame(15, ProcessCatalog::whereIn('key', $this->chaves())->count());
            $this->assertSame(count(CatalogoCorporativo::GROUPS), BpmGroup::whereIn('key', array_keys(CatalogoCorporativo::GROUPS))->count());
            foreach (ProcessCatalog::whereIn('key', $this->chaves())->get() as $catalog) {
                $version = $catalog->latestVersion();
                $this->assertSame(ProcessDefinitionVersion::STATUS_PUBLISHED, $version->status, "{$catalog->key} não foi publicado");
                $errors = array_filter(app(FlowValidator::class)->validate(FlowGraph::load($version)), fn ($p) => $p['severity'] === 'error');
                $this->assertSame([], array_values($errors), "{$catalog->key} tem erros de validação");
            }
        });
        app(TenantContext::class)->runAs($this->outro, function () {
            $this->assertSame(0, ProcessCatalog::count());
            $this->assertSame(0, BpmGroup::count());
        });
    }

    public function test_reinstalar_sem_mudanca_nao_cria_versao(): void
    {
        $this->artisan('bpm:catalogo:instalar', ['--tenant' => 'dinamize'])->assertSuccessful();
        $contar = fn () => app(TenantContext::class)->runAs($this->dinamize, fn () => ProcessDefinitionVersion::count());
        $antes = $contar();

        $this->artisan('bpm:catalogo:instalar', ['--tenant' => 'dinamize'])->assertSuccessful();

        $this->assertSame($antes, $contar());
    }

    public function test_dry_run_nao_grava_nada(): void
    {
        $this->artisan('bpm:catalogo:instalar', ['--tenant' => 'dinamize', '--dry-run' => true])->assertSuccessful();

        app(TenantContext::class)->runAs($this->dinamize, function () {
            $this->assertSame(0, ProcessCatalog::count());
            $this->assertSame(0, BpmGroup::count());
        });
    }

    public function test_exige_tenant_existente_e_ativo(): void
    {
        $this->artisan('bpm:catalogo:instalar')->assertFailed();
        $this->artisan('bpm:catalogo:instalar', ['--tenant' => 'inexistente'])->assertFailed();
        $this->outro->update(['status' => Tenant::STATUS_SUSPENDED]);
        $this->artisan('bpm:catalogo:instalar', ['--tenant' => 'outro'])->assertFailed();
    }

    public function test_sem_usuario_no_tenant_so_cria_grupos(): void
    {
        $semUsuario = Tenant::create(['slug' => 'vazio', 'name' => 'Vazio', 'status' => Tenant::STATUS_ACTIVE]);

        $this->artisan('bpm:catalogo:instalar', ['--tenant' => 'vazio'])->assertSuccessful();

        app(TenantContext::class)->runAs($semUsuario, function () {
            $this->assertSame(0, ProcessCatalog::count());
            $this->assertGreaterThan(0, BpmGroup::count());
        });
    }

    public function test_chaves_e_prefixos_sao_unicos_e_toda_raia_existe_como_grupo(): void
    {
        $specs = CatalogoCorporativo::specs();
        $this->assertSame(count($specs), count(array_unique($this->chaves())));
        $this->assertSame(count($specs), count(array_unique(array_column($specs, 'prefix'))));

        $lanes = [];
        foreach ($specs as $spec) {
            foreach ($spec['stages'] as $stage) {
                $lanes[$stage['lane']] = true;
            }
        }
        $this->assertSame([], array_values(array_diff(array_keys($lanes), array_keys(CatalogoCorporativo::GROUPS))));
    }
}
