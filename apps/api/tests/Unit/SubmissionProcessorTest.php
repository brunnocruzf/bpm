<?php

namespace Tests\Unit;

use App\Forms\FormioBuilder as F;
use App\Forms\ProcessedSubmission;
use App\Forms\SubmissionContext;
use App\Forms\SubmissionProcessor;
use App\Models\User;
use App\Support\ApiProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubmissionProcessorTest extends TestCase
{
    use RefreshDatabase;

    private function ctx(array $context = [], ?User $user = null): SubmissionContext
    {
        $user ??= User::factory()->create(['name' => 'Gabriel', 'area' => 'GEF']);

        return new SubmissionContext(user: $user, instance: null, contextData: $context, instanceInfo: ['number' => 'IRR-000001/26']);
    }

    private function process(array $components, array $input, array $context = []): ProcessedSubmission
    {
        return app(SubmissionProcessor::class)->process(F::form($components), $input, $this->ctx($context));
    }

    public function test_conditional_required_fields_are_enforced_only_when_visible(): void
    {
        $form = [
            F::yesNo('urgente', 'Urgente?', ['required' => true]),
            F::date('prazo', 'Prazo', ['required' => true, 'when' => ['urgente' => 'sim']]),
        ];

        $ok = $this->process($form, ['urgente' => 'nao', 'prazo' => '2026-01-01T00:00:00Z']);
        $this->assertSame(['urgente' => 'nao'], $ok->data, 'Campo oculto é descartado');
        $this->assertSame(['prazo'], $ok->hiddenKeys);
        $this->assertSame(['urgente' => 'nao', 'prazo' => null], $ok->engineVariables(), 'Oculto vai como null para o engine');

        try {
            $this->process($form, ['urgente' => 'sim']);
            $this->fail('Prazo deveria ser obrigatório');
        } catch (ApiProblem $e) {
            $this->assertArrayHasKey('prazo', $e->errors);
        }
    }

    public function test_readonly_fields_come_from_context_not_from_client(): void
    {
        $out = $this->process([F::copied(F::text('nCan', 'Nº CAN')), F::text('obs', 'Obs')], ['nCan' => 'FORJADO', 'obs' => 'ok', 'extra' => 'descartado'], ['nCan' => 'CAN-1']);

        $this->assertSame(['nCan' => 'CAN-1', 'obs' => 'ok'], $out->data);
    }

    public function test_auto_fields_are_server_computed(): void
    {
        $out = $this->process([F::auto('emissor', 'Emissor', 'user.name'), F::auto('area', 'Área', 'user.area'), F::auto('numero', 'Nº', 'instance.number')], ['emissor' => 'Outra pessoa']);

        $this->assertSame('Gabriel', $out->data['emissor']);
        $this->assertSame('GEF', $out->data['area']);
        $this->assertSame('IRR-000001/26', $out->data['numero']);
    }

    public function test_sequence_is_allocated_once_and_kept_on_revision(): void
    {
        $form = [F::auto('numeroRacf', 'Nº RACF', 'sequence:RACF')];
        $first = $this->process($form, []);
        $this->assertMatchesRegularExpression('#^RACF-000001/\d{2}$#', $first->data['numeroRacf']);
        $again = $this->process($form, [], ['numeroRacf' => $first->data['numeroRacf']]);
        $this->assertSame($first->data['numeroRacf'], $again->data['numeroRacf']);
        $this->assertMatchesRegularExpression('#^RACF-000002/\d{2}$#', $this->process($form, [])->data['numeroRacf']);
    }

    public function test_lookup_fills_targets_and_records_source(): void
    {
        $out = $this->process([F::lookup('tpr', 'TPR', 'tpr', ['customerName' => 'cliente'], ['required' => true]), F::text('cliente', 'Cliente', ['disabled' => true])], ['tpr' => 'TPR-1', 'cliente' => 'forjado']);

        $this->assertStringContainsString('fictício', $out->data['cliente']);
        $this->assertSame('MOCK', $out->metadata['lookups']['tpr']['transport']);
    }

    public function test_lookup_not_found_and_unavailable_are_reported_without_losing_data(): void
    {
        $form = [F::lookup('codigoItem', 'Item', 'item', ['itemDescription' => 'descricao'], ['required' => true]), F::text('descricao', 'Descrição', ['disabled' => true])];
        try {
            $this->process($form, ['codigoItem' => 'NAOEXISTE-1']);
            $this->fail();
        } catch (ApiProblem $e) {
            $this->assertSame(422, $e->status);
            $this->assertStringContainsString('não foi encontrado', $e->errors['codigoItem'][0]);
        }
        try {
            $this->process($form, ['codigoItem' => 'INDISPONIVEL-1']);
            $this->fail();
        } catch (ApiProblem $e) {
            $this->assertSame(503, $e->status);
        }
    }

    public function test_grid_lookups_are_reexecuted_per_row_and_server_values_replace_client_values(): void
    {
        $first = User::factory()->create([
            'registration_number' => '01014085',
            'name' => 'Ana Primeira',
            'email' => 'ana@example.test',
        ]);
        $second = User::factory()->create([
            'registration_number' => '02020987',
            'name' => 'Bruno Segundo',
            'email' => 'bruno@example.test',
        ]);
        $form = [F::datagrid('horas', 'Colaboradores e horários', [
            F::lookup('matricula', 'Matrícula', 'employee', [
                'name' => 'nome',
                'registrationNumber' => 'matriculaConfirmada',
                'managerUserId' => 'gestorId',
            ], ['required' => true, 'maxLength' => 20]),
            F::text('nome', 'Nome', ['required' => true]),
            F::text('matriculaConfirmada', 'Matrícula confirmada'),
            F::text('gestorId', 'Gestor'),
        ], ['required' => true])];

        $out = $this->process($form, ['horas' => [
            ['matricula' => '014085', 'nome' => 'Forjado 1', 'matriculaConfirmada' => 'forjada', 'gestorId' => 'forjado'],
            ['matricula' => '020987', 'nome' => 'Forjado 2', 'matriculaConfirmada' => 'forjada', 'gestorId' => 'forjado'],
        ]]);

        $this->assertSame([
            ['matricula' => '014085', 'nome' => 'Ana Primeira', 'matriculaConfirmada' => '01014085', 'gestorId' => $first->manager_user_id],
            ['matricula' => '020987', 'nome' => 'Bruno Segundo', 'matriculaConfirmada' => '02020987', 'gestorId' => $second->manager_user_id],
        ], $out->data['horas']);
        $this->assertArrayHasKey('horas[0].matricula', $out->metadata['lookups']);
        $this->assertArrayHasKey('horas[1].matricula', $out->metadata['lookups']);
        $this->assertArrayNotHasKey('userId', $out->metadata['lookups']['horas[0].matricula']['result']);
        $this->assertArrayNotHasKey('managerUserId', $out->metadata['lookups']['horas[0].matricula']['result']);
        $this->assertSame([], $out->references, 'IDs vindos de lookup dentro de uma linha nunca alimentam atribuição.');
    }

    public function test_grid_lookup_errors_are_reported_against_the_row_field(): void
    {
        $form = [F::datagrid('horas', 'Colaboradores e horários', [
            F::lookup('matricula', 'Matrícula', 'employee', ['name' => 'nome'], ['required' => true]),
            F::text('nome', 'Nome', ['required' => true]),
        ], ['required' => true])];

        try {
            $this->process($form, ['horas' => [
                ['matricula' => '014085'],
                ['matricula' => 'NAOEXISTE-2'],
            ]]);
            $this->fail('A segunda linha deve apontar o erro no campo de matrícula.');
        } catch (ApiProblem $e) {
            $this->assertSame(422, $e->status);
            $this->assertArrayHasKey('horas[1].matricula', $e->errors);
        }
    }

    public function test_copied_datagrid_converts_only_lookup_children_to_readonly_text_fields(): void
    {
        $copied = F::copied(F::datagrid('horas', 'Colaboradores', [
            F::lookup('matricula', 'Matrícula', 'employee', ['name' => 'nome']),
            F::text('nome', 'Nome'),
        ]));

        $this->assertTrue($copied['disabled']);
        $this->assertSame('textfield', $copied['components'][0]['type']);
        $this->assertArrayNotHasKey('lookupSource', $copied['components'][0]);
        $this->assertArrayNotHasKey('fillMap', $copied['components'][0]);
        $this->assertSame('textfield', $copied['components'][1]['type']);
    }

    public function test_validates_types_options_grids_and_attachments(): void
    {
        $form = [
            F::select('tipo', 'Tipo', ['01' => 'A', '03' => 'B'], ['required' => true]),
            F::number('qtd', 'Qtd', ['required' => true]),
            F::datagrid('acoes', 'Ações', [F::text('acao', 'Ação', ['required' => true])], ['required' => true]),
            F::file('anexo', 'Anexo'),
        ];
        try {
            $this->process($form, ['tipo' => '99', 'qtd' => 'abc', 'acoes' => [['acao' => '']], 'anexo' => [['data' => ['attachmentId' => 'f5b0c7d4-0000-4000-8000-000000000000']]]]);
            $this->fail();
        } catch (ApiProblem $e) {
            $this->assertArrayHasKey('tipo', $e->errors);
            $this->assertArrayHasKey('qtd', $e->errors);
            $this->assertArrayHasKey('acoes[0].acao', $e->errors);
            $this->assertArrayHasKey('anexo', $e->errors, 'Anexo sem permissão deve ser rejeitado');
        }
    }
}
