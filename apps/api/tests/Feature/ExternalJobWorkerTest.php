<?php

namespace Tests\Feature;

use App\Engine\ExternalJobWorker;
use App\Integrations\OperationGateway;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\ProcessStageVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

class ExternalJobWorkerTest extends TestCase
{
    use RefreshDatabase;

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
    }

    public function test_integration_inputs_are_read_from_the_mapped_previous_form_fields(): void
    {
        $requester = $this->dev('cq');
        $catalog = ProcessCatalog::create([
            'key' => 'integration_input_map', 'name' => 'Mapeamento de integração', 'category' => 'Teste',
            'status' => 'published', 'instance_prefix' => 'MAP', 'created_by' => $requester->id,
        ]);
        $version = ProcessDefinitionVersion::create([
            'catalog_id' => $catalog->id, 'version' => 1, 'status' => 'published', 'settings' => [],
        ]);
        $stage = ProcessStageVersion::create([
            'definition_version_id' => $version->id,
            'stage_key' => 'integrar',
            'element_id' => 'integrar',
            'name' => 'Integração',
            'stage_type' => ProcessStageVersion::SERVICE_TASK,
            'position' => 1,
            'config' => [
                'operation' => 'ax.transferAndBlock',
                'inputMap' => ['numeroOcdev' => 'numeroSolicitacao', 'ordemCompra' => 'codigoOrdemCompra'],
            ],
        ]);
        $instance = ProcessInstance::create([
            'catalog_id' => $catalog->id,
            'definition_version_id' => $version->id,
            'number' => 'MAP-000001/26',
            'sequence_year' => 2026,
            'sequence_value' => 1,
            'engine_process_instance_id' => 'engine-map-instance',
            'requester_id' => $requester->id,
            'requester_name' => $requester->name,
            'requester_area' => $requester->area,
            'status' => ProcessInstance::RUNNING,
            'data' => [
                'numeroSolicitacao' => 'SOL-2026-10',
                'codigoItem' => 'ITEM-42',
                'codigoOrdemCompra' => 'OC-809',
            ],
            'started_at' => now(),
            'is_test' => false,
        ]);
        $this->engine->createExternalJob('engine-map-instance', $stage->element_id, 'tmsa-integration');

        $gateway = Mockery::mock(OperationGateway::class);
        $gateway->shouldReceive('execute')
            ->once()
            ->with('transferAndBlock', [
                'numeroOcdev' => 'SOL-2026-10',
                'codigoItem' => 'ITEM-42',
                'ordemCompra' => 'OC-809',
            ], Mockery::type('string'), $instance->id)
            ->andReturn(['numeroDiarioTransferencia' => 'DI-501', 'ocdevMarcadaNaOc' => true, 'itemBloqueado' => true]);
        $this->app->instance(OperationGateway::class, $gateway);

        $this->assertSame(1, app(ExternalJobWorker::class)->run());
        $this->assertSame('DI-501', $instance->fresh()->data['numeroDiarioTransferencia']);
    }
}
