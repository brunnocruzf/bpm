<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Models\AuditEvent;
use App\Models\BpmGroup;
use App\Models\EngineCommand;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use Database\Seeders\Blueprints\For1264;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

class For1264FlowTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_11_16_000200_install_for1264_adiantamento_fornecedores.php';

    private FakeFlowable $engine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
    }

    private function migrate(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    private function install(): ProcessCatalog
    {
        $this->seedIdentity();
        $this->engine = FakeFlowable::install();
        $this->migrate();
        $this->drainOutbox();

        return ProcessCatalog::where('key', For1264::KEY)->sole();
    }

    private function person(string $username, array $groups, ?User $manager = null): User
    {
        return User::factory()->create([
            'username' => $username, 'name' => Str::title($username), 'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'],
            'groups' => $groups, 'manager_user_id' => $manager?->id,
        ]);
    }

    /** Pessoas do fluxo: o solicitante tem o gestor imediato; cada alçada tem alguém no grupo. */
    private function cast(bool $withManager = true): void
    {
        $gestor = $this->person('adto_gestor', []);
        $this->person('adto_solicitante', ['ADTO_SOLICITANTE'], $withManager ? $gestor : null);
        $this->person('adto_gestor_fin', ['ADTO_GESTOR_FINANCEIRO']);
        $this->person('adto_diretor', ['ADTO_DIRETORIA']);
        $this->person('adto_fiscal', ['ADTO_FINANCEIRO']);
        $this->person('adto_contingencia', ['ADTO_GESTOR']);
    }

    private function pdf(string $as): array
    {
        $up = $this->as($as)->post('/api/v1/attachments', [
            'file' => UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\n%%EOF\n"),
        ], ['Accept' => 'application/json'])->assertCreated();

        return $up->json('file');
    }

    /** @return array<string,mixed> dados válidos de abertura (depósito, serviço dispensado de garantia) */
    private function requestData(array $overrides = []): array
    {
        return $overrides + [
            'codigoFornecedor' => 'F-1001',
            'nomeContato' => 'Maria Contato',
            'telefoneContato' => '(11) 90000-0000',
            'emailContato' => 'maria@fornecedor.example',
            'numeroOc' => 'OC-2026-77',
            'especificacaoCompra' => 'produto',
            'dataPagamento' => '2026-11-30',
            'valorAdiantamento' => 3500.00,
            'inicioCompensacao' => '2026-12-01',
            'fimCompensacao' => '2027-02-01',
            'percentualNfCompensar' => 50,
            'metodoPagamento' => 'deposito',
            'garantia' => 'dispensa_garantia',
            'justificativa' => 'Adiantamento para a compra de insumos.',
            'necessarioComprovante' => 'nao',
        ];
    }

    private function start(array $data, string $as = 'adto_solicitante')
    {
        return $this->as($as)->withHeader('Idempotency-Key', 'for1264-'.Str::random(12))
            ->postJson('/api/v1/process-instances', ['flowKey' => For1264::KEY, 'data' => $data]);
    }

    private function task(string $stageKey): TaskProjection
    {
        return TaskProjection::where('stage_key', $stageKey)->whereIn('status', TaskProjection::ACTIVE)->latest('created_at')->firstOrFail();
    }

    private function complete(string $as, string $stageKey, array $data, ?string $next = null)
    {
        $task = $this->task($stageKey);
        $this->engine->nextTasksOnComplete = $next === null ? [] : [$next];
        $response = $this->as($as)->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => $data]);
        $this->drainOutbox();

        return $response;
    }

    private function open(array $data = [], string $first = 'aprovar_gestor'): void
    {
        $this->engine->nextTasksOnStart = ['solicitar'];
        $this->engine->nextTasksOnComplete = [$first];
        $this->start($this->requestData($data))->assertStatus(202);
        $this->drainOutbox();
    }

    public function test_migration_skips_empty_install_and_installs_the_blueprint_idempotently(): void
    {
        $this->migrate();
        $this->assertFalse(ProcessCatalog::where('key', For1264::KEY)->exists());
        $this->assertFalse(BpmGroup::where('key', 'ADTO_GESTOR')->exists());

        $catalog = $this->install();
        $this->migrate();
        For1264::install();

        $this->assertSame('FOR-1264 - Adiantamento de fornecedores', $catalog->name);
        $this->assertSame(For1264::PREFIX, $catalog->instance_prefix);
        $this->assertSame(For1264::CATEGORY, $catalog->category);
        $this->assertSame(1, $catalog->versions()->count(), 'rodar a migration de novo não cria versão');
        $version = $catalog->latestVersion();
        $this->assertSame(ProcessDefinitionVersion::STATUS_PUBLISHED, $version->status);
        $this->assertSame(EngineCommand::CONFIRMED, EngineCommand::where('definition_version_id', $version->id)
            ->where('command', EngineCommand::DEPLOY)->sole()->state);
        foreach (array_keys(For1264::GROUPS) as $group) {
            $this->assertTrue(BpmGroup::where('key', $group)->exists(), $group);
            $this->assertSame(0, User::whereJsonContains('groups', $group)->count(), "$group nasce sem membros");
        }
        $problems = app(FlowValidator::class)->validate(FlowGraph::load($version));
        $this->assertFalse(FlowValidator::hasErrors($problems), json_encode($problems, JSON_UNESCAPED_UNICODE));

        $xml = (string) $version->bpmn_xml;
        foreach (['ADTO_GESTOR', 'ADTO_GESTOR_FINANCEIRO', 'ADTO_DIRETORIA', 'ADTO_FINANCEIRO'] as $group) {
            $this->assertStringContainsString("flowable:candidateGroups=\"$group\"", $xml, $group);
        }
        $this->assertStringContainsString('greaterThan(valorAdiantamento, 4999.99)', $xml);
        $this->assertStringContainsString('greaterThan(valorAdiantamento, 100000)', $xml);
        $this->assertStringNotContainsString('<timeDuration>', $xml, 'o portal não tinha prazo por etapa');
        $this->assertStringNotContainsString('<serviceTask', $xml, 'sem integração de escrita no AX');
    }

    public function test_the_installed_flow_does_not_differ_from_the_blueprint(): void
    {
        $catalog = $this->install();

        $this->assertFalse(FlowBlueprint::differs($catalog, For1264::spec()));
    }

    public function test_the_opening_form_validates_the_ticket_rules(): void
    {
        $this->install();
        $this->cast();

        $this->start($this->requestData(['codigoFornecedor' => 'NAOEXISTE-1']))->assertStatus(422)->assertJsonValidationErrors(['codigoFornecedor'], 'errors');
        $this->start($this->requestData(['emailContato' => 'sem-arroba']))->assertStatus(422)->assertJsonValidationErrors(['emailContato'], 'errors');
        $this->start($this->requestData(['valorAdiantamento' => 0]))->assertStatus(422)->assertJsonValidationErrors(['valorAdiantamento'], 'errors');
        $this->start($this->requestData(['percentualNfCompensar' => 0]))->assertStatus(422)->assertJsonValidationErrors(['percentualNfCompensar'], 'errors');
        $this->start($this->requestData(['percentualNfCompensar' => 101]))->assertStatus(422)->assertJsonValidationErrors(['percentualNfCompensar'], 'errors');
        $this->assertSame([], $this->engine->instances, 'nada foi aberto no engine');
    }

    public function test_conditional_fields_are_required_only_when_they_apply(): void
    {
        $this->install();
        $this->cast();

        // tipo de serviço: só quando a compra é de serviço
        $this->start($this->requestData(['especificacaoCompra' => 'servico']))->assertStatus(422)->assertJsonValidationErrors(['codigoTipoServico'], 'errors');
        // boleto: só quando o método é boleto
        $this->start($this->requestData(['metodoPagamento' => 'boleto']))->assertStatus(422)->assertJsonValidationErrors(['boleto'], 'errors');
        // documento da garantia: qualquer garantia que não seja a dispensa
        foreach (['carta_fianca', 'seguro_garantia', 'nota_promissoria'] as $garantia) {
            $this->start($this->requestData(['garantia' => $garantia]))->assertStatus(422)->assertJsonValidationErrors(['documentoGarantia'], 'errors');
        }

        $this->engine->nextTasksOnStart = ['solicitar'];
        $this->engine->nextTasksOnComplete = ['aprovar_gestor'];
        // dispensa de garantia, depósito e produto não pedem nenhum deles
        $this->start($this->requestData())->assertStatus(202);
        $this->start($this->requestData([
            'especificacaoCompra' => 'servico', 'codigoTipoServico' => 'SV-10',
            'metodoPagamento' => 'boleto', 'boleto' => [$this->pdf('adto_solicitante')],
            'garantia' => 'carta_fianca', 'documentoGarantia' => [$this->pdf('adto_solicitante')],
        ]))->assertStatus(202);
    }

    public function test_the_supplier_and_the_purchase_order_are_consulted_in_the_ax_and_cannot_be_forged(): void
    {
        $catalog = $this->install();
        $this->cast();
        $this->open(['nomeFornecedor' => 'Forjado', 'cnpjFornecedor' => '1', 'fornecedorOc' => 'Forjado']);

        $data = ProcessInstance::where('catalog_id', $catalog->id)->sole()->data;
        $this->assertSame('Fornecedor Alfa (fictício)', $data['nomeFornecedor']);
        $this->assertSame('00.000.000/0001-01', $data['cnpjFornecedor']);
        $this->assertNotSame('Forjado', $data['fornecedorOc']);
        $this->assertStringStartsWith('ADF-', ProcessInstance::sole()->number);
        $this->assertSame('Adto_Solicitante', $data['criadoPor']);
        $this->assertArrayNotHasKey('aprovador', $data);
    }

    public function test_the_immediate_manager_approves_and_the_requester_never_gets_their_own_approval(): void
    {
        $this->install();
        $this->cast();
        $this->open();

        $task = $this->task('aprovar_gestor');
        $this->assertSame(User::where('username', 'adto_gestor')->value('id'), $task->assignee_id);
        $this->assertNull($task->candidate_group);
        $this->complete('adto_solicitante', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'avaliacao_fiscal')->assertForbidden();
    }

    public function test_a_requester_without_manager_falls_back_to_the_contingency_group(): void
    {
        $this->install();
        $this->cast(withManager: false);
        $this->open();

        $task = $this->task('aprovar_gestor');
        $this->assertNull($task->assignee_id);
        $this->assertSame('ADTO_GESTOR', $task->candidate_group);
    }

    public function test_a_requester_who_is_their_own_manager_is_not_assigned_the_approval(): void
    {
        $this->install();
        $this->cast(withManager: false);
        $self = User::where('username', 'adto_solicitante')->sole();
        $self->update(['manager_user_id' => $self->id]);
        $this->open();

        $task = $this->task('aprovar_gestor');
        $this->assertNull($task->assignee_id);
        $this->assertSame('ADTO_GESTOR', $task->candidate_group);
    }

    public function test_every_approval_requires_the_decision_and_the_rejection_reason(): void
    {
        $this->install();
        $this->cast();
        $this->open();

        $this->complete('adto_gestor', 'aprovar_gestor', [])->assertStatus(422)->assertJsonValidationErrors(['decisaoGestor'], 'errors');
        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'reprovado'])->assertStatus(422)->assertJsonValidationErrors(['motivoReprovacaoGestor'], 'errors');
        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado', 'parecerGestor' => 'De acordo.'], 'aprovar_financeiro')->assertStatus(202);

        $this->complete('adto_gestor_fin', 'aprovar_financeiro', ['decisaoFinanceiro' => 'reprovado'])->assertStatus(422)->assertJsonValidationErrors(['motivoReprovacaoFinanceiro'], 'errors');
        $this->complete('adto_gestor_fin', 'aprovar_financeiro', ['decisaoFinanceiro' => 'aprovado'], 'aprovar_diretoria')->assertStatus(202);

        $this->complete('adto_diretor', 'aprovar_diretoria', ['decisaoDiretoria' => 'reprovado'])->assertStatus(422)->assertJsonValidationErrors(['motivoReprovacaoDiretoria'], 'errors');
        $this->complete('adto_diretor', 'aprovar_diretoria', ['decisaoDiretoria' => 'aprovado'], 'avaliacao_fiscal')->assertStatus(202);
        $this->assertSame('ADTO_FINANCEIRO', $this->task('avaliacao_fiscal')->candidate_group);
    }

    public function test_the_approver_sees_the_attachments_of_the_opening_as_read_only(): void
    {
        $this->install();
        $this->cast();
        $this->engine->nextTasksOnStart = ['solicitar'];
        $this->engine->nextTasksOnComplete = ['aprovar_gestor'];
        $this->start($this->requestData([
            'metodoPagamento' => 'boleto', 'boleto' => [$this->pdf('adto_solicitante')],
            'garantia' => 'seguro_garantia', 'documentoGarantia' => [$this->pdf('adto_solicitante')],
        ]))->assertStatus(202);
        $this->drainOutbox();

        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'avaliacao_fiscal')->assertStatus(202);
        $instance = ProcessInstance::sole();
        $this->assertCount(1, $instance->data['boleto']);
        $this->assertCount(1, $instance->data['documentoGarantia']);
    }

    public function test_the_net_value_is_required_only_with_tax_withholding(): void
    {
        $this->install();
        $this->cast();
        $this->open();
        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'avaliacao_fiscal')->assertStatus(202);

        $this->complete('adto_fiscal', 'avaliacao_fiscal', [])->assertStatus(422)->assertJsonValidationErrors(['retencaoTributaria'], 'errors');
        $this->complete('adto_fiscal', 'avaliacao_fiscal', ['retencaoTributaria' => 'sim'])->assertStatus(422)->assertJsonValidationErrors(['valorLiquido'], 'errors');
        $this->complete('adto_fiscal', 'avaliacao_fiscal', ['retencaoTributaria' => 'sim', 'valorLiquido' => 3300.5, 'detalhamentoFiscal' => 'IRRF 5,7%.'], 'registrar_pagamento')->assertStatus(202);
        $this->assertSame(3300.5, (float) ProcessInstance::sole()->data['valorLiquido']);
    }

    public function test_without_withholding_the_net_value_is_not_asked(): void
    {
        $this->install();
        $this->cast();
        $this->open();
        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'avaliacao_fiscal')->assertStatus(202);

        $this->complete('adto_fiscal', 'avaliacao_fiscal', ['retencaoTributaria' => 'nao'], 'registrar_pagamento')->assertStatus(202);
        $this->assertNull(ProcessInstance::sole()->data['valorLiquido'] ?? null);
    }

    public function test_the_payment_proof_is_required_only_when_the_requester_asked_for_it(): void
    {
        $this->install();
        $this->cast();
        $this->open(['necessarioComprovante' => 'sim']);
        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'avaliacao_fiscal')->assertStatus(202);
        $this->complete('adto_fiscal', 'avaliacao_fiscal', ['retencaoTributaria' => 'nao'], 'registrar_pagamento')->assertStatus(202);

        $this->complete('adto_fiscal', 'registrar_pagamento', ['decisaoPagamento' => 'concluido'])->assertStatus(422)->assertJsonValidationErrors(['comprovantePagamento'], 'errors');
        $this->complete('adto_fiscal', 'registrar_pagamento', ['decisaoPagamento' => 'rejeitado'])->assertStatus(422)->assertJsonValidationErrors(['comprovantePagamento', 'motivoRejeicaoPagamento'], 'errors');
        $this->complete('adto_fiscal', 'registrar_pagamento', ['decisaoPagamento' => 'concluido', 'comprovantePagamento' => [$this->pdf('adto_fiscal')]])->assertStatus(202);
    }

    public function test_the_payment_proof_is_not_asked_when_the_requester_did_not_ask_for_it(): void
    {
        $this->install();
        $this->cast();
        $this->open(['necessarioComprovante' => 'nao']);
        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'avaliacao_fiscal')->assertStatus(202);
        $this->complete('adto_fiscal', 'avaliacao_fiscal', ['retencaoTributaria' => 'nao'], 'registrar_pagamento')->assertStatus(202);

        $this->complete('adto_fiscal', 'registrar_pagamento', ['decisaoPagamento' => 'rejeitado'])->assertStatus(422)->assertJsonValidationErrors(['motivoRejeicaoPagamento'], 'errors');
        $this->complete('adto_fiscal', 'registrar_pagamento', ['decisaoPagamento' => 'concluido'])->assertStatus(202);
    }

    public function test_the_requester_cancels_until_the_first_approval_is_done(): void
    {
        $this->install();
        $this->cast();
        $this->open();
        $instance = ProcessInstance::sole();

        $info = $this->as('adto_solicitante')->getJson("/api/v1/process-instances/{$instance->id}")->assertOk();
        $this->assertTrue($info->json('cancel.allowed'));

        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'aprovar_financeiro')->assertStatus(202);
        $info = $this->as('adto_solicitante')->getJson("/api/v1/process-instances/{$instance->id}")->assertOk();
        $this->assertFalse($info->json('cancel.allowed'));
        $this->assertSame('stage_completed', $info->json('cancel.blockedReason'));
    }

    /** Leva a solicitação (valor alto) até a aprovação do Gestor Financeiro; o solicitante é membro do grupo. */
    private function reachFinancialApproval(array $extraMembers = ['adto_gestor_fin']): TaskProjection
    {
        $this->install();
        $this->cast();
        User::where('username', 'adto_solicitante')->update(['groups' => ['ADTO_SOLICITANTE', 'ADTO_GESTOR_FINANCEIRO', 'ADTO_DIRETORIA', 'ADTO_GESTOR']]);
        User::where('username', 'adto_gestor_fin')->update(['groups' => in_array('adto_gestor_fin', $extraMembers, true) ? ['ADTO_GESTOR_FINANCEIRO'] : []]);
        $this->open(['valorAdiantamento' => 8000]);
        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'aprovar_financeiro')->assertStatus(202);

        return $this->task('aprovar_financeiro');
    }

    public function test_the_requester_cannot_claim_or_complete_an_approval_of_a_group_he_belongs_to(): void
    {
        $task = $this->reachFinancialApproval();
        $this->assertSame('ADTO_GESTOR_FINANCEIRO', $task->candidate_group, 'há outro membro: a tarefa segue no grupo');

        $this->as('adto_solicitante')->postJson("/api/v1/tasks/{$task->id}/claim")->assertForbidden()->assertJsonPath('code', 'requester_blocked')
            ->assertJsonPath('detail', 'Você abriu esta solicitação e não pode executar a etapa "Aprovar adiantamento — Gestor Financeiro": ela precisa de outra pessoa.');
        $this->as('adto_solicitante')->postJson("/api/v1/tasks/{$task->id}/complete", ['data' => ['decisaoFinanceiro' => 'aprovado']])
            ->assertForbidden()->assertJsonPath('code', 'requester_blocked');
        $this->assertSame(2, AuditEvent::where('action', 'task.requester_blocked')->count(), 'as duas recusas entram na auditoria');
        $this->assertSame(TaskProjection::OPEN, $task->fresh()->status);

        // a tela recebe o motivo e não oferece a ação
        $summary = collect($this->as('adto_solicitante')->getJson('/api/v1/tasks?scope=group')->json('data'))->firstWhere('id', $task->id);
        if ($summary !== null) {
            $this->assertSame('requester_blocked', $summary['workBlock']['code']);
        }

        // quem não abriu a solicitação continua assumindo e concluindo
        $this->as('adto_gestor_fin')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
        $this->complete('adto_gestor_fin', 'aprovar_financeiro', ['decisaoFinanceiro' => 'aprovado'], 'avaliacao_fiscal')->assertStatus(202);
    }

    public function test_the_only_member_of_the_financial_manager_group_sends_the_approval_up_to_the_board(): void
    {
        $task = $this->reachFinancialApproval([]);

        $this->assertSame('ADTO_DIRETORIA', $task->candidate_group);
        $this->assertSame(1, AuditEvent::where('action', 'task.requester_only_member')->where('data->from', 'ADTO_GESTOR_FINANCEIRO')->where('data->group', 'ADTO_DIRETORIA')->count());
        // o solicitante também é membro da Diretoria, mas segue barrado; a Diretoria assume
        $this->as('adto_solicitante')->postJson("/api/v1/tasks/{$task->id}/claim")->assertForbidden()->assertJsonPath('code', 'requester_blocked');
        $this->as('adto_diretor')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
    }

    public function test_the_only_member_of_the_board_sends_the_approval_to_the_board_contingency_group(): void
    {
        $this->install();
        $this->cast();
        $this->person('adto_contingencia_diretoria', ['ADTO_DIRETORIA_CONTINGENCIA']);
        // o solicitante é o único membro da Diretoria (o diretor do elenco sai do grupo)
        User::where('username', 'adto_diretor')->update(['groups' => []]);
        User::where('username', 'adto_solicitante')->update(['groups' => ['ADTO_SOLICITANTE', 'ADTO_DIRETORIA']]);
        $this->open(['valorAdiantamento' => 150000]);
        $this->complete('adto_gestor', 'aprovar_gestor', ['decisaoGestor' => 'aprovado'], 'aprovar_financeiro')->assertStatus(202);
        $this->complete('adto_gestor_fin', 'aprovar_financeiro', ['decisaoFinanceiro' => 'aprovado'], 'aprovar_diretoria')->assertStatus(202);

        $task = $this->task('aprovar_diretoria');
        $this->assertSame('ADTO_DIRETORIA_CONTINGENCIA', $task->candidate_group);
        $this->assertSame(1, AuditEvent::where('action', 'task.requester_only_member')->where('data->from', 'ADTO_DIRETORIA')->where('data->group', 'ADTO_DIRETORIA_CONTINGENCIA')->count());
        $this->as('adto_solicitante')->postJson("/api/v1/tasks/{$task->id}/claim")->assertForbidden();
        $this->as('adto_contingencia_diretoria')->postJson("/api/v1/tasks/{$task->id}/claim")->assertOk();
    }

    public function test_read_only_copies_do_not_repeat_the_filling_instructions(): void
    {
        $catalog = $this->install();
        $described = function (string $stage) use ($catalog): array {
            $out = [];
            $walk = function (array $components) use (&$walk, &$out): void {
                foreach ($components as $c) {
                    foreach ((array) ($c['columns'] ?? []) as $col) {
                        $walk((array) ($col['components'] ?? []));
                    }
                    $walk((array) ($c['components'] ?? []));
                    if (isset($c['key'], $c['label'])) {
                        $out[$c['key']] = $c['description'] ?? null;
                    }
                }
            };
            $walk($catalog->latestVersion()->stages()->where('stage_key', $stage)->firstOrFail()->form->schema['components']);

            return $out;
        };

        $opening = $described('solicitar');
        $this->assertStringStartsWith('Digite o código do fornecedor', $opening['codigoFornecedor']);
        $this->assertSame('Valor em reais, maior que zero. Define quem precisa aprovar.', $opening['valorAdiantamento']);
        foreach (['aprovar_gestor', 'avaliacao_fiscal', 'registrar_pagamento'] as $stage) {
            $copy = $described($stage);
            foreach (['codigoFornecedor', 'numeroOc', 'documentoGarantia', 'percentualNfCompensar', 'fimCompensacao'] as $key) {
                $this->assertNull($copy[$key], "$stage/$key");
            }
            $this->assertSame('Define quem precisa aprovar.', $copy['valorAdiantamento'], $stage);
            $this->assertNotNull($copy['necessarioComprovante'], $stage);
        }
        $labels = fn (string $stage) => $catalog->latestVersion()->stages()->where('stage_key', $stage)->firstOrFail();
        $this->assertSame('Reprovado ou rejeitado', $labels('fim_reprovado')->name);
        $this->assertSame('Concluído', $labels('fim_concluido')->name);
    }

    public function test_the_new_contingency_group_is_created_empty_with_the_agreed_name(): void
    {
        $this->install();

        $group = BpmGroup::where('key', 'ADTO_DIRETORIA_CONTINGENCIA')->sole();
        $this->assertSame('Contingência da Diretoria — Adiantamento', $group->name);
        $this->assertSame('FOR-1264: aprova quando quem abriu a solicitação é o único membro da Diretoria; membros definidos pela área', $group->description);
        $this->assertSame(0, User::whereJsonContains('groups', 'ADTO_DIRETORIA_CONTINGENCIA')->count());
    }

    public function test_an_admin_cannot_hand_the_approval_to_the_requester(): void
    {
        $task = $this->reachFinancialApproval();
        $requester = User::where('username', 'adto_solicitante')->sole();

        $this->as('admin')->postJson("/api/v1/tasks/{$task->id}/reassign", ['userId' => $requester->id, 'justification' => 'Troca de responsável solicitada.'])
            ->assertStatus(422)->assertJsonValidationErrors(['userId'], 'errors');
    }

    public function test_the_payment_stages_show_the_approvals_that_actually_happened(): void
    {
        $catalog = $this->install();
        $forms = fn (string $stage) => collect($catalog->latestVersion()->stages()->where('stage_key', $stage)->firstOrFail()->form->schema['components'])
            ->filter(fn ($c) => str_starts_with((string) ($c['key'] ?? ''), 'panel_aprovacao_'))->keyBy('key');

        foreach (['avaliacao_fiscal', 'registrar_pagamento'] as $stage) {
            $panels = $forms($stage);
            $this->assertSame(['panel_aprovacao_gestor', 'panel_aprovacao_financeiro', 'panel_aprovacao_diretoria'], $panels->keys()->all(), $stage);
            $this->assertArrayNotHasKey('conditional', $panels['panel_aprovacao_gestor'], 'o gestor sempre aprova');
            $this->assertSame('any', $panels['panel_aprovacao_diretoria']['conditional']['conjunction']);
            $this->assertSame('decisaoDiretoria', $panels['panel_aprovacao_diretoria']['conditional']['conditions'][0]['component']);
        }
        $this->assertSame(['panel_aprovacao_gestor', 'panel_aprovacao_financeiro'], $forms('aprovar_diretoria')->keys()->all());

        $stages = $catalog->latestVersion()->stages()->get()->keyBy('stage_key');
        foreach (['aprovar_gestor' => 'ADTO_GESTOR', 'aprovar_financeiro' => 'ADTO_DIRETORIA', 'aprovar_diretoria' => 'ADTO_DIRETORIA_CONTINGENCIA'] as $key => $fallback) {
            $this->assertSame(['blockRequester' => true, 'fallbackGroup' => $fallback], $stages[$key]->configValue('separation'), $key);
        }
        foreach (['avaliacao_fiscal', 'registrar_pagamento'] as $key) {
            $this->assertNull($stages[$key]->configValue('separation'), $key);
        }
    }
}
