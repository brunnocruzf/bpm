<?php

namespace Tests\Integration;

use App\Engine\ProjectionSync;
use App\Flow\VersionService;
use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use Database\Seeders\Blueprints\For1264;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FOR-1264 contra um Flowable REST REAL: as alçadas por valor (R$ 4.999,99 e R$ 100.000,00), cada reprovação e o
 * resultado do pagamento são roteados pelo engine, e o gestor imediato recebe a tarefa de aprovação (ADR-0020).
 * Executar com: FLOWABLE_IT_URL=http://127.0.0.1:8090/flowable-rest FLOWABLE_IT_USER=... FLOWABLE_IT_PASSWORD=... php artisan test --testsuite=Integration
 */
#[Group('flowable')]
class For1264EndToEndTest extends TestCase
{
    use RefreshDatabase;

    private string $instanceId;

    protected function setUp(): void
    {
        parent::setUp();
        if (! getenv('FLOWABLE_IT_URL')) {
            $this->markTestSkipped('Defina FLOWABLE_IT_URL para rodar contra um Flowable REST real.');
        }
        config([
            'bpm.engine.base_url' => rtrim((string) getenv('FLOWABLE_IT_URL'), '/'),
            'bpm.engine.username' => getenv('FLOWABLE_IT_USER'),
            'bpm.engine.password' => getenv('FLOWABLE_IT_PASSWORD'),
        ]);
        $this->seedIdentity();
        For1264::install();
        $this->drainOutbox();
        $this->assertNotNull(ProcessCatalog::where('key', For1264::KEY)->sole()->publishedVersion->engine_definition_id, 'Deploy não confirmado');
        $person = fn (string $username, array $groups, ?User $manager = null) => User::create([
            'username' => $username, 'name' => Str::title($username), 'email' => "$username@bpm.btech.local", 'manager_user_id' => $manager?->id,
            'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'], 'groups' => $groups, 'is_active' => true, 'auth_source' => User::SOURCE_DEMO,
        ]);
        $chefe = $person('adto_chefe', []);
        $person('adto_solicitante', ['ADTO_SOLICITANTE'], $chefe);
        $person('adto_semgestor', ['ADTO_SOLICITANTE']);
        $person('adto_financeiro_gestor', ['ADTO_GESTOR_FINANCEIRO']);
        $person('adto_diretor', ['ADTO_DIRETORIA']);
        $person('adto_fiscal', ['ADTO_FINANCEIRO']);
        $person('adto_contingencia', ['ADTO_GESTOR']);
    }

    /** @return array<string,mixed> */
    private function opening(float|int $valor, string $comprovante = 'nao'): array
    {
        return [
            'codigoFornecedor' => 'F-1002',
            'nomeContato' => 'Contato',
            'telefoneContato' => '(11) 90000-0000',
            'emailContato' => 'contato@fornecedor.example',
            'numeroOc' => 'OC-1',
            'especificacaoCompra' => 'produto',
            'dataPagamento' => '2026-11-30',
            'valorAdiantamento' => $valor,
            'inicioCompensacao' => '2026-12-01',
            'fimCompensacao' => '2027-02-01',
            'percentualNfCompensar' => 100,
            'metodoPagamento' => 'deposito',
            'garantia' => 'dispensa_garantia',
            'justificativa' => 'Adiantamento de insumos.',
            'necessarioComprovante' => $comprovante,
        ];
    }

    private function open(float|int $valor, string $as = 'adto_solicitante', string $comprovante = 'nao'): void
    {
        $response = $this->as($as)->withHeader('Idempotency-Key', 'it-start-'.Str::random(10))
            ->postJson('/api/v1/process-instances', ['flowKey' => For1264::KEY, 'data' => $this->opening($valor, $comprovante)]);
        $this->assertSame(202, $response->status(), $response->getContent());
        $this->instanceId = $response->json('instance.id');
        $this->drainOutbox();
    }

    private function task(string $stageKey): TaskProjection
    {
        $task = TaskProjection::where('process_instance_id', $this->instanceId)->where('stage_key', $stageKey)
            ->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->latest('created_at')->first();
        $this->assertNotNull($task, "Tarefa $stageKey não está aberta. Abertas: ".TaskProjection::where('process_instance_id', $this->instanceId)->whereIn('status', TaskProjection::ACTIVE)->pluck('stage_key')->implode(', '));

        return $task;
    }

    private function complete(string $user, string $stageKey, array $data): void
    {
        $task = $this->task($stageKey);
        $response = $this->as($user)->withHeader('Idempotency-Key', 'it-'.Str::random(12))->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => $data, 'rowVersion' => $task->row_version]);
        $this->assertSame(202, $response->status(), "Falha ao concluir $stageKey: ".$response->getContent());
        $this->drainOutbox();
        $this->assertSame(TaskProjection::COMPLETED, $task->fresh()->status, "$stageKey não confirmada pelo engine");
    }

    private function assertEnded(string $end, string $result): void
    {
        $instance = ProcessInstance::find($this->instanceId);
        $this->assertSame($end, $instance->end_stage_key);
        $this->assertSame(ProcessInstance::COMPLETED, $instance->status);
        $this->assertSame($result, $instance->result);
    }

    private function assertNoTask(string $stageKey): void
    {
        $this->assertFalse(TaskProjection::where('process_instance_id', $this->instanceId)->where('stage_key', $stageKey)->exists(), "$stageKey não deveria existir");
    }

    private function approve(string $user, string $stageKey, string $decisionKey): void
    {
        $this->complete($user, $stageKey, [$decisionKey => 'aprovado']);
    }

    private function payAndFinish(): void
    {
        $this->complete('adto_fiscal', 'avaliacao_fiscal', ['retencaoTributaria' => 'nao']);
        $this->complete('adto_fiscal', 'registrar_pagamento', ['decisaoPagamento' => 'concluido']);
        $this->assertEnded('fim_concluido', 'concluido');
    }

    /** @return array<string,array{0:float|int,1:bool,2:bool}> valor, passa pelo Gestor Financeiro, passa pela Diretoria */
    public static function alcadas(): array
    {
        return [
            'R$ 4.999,99 vai direto à fiscal' => [4999.99, false, false],
            'R$ 5.000,00 passa pelo Gestor Financeiro' => [5000, true, false],
            'R$ 100.000,00 só passa pelo Gestor Financeiro' => [100000, true, false],
            'R$ 100.000,01 passa também pela Diretoria' => [100000.01, true, true],
            'R$ 250.000,00 passa também pela Diretoria' => [250000, true, true],
        ];
    }

    #[DataProvider('alcadas')]
    public function test_the_value_decides_which_approvals_are_needed(float|int $valor, bool $financeiro, bool $diretoria): void
    {
        $this->open($valor);
        $manager = $this->task('aprovar_gestor');
        $this->assertSame((string) User::where('username', 'adto_chefe')->value('id'), $manager->assignee_id);
        $this->approve('adto_chefe', 'aprovar_gestor', 'decisaoGestor');

        if ($financeiro) {
            $this->assertSame('ADTO_GESTOR_FINANCEIRO', $this->task('aprovar_financeiro')->candidate_group);
            $this->approve('adto_financeiro_gestor', 'aprovar_financeiro', 'decisaoFinanceiro');
        } else {
            $this->assertNoTask('aprovar_financeiro');
        }
        if ($diretoria) {
            $this->assertSame('ADTO_DIRETORIA', $this->task('aprovar_diretoria')->candidate_group);
            $this->approve('adto_diretor', 'aprovar_diretoria', 'decisaoDiretoria');
        } else {
            $this->assertNoTask('aprovar_diretoria');
        }
        $this->assertSame('ADTO_FINANCEIRO', $this->task('avaliacao_fiscal')->candidate_group);
        $this->payAndFinish();
    }

    public function test_the_manager_rejection_ends_as_rejected(): void
    {
        $this->open(1000);
        $this->complete('adto_chefe', 'aprovar_gestor', ['decisaoGestor' => 'reprovado', 'motivoReprovacaoGestor' => 'Sem previsão no orçamento']);
        $this->assertEnded('fim_reprovado', 'reprovado');
        $this->assertNoTask('avaliacao_fiscal');
    }

    public function test_the_financial_manager_rejection_ends_as_rejected(): void
    {
        $this->open(8000);
        $this->approve('adto_chefe', 'aprovar_gestor', 'decisaoGestor');
        $this->complete('adto_financeiro_gestor', 'aprovar_financeiro', ['decisaoFinanceiro' => 'reprovado', 'motivoReprovacaoFinanceiro' => 'Fornecedor sem garantia']);
        $this->assertEnded('fim_reprovado', 'reprovado');
        $this->assertNoTask('aprovar_diretoria');
    }

    public function test_the_board_rejection_ends_as_rejected(): void
    {
        $this->open(150000);
        $this->approve('adto_chefe', 'aprovar_gestor', 'decisaoGestor');
        $this->approve('adto_financeiro_gestor', 'aprovar_financeiro', 'decisaoFinanceiro');
        $this->complete('adto_diretor', 'aprovar_diretoria', ['decisaoDiretoria' => 'reprovado', 'motivoReprovacaoDiretoria' => 'Fora da alçada desta diretoria']);
        $this->assertEnded('fim_reprovado', 'reprovado');
        $this->assertNoTask('avaliacao_fiscal');
    }

    public function test_the_payment_rejection_ends_as_rejected(): void
    {
        $this->open(1000);
        $this->approve('adto_chefe', 'aprovar_gestor', 'decisaoGestor');
        $this->complete('adto_fiscal', 'avaliacao_fiscal', ['retencaoTributaria' => 'sim', 'valorLiquido' => 950.5]);
        $this->complete('adto_fiscal', 'registrar_pagamento', ['decisaoPagamento' => 'rejeitado', 'motivoRejeicaoPagamento' => 'Dados bancários divergentes']);
        $this->assertEnded('fim_reprovado', 'reprovado');
    }

    /** "Testar rascunho" (ADR-0025): o testador percorre o caminho de maior valor, com todas as aprovações, sem erro. */
    public function test_the_draft_test_runs_the_highest_value_path(): void
    {
        app(VersionService::class)->createDraft(ProcessCatalog::where('key', For1264::KEY)->sole(), $this->dev('designer'));
        $testId = $this->as('designer')->postJson('/api/v1/definitions/'.For1264::KEY.'/versions/2/tests')->assertCreated()->json('id');
        $status = fn () => $this->as('designer')->getJson("/api/v1/draft-tests/$testId")->assertOk();
        $wait = function (string $stageKey) use ($status): array {
            $deadline = time() + 60;
            do {
                $this->drainOutbox();
                if ($instance = ProcessInstance::where('is_test', true)->first()) {
                    app(ProjectionSync::class)->syncInstance($instance);
                }
                $res = $status();
                $task = collect($res->json('currentTasks') ?? [])->firstWhere('stageKey', $stageKey);
                if ($task) {
                    return $task;
                }
                sleep(2);
            } while (time() < $deadline);
            $this->fail("Timeout aguardando a etapa $stageKey. Status: ".$res->json('status').' '.json_encode($res->json('error')));
        };
        $deadline = time() + 60;
        while ($status()->json('status') !== 'ready' && time() < $deadline) {
            $this->drainOutbox();
            sleep(2);
        }
        $this->as('designer')->postJson("/api/v1/draft-tests/$testId/start", ['data' => $this->opening(150000)])->assertOk();

        foreach ([
            'aprovar_gestor' => ['decisaoGestor' => 'aprovado'],
            'aprovar_financeiro' => ['decisaoFinanceiro' => 'aprovado'],
            'aprovar_diretoria' => ['decisaoDiretoria' => 'aprovado'],
            'avaliacao_fiscal' => ['retencaoTributaria' => 'sim', 'valorLiquido' => 142000.5],
            'registrar_pagamento' => ['decisaoPagamento' => 'concluido'],
        ] as $stageKey => $data) {
            $task = $wait($stageKey);
            $res = $this->as('designer')->postJson("/api/v1/draft-tests/$testId/tasks/{$task['id']}/complete", ['data' => $data, 'rowVersion' => $task['rowVersion']]);
            $this->assertSame(200, $res->status(), "Falha ao concluir $stageKey: ".$res->getContent());
            $this->drainOutbox();
        }
        $deadline = time() + 60;
        do {
            $this->drainOutbox();
            if ($instance = ProcessInstance::where('is_test', true)->first()) {
                app(ProjectionSync::class)->syncInstance($instance);
            }
            $done = $status();
            sleep(1);
        } while ($done->json('status') !== 'completed' && time() < $deadline);
        $this->assertSame('completed', $done->json('status'));
        $this->assertSame('fim_concluido', $done->json('endStageKey'));
    }

    public function test_the_requester_without_a_manager_sends_the_approval_to_the_contingency_group(): void
    {
        $this->open(1000, 'adto_semgestor');
        $task = $this->task('aprovar_gestor');
        $this->assertNull($task->assignee_id);
        $this->assertSame('ADTO_GESTOR', $task->candidate_group);
        $this->approve('adto_contingencia', 'aprovar_gestor', 'decisaoGestor');
        $this->assertSame('ADTO_FINANCEIRO', $this->task('avaliacao_fiscal')->candidate_group);
    }
}
