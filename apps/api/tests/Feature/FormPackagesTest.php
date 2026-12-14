<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Forms\FieldCatalog;
use App\Forms\FormioBuilder as F;
use App\Forms\FormioSchemaSanitizer;
use App\Integrations\BpmOperations;
use App\Models\ProcessStageVersion as S;
use App\Packages\FormPackages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Finder\Finder;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** M05 (pacotes de formulário ativáveis) e M17 (AX como pacote opcional). */
class FormPackagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        FakeFlowable::install();
    }

    private function asOrganization(string $key): void
    {
        config(['bpm.organization.key' => $key]);
        Cache::flush();
    }

    private function flowWithAx(): void
    {
        B::create([
            'key' => 'usa_ax', 'name' => 'Usa AX', 'category' => 'Teste', 'prefix' => 'UAX',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [
                    F::text('tpr', 'TPR'),
                    F::lookup('cliente', 'Cliente', 'tpr', ['customerName' => 'nomeCliente']),
                    F::text('nomeCliente', 'Nome do cliente'),
                    F::datagrid('acoes', 'Plano de ação', [F::text('acao', 'Ação')]),
                ]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'fim']],
        ], $this->dev('designer'));
    }

    public function test_tmsa_and_demo_start_with_all_packages_and_lose_nothing(): void
    {
        foreach (['tmsa', 'demo'] as $org) {
            $this->asOrganization($org);
            $meta = $this->as('designer')->getJson('/api/v1/meta')->assertOk();
            $meta->assertJsonPath('formPackages', ['ax2012', 'action-plan']);
            $keys = array_column($meta->json('lookupSources'), 'key');
            $this->assertContains('tpr', $keys);
            $this->assertContains('purchaseOrder', $keys);
            $this->assertContains('ax.transferAndBlock', array_column($meta->json('serviceOperations'), 'key'));
        }
    }

    public function test_new_organization_sees_no_ax_package_anywhere(): void
    {
        $this->asOrganization('acme');
        $meta = $this->as('designer')->getJson('/api/v1/meta')->assertOk();
        $meta->assertJsonPath('formPackages', []);
        $keys = array_column($meta->json('lookupSources'), 'key');
        foreach (['tpr', 'item', 'purchaseOrder', 'supplier'] as $source) {
            $this->assertNotContains($source, $keys);
        }
        $this->assertNotContains('ax.transferAndBlock', array_column($meta->json('serviceOperations'), 'key'));
        // nem no catálogo de mapeamentos do administrador
        $operations = array_column($this->as('admin')->getJson('/api/v1/admin/integrations/bindings')->assertOk()->json('data'), 'operation');
        $this->assertNotContains('tpr.lookup', $operations);
        $this->assertNotContains('transferAndBlock', $operations);
        // mas a chave segue resolvendo: formulário e fluxo já publicados com ela não quebram
        $this->assertArrayHasKey('tpr', FieldCatalog::lookupSources());
        $this->assertNotNull(BpmOperations::find('transferAndBlock'));
    }

    public function test_settings_list_packages_with_usage_and_accept_the_active_list(): void
    {
        $this->flowWithAx();
        $show = $this->as('admin')->getJson('/api/v1/admin/settings/form-packages')->assertOk();
        $by = collect($show->json('value.packages'))->keyBy('key');
        $this->assertSame(['forms' => 1, 'flows' => 1], $by['ax2012']['usage']);
        $this->assertSame(['forms' => 1, 'flows' => 1], $by['action-plan']['usage']);
        $this->assertTrue($by['ax2012']['active']);
        $this->assertSame('Integração', $by['ax2012']['title']);

        $this->as('admin')->putJson('/api/v1/admin/settings/form-packages', ['active' => ['action-plan']])->assertOk()
            ->assertJsonPath('value.packages.0.active', false)->assertJsonPath('value.packages.1.active', true);
        $this->as('designer')->getJson('/api/v1/meta')->assertJsonPath('formPackages', ['action-plan']);
    }

    public function test_only_who_manages_settings_changes_packages_and_unknown_keys_are_refused(): void
    {
        $this->as('designer')->putJson('/api/v1/admin/settings/form-packages', ['active' => []])->assertForbidden();
        $this->as('admin')->putJson('/api/v1/admin/settings/form-packages', ['active' => ['inventado']])->assertStatus(422);
        $this->as('admin')->putJson('/api/v1/admin/settings/form-packages', ['active' => 'ax2012'])->assertStatus(422);
    }

    public function test_turning_a_package_off_keeps_existing_forms_valid_and_the_sanitized_output_identical(): void
    {
        $this->flowWithAx();
        $schema = ['components' => [
            F::text('tpr', 'TPR'),
            F::lookup('cliente', 'Cliente', 'tpr', ['customerName' => 'nomeCliente']),
            F::text('nomeCliente', 'Nome do cliente'),
        ]];
        $before = app(FormioSchemaSanitizer::class)->sanitize($schema);

        $this->as('admin')->putJson('/api/v1/admin/settings/form-packages', ['active' => []])->assertOk();
        $after = app(FormioSchemaSanitizer::class)->sanitize($schema);

        $this->assertSame($before, $after, 'o hash dos formulários publicados não pode mudar');
        $this->assertSame([], FormPackages::active());
        $this->assertSame(['ax2012', 'action-plan'], FormPackages::usedBy(['components' => [
            F::lookup('cliente', 'Cliente', 'tpr', []), F::datagrid('acoes', 'Plano', [F::text('acao', 'Ação')]),
        ]]));
    }

    public function test_nothing_outside_the_ax_package_depends_on_ax_classes(): void
    {
        $files = (new Finder)->files()->in(base_path('app'))->name('*.php')->notPath('Packages/Ax2012');
        $offenders = [];
        foreach ($files as $file) {
            if (preg_match('/Ax2012\\\\|AxGateway|MockAxTransport|AxTransport/', $file->getContents()) && $file->getFilename() !== 'IntegrationPackages.php') {
                $offenders[] = $file->getRelativePathname();
            }
        }
        $this->assertSame([], $offenders, 'tudo que é do AX mora em app/Packages/Ax2012 (M17)');
    }
}
