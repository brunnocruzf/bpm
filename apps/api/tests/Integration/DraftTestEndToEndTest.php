<?php

namespace Tests\Integration;

use App\Engine\ProjectionSync;
use App\Flow\FlowBlueprint;
use App\Flow\PublishService;
use App\Flow\VersionService;
use App\Models\NotificationMessage;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\SupplierAction;
use Database\Seeders\Blueprints\Po159;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Aceite do "Testar rascunho" contra um Flowable REST REAL: o PO 159 em rascunho roda de ponta a ponta, com o
 * testador concluindo todas as etapas, integração AX simulada (falha e resposta), espera avançada e e-mails só
 * ao testador, sem tocar a versão publicada.
 * Executar com: FLOWABLE_IT_URL=... FLOWABLE_IT_USER=... FLOWABLE_IT_PASSWORD=... php artisan test --testsuite=Integration
 */
#[Group('flowable')]
class DraftTestEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private string $flowKey;

    private string $testId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
        if (! getenv('FLOWABLE_IT_URL')) {
            $this->markTestSkipped('Defina FLOWABLE_IT_URL para rodar contra um Flowable REST real.');
        }
        config([
            'bpm.engine.base_url' => rtrim((string) getenv('FLOWABLE_IT_URL'), '/'),
            'bpm.engine.username' => getenv('FLOWABLE_IT_USER'),
            'bpm.engine.password' => getenv('FLOWABLE_IT_PASSWORD'),
        ]);
        $this->seedIdentity();
        $spec = Po159::spec();
        $spec['key'] = 'irr_dt_'.Str::lower(Str::random(6));
        $catalog = FlowBlueprint::create($spec, $this->dev('designer'));
        app(PublishService::class)->publish($catalog->latestVersion(), $this->dev('publisher'));
        $this->drainOutbox();
        $this->assertNotNull($catalog->fresh()->publishedVersion->engine_definition_id, 'Deploy da publicada não confirmado');
        app(VersionService::class)->createDraft($catalog->fresh(), $this->dev('designer'));
        $this->flowKey = $catalog->key;
    }

    public function test_po159_draft_runs_end_to_end_isolated_with_simulated_ax_and_advanced_timer(): void
    {
        $published = ProcessCatalog::where('key', $this->flowKey)->first()->publishedVersion;
        $before = [$published->engine_definition_id, $published->engine_deployment_id, $published->hash];

        $this->testId = $this->as('designer')->postJson("/api/v1/definitions/{$this->flowKey}/versions/2/tests")->assertCreated()->json('id');
        $this->waitStatus(['ready'], 60);

        $this->as('designer')->postJson("/api/v1/draft-tests/{$this->testId}/start", ['data' => [
            'nCan' => 'CAN-123', 'nf' => 4521, 'tpr' => 'TPR-778', 'codigoItem' => 'ITEM-1001', 'ordemCompra' => 'OC-55',
        ]])->assertOk()->assertJsonPath('displayNumber', 'T-0001');
        $this->waitStatus(['running'], 30);

        // o designer não é de nenhum desses grupos: conclui todas como testador
        $this->step('a05_analise_previa', ['tipoItem' => '03', 'urgente' => 'sim', 'dataPrazo' => '2026-10-30T00:00:00-03:00', 'justificativaUrgencia' => 'Linha parada']);
        $this->step('a09_comite_urgencia', ['avaliacaoUrgencia' => 'Urgência confirmada']);
        $fornecedor = ProcessInstance::where('is_test', true)->first()->data['fornecedorCodigo'] ?? 'F-1001';
        $this->step('a11_gerar_racf', ['fornecedorCodigo' => $fornecedor, 'prazoResposta' => '2026-11-10T00:00:00-03:00', 'decisaoImediata' => 'liberado_condicional',
            'reincidente' => 'nao', 'descricaoProblema' => 'Dureza fora da especificação', 'responsavelLiberacao' => 'Clara — Comitê']);
        $this->step('a24_analise_fornecedor', ['procede' => 'sim']);

        // trilha A: plano de ação executado pelas rotas normais de tarefa (o testador pode agir na sua solicitação de teste)
        $this->step('a30_analise_racf', ['causaRaiz' => 'Tratamento térmico', 'acoes' => [['acao' => 'Recalibrar forno', 'responsavel' => 'Eng. Processo', 'prazo' => '2026-11-01T00:00:00-03:00']]]);
        $this->step('a31_valida_racf', ['validaAnalise' => 'sim']);
        $exec = $this->taskId('a301_executa_plano');
        $evidence = $this->as('designer')->post('/api/v1/attachments', ['taskId' => $exec, 'file' => $this->pdf('evidencia.pdf')], ['Accept' => 'application/json'])->assertCreated();
        $instanceId = (string) ProcessInstance::where('is_test', true)->value('id');
        foreach (SupplierAction::where('process_instance_id', $instanceId)->where('status', SupplierAction::PENDING)->get() as $action) {
            $this->as('designer')->postJson("/api/v1/tasks/{$exec}/actions/{$action->id}/complete", ['notes' => 'Executado', 'attachmentIds' => [$evidence->json('id')]])->assertOk();
        }
        $this->step('a301_executa_plano', ['necessitaPreventiva' => 'nao', 'justificativaSemPreventiva' => 'Ação corretiva elimina a causa']);
        $this->step('a302_eficacia', ['planoEficaz' => 'sim']);

        // trilha B: devolução → integração AX simulada (falha e depois resposta) → separação → FOB com espera avançada
        $this->step('a33_garantia_devolucao', ['tratativa' => 'devolucao']);
        $pdf = $this->as('designer')->post('/api/v1/attachments', ['taskId' => $this->taskId('a45_sup_ocdev'), 'fieldKey' => 'pdfOcdev', 'file' => $this->pdf('ocdev.pdf')], ['Accept' => 'application/json'])->assertCreated();
        $this->step('a45_sup_ocdev', ['numeroOcdev' => 'OCD-9', 'pdfOcdev' => [$pdf->json('file')], 'necessitaNfEspelho' => 'nao']);

        $paused = $this->waitStatus(['paused_ax'], 60);
        $job = $paused->json('pendingIntegrations.0.jobId');
        $this->assertSame('OCD-9', collect($paused->json('pendingIntegrations.0.input'))->firstWhere('key', 'numeroOcdev')['value']);
        $this->as('designer')->postJson("/api/v1/draft-tests/{$this->testId}/ax/{$job}/fail", ['type' => 'ax_error'])->assertOk()->assertJsonPath('status', 'paused_ax');
        $this->as('designer')->postJson("/api/v1/draft-tests/{$this->testId}/ax/{$job}/resolve", ['outputs' => ['numeroDiarioTransferencia' => 'DT-TESTE']])->assertOk();
        $this->waitTask('a40_separacao', 60);
        $this->assertSame('DT-TESTE', ProcessInstance::find($instanceId)->data['numeroDiarioTransferencia']);
        $this->step('a40_separacao', ['confirmacaoSeparacao' => true]);
        $this->step('a41_frete', ['tipoFrete' => 'fob', 'dataColetaFob' => now()->addDays(2)->toIso8601String(), 'solicitaEmissaoNf' => true]);

        $this->waitStatus(['waiting_timer'], 60);
        $this->as('designer')->postJson("/api/v1/draft-tests/{$this->testId}/advance-timer")->assertOk();
        $this->waitTask('a44_faturamento', 60);
        $this->step('a44_faturamento', ['numeroNfFaturamento' => 'NF-7788']);

        $done = $this->waitStatus(['completed'], 60);
        $this->assertSame('end_ok', $done->json('endStageKey'));
        $kinds = array_column($done->json('timeline'), 'kind');
        foreach (['ax_failed', 'ax_resolved', 'timer_advanced', 'task_completed'] as $kind) {
            $this->assertContains($kind, $kinds);
        }

        // e-mails só ao testador
        $this->assertSame(0, NotificationMessage::where('process_instance_id', $instanceId)->where(fn ($q) => $q->whereNull('recipient_address')->orWhere('recipient_address', '!=', 'designer@bpm.btech.local'))->whereNotIn('state', [NotificationMessage::SKIPPED])->count());

        // nada de teste nas telas reais; a publicada intacta
        foreach (['cq', 'gef', 'fornecedor', 'sup', 'qualidade', 'expedicao', 'faturamento'] as $worker) {
            $this->assertEmpty($this->as($worker)->getJson('/api/v1/tasks?scope=group')->json('data'), "/tasks de $worker");
        }
        $this->assertEmpty($this->as('admin')->getJson('/api/v1/process-instances')->json('data'));
        $this->assertSame(0, collect($this->as('admin')->getJson('/api/v1/catalog/processes')->json('data'))->firstWhere('key', $this->flowKey)['instances']);
        $published = $published->fresh();
        $this->assertSame($before, [$published->engine_definition_id, $published->engine_deployment_id, $published->hash]);
        $this->assertSame(0, ProcessInstance::where('definition_version_id', $published->id)->count());
    }

    /** Conclui a etapa aberta como testador e espera o motor confirmar. */
    private function step(string $stageKey, array $data): void
    {
        $task = $this->task($stageKey);
        $res = $this->as('designer')->postJson("/api/v1/draft-tests/{$this->testId}/tasks/{$task['id']}/complete", ['data' => $data, 'rowVersion' => $task['rowVersion']]);
        $this->assertSame(200, $res->status(), "Falha ao concluir $stageKey: ".$res->getContent());
        $this->drainOutbox();
    }

    /** @return array<string,mixed> */
    private function task(string $stageKey): array
    {
        $this->waitTask($stageKey, 60);
        $current = $this->as('designer')->getJson("/api/v1/draft-tests/{$this->testId}")->json('currentTasks');

        return collect($current)->firstWhere('stageKey', $stageKey);
    }

    private function taskId(string $stageKey): string
    {
        return (string) $this->task($stageKey)['id'];
    }

    private function waitTask(string $stageKey, int $seconds): void
    {
        $deadline = time() + $seconds;
        do {
            $this->sync();
            $current = $this->as('designer')->getJson("/api/v1/draft-tests/{$this->testId}")->json('currentTasks') ?? [];
            if (collect($current)->contains('stageKey', $stageKey)) {
                return;
            }
            sleep(2);
        } while (time() < $deadline);
        $this->fail("Timeout aguardando a etapa $stageKey. Abertas: ".implode(', ', array_column($current, 'stageKey')));
    }

    /** @param list<string> $statuses */
    private function waitStatus(array $statuses, int $seconds): TestResponse
    {
        $deadline = time() + $seconds;
        do {
            $this->drainOutbox();
            $this->sync();
            $res = $this->as('designer')->getJson("/api/v1/draft-tests/{$this->testId}")->assertOk();
            if (in_array($res->json('status'), $statuses, true)) {
                return $res;
            }
            sleep(2);
        } while (time() < $deadline);
        $this->fail('Timeout aguardando '.implode('|', $statuses).'; status atual: '.$res->json('status').' '.json_encode($res->json('error')));
    }

    private function sync(): void
    {
        if ($instance = ProcessInstance::where('is_test', true)->first()) {
            app(ProjectionSync::class)->syncInstance($instance);
        }
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
    }
}
