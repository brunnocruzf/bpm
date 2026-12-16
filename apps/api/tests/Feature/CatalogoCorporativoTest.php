<?php

namespace Tests\Feature;

use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use Database\Seeders\Blueprints\CatalogoCorporativo;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

class CatalogoCorporativoTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(string $org = 'dinamize'): void
    {
        config(['bpm.organization.key' => $org]);
        $this->seedIdentity();
        FakeFlowable::install();
    }

    public function test_instala_os_15_fluxos_publicados_sem_erros_de_validacao(): void
    {
        $this->prepare();

        $installed = CatalogoCorporativo::install();
        $this->drainOutbox();

        $this->assertCount(15, $installed);
        $this->assertSame(15, ProcessCatalog::whereIn('key', array_column(CatalogoCorporativo::specs(), 'key'))->count());
        foreach (ProcessCatalog::whereIn('key', array_column(CatalogoCorporativo::specs(), 'key'))->get() as $catalog) {
            $version = $catalog->latestVersion();
            $this->assertSame(ProcessDefinitionVersion::STATUS_PUBLISHED, $version->status, "{$catalog->key} não foi publicado");
            $errors = array_filter(app(FlowValidator::class)->validate(FlowGraph::load($version)), fn ($p) => $p['severity'] === 'error');
            $this->assertSame([], array_values($errors), "{$catalog->key} tem erros de validação");
        }
    }

    public function test_prefixos_e_chaves_sao_unicos_e_toda_raia_existe_como_grupo(): void
    {
        $specs = CatalogoCorporativo::specs();
        $this->assertSame(count($specs), count(array_unique(array_column($specs, 'key'))));
        $this->assertSame(count($specs), count(array_unique(array_column($specs, 'prefix'))));

        $lanes = [];
        foreach ($specs as $spec) {
            foreach ($spec['stages'] as $stage) {
                $lanes[$stage['lane']] = true;
            }
        }
        $this->assertSame([], array_values(array_diff(array_keys($lanes), array_keys(CatalogoCorporativo::GROUPS))));
    }

    public function test_instalacao_e_idempotente_e_cria_grupos(): void
    {
        $this->prepare();

        CatalogoCorporativo::install();
        $this->drainOutbox();
        $versions = ProcessDefinitionVersion::count();
        CatalogoCorporativo::install();

        $this->assertSame($versions, ProcessDefinitionVersion::count(), 'reinstalar sem mudança não cria versão');
        $this->assertSame(count(CatalogoCorporativo::GROUPS), BpmGroup::whereIn('key', array_keys(CatalogoCorporativo::GROUPS))->count());
    }

    public function test_seeder_instala_so_na_organizacao_dinamize(): void
    {
        $this->prepare('ims');
        $this->seed(DatabaseSeeder::class);
        $this->assertFalse(ProcessCatalog::where('key', 'cat_solicitacao_ferias')->exists());
        $this->assertFalse(CatalogoCorporativo::enabled());

        config(['bpm.organization.key' => 'dinamize']);
        $this->assertTrue(CatalogoCorporativo::enabled());
        $this->seed(DatabaseSeeder::class);
        $this->assertTrue(ProcessCatalog::where('key', 'cat_solicitacao_ferias')->exists());
    }

    public function test_comando_recusa_outra_organizacao_sem_force(): void
    {
        $this->prepare('tmsa');

        $this->artisan('bpm:catalogo:instalar')->assertFailed();
        $this->assertFalse(ProcessCatalog::where('key', 'cat_solicitacao_ferias')->exists());
    }
}
