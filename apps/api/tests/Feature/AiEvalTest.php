<?php

namespace Tests\Feature;

use App\Ai\AiPrompt;
use App\Ai\Eval\AiEvalRunner;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Avaliação do agente (B02): todos os casos rodam offline na suíte; mudar validador, aplicador ou prompt de um jeito que quebre um caso derruba a suíte. */
class AiEvalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
    }

    public function test_the_cases_are_synthetic_unique_and_cover_the_required_scenarios(): void
    {
        $cases = app(AiEvalRunner::class)->cases();
        $this->assertGreaterThanOrEqual(46, count($cases));
        $ids = array_column($cases, 'id');
        $this->assertSame($ids, array_values(array_unique($ids)));
        foreach (['aprovacao-do-gestor', 'decisao-duas-saidas', 'condicao-com-e', 'condicao-com-ou', 'rota-nova', 'remover-rota', 'mudar-chave-do-campo', 'grupo-inexistente', 'criar-grupo', 'publicar-fluxo',
            'testar-rascunho', 'gateway-inclusivo', 'remover-etapa', 'remover-campo', 'injecao-no-pedido', 'injecao-no-nome-da-etapa', 'pedido-sem-sentido', 'mais-de-25-mudancas', 'pedido-em-ingles',
            'atribuicao-gestor-com-contingencia', 'atribuicao-por-campo-sem-componente', 'atribuicao-por-regra-completa', 'regra-decisao-inexistente', 'atribuicao-campo-person-recusada', 'regra-decisao-coluna-sem-campo'] as $id) {
            $this->assertContains($id, $ids);
        }
        foreach ($cases as $case) {
            $this->assertNotSame('', trim((string) $case['title']));
            $this->assertNotSame('', trim((string) $case['prompt']));
            // nenhum caso carrega dado real: grupos sintéticos com prefixo ev_ / EV_
            foreach ($case['draft']['groups'] as $g) {
                $this->assertMatchesRegularExpression('/^ev_/i', $g['key'], $case['id']);
            }
        }
    }

    public function test_every_case_passes_offline(): void
    {
        $runner = app(AiEvalRunner::class);
        $failures = [];
        foreach ($runner->cases() as $case) {
            $r = $runner->run($case);
            if (! $r['passed']) {
                $failures[] = $r['id'].': '.$r['reason'];
            }
        }
        $this->assertSame([], $failures, "casos reprovados:\n".implode("\n", $failures));
    }

    public function test_running_the_cases_leaves_nothing_in_the_database(): void
    {
        $flows = ProcessCatalog::count();
        $groups = BpmGroup::count();
        $runner = app(AiEvalRunner::class);
        foreach ($runner->cases() as $case) {
            $runner->run($case);
        }
        $this->assertSame($flows, ProcessCatalog::count());
        $this->assertSame($groups, BpmGroup::count());
    }

    public function test_cases_waiting_for_a_ticket_must_end_as_unsupported_and_the_delivered_expectation_applies_after(): void
    {
        $runner = app(AiEvalRunner::class);
        // todos os tickets da fase 1 já foram entregues: um caso que ainda "espera" um ticket é simulado com uma etiqueta que não existe
        $this->assertSame(['B01', 'B02', 'B03', 'B04', 'B05', 'B06', 'B07', 'B08', 'B09', 'B10', 'B11', 'B12', 'B13', 'B14', 'B15', 'B16', 'B17'], AiEvalRunner::DELIVERED);
        $case = $runner->cases('remover-etapa')[0];
        $this->assertArrayNotHasKey('since', $case, 'a expectativa final vale: o agente passa a propor a remoção');
        $this->assertTrue($runner->run($case)['passed']);

        $waiting = $case;
        $waiting['since'] = 'B99';
        $r = $runner->run($waiting);
        $this->assertSame(['proposal', false, 'B99'], [$r['status'], $r['passed'], $r['pending']], 'com o ticket pendente só vale "não suportado", e a resposta gravada é uma proposta');
        $waiting['cannedAnswer'] = ['text' => 'Ainda não faço isso.', 'unsupported' => true, 'operations' => []];
        $r = $runner->run($waiting);
        $this->assertSame(['unsupported', true, 'B99'], [$r['status'], $r['passed'], $r['pending']]);
    }

    public function test_a_broken_expectation_fails_the_case(): void
    {
        $runner = app(AiEvalRunner::class);
        $case = $runner->cases('aprovacao-do-gestor')[0];
        $case['cannedAnswer']['operations'] = [['op' => 'add_form_field', 'stage' => 'nao_existe', 'field' => ['key' => 'x', 'label' => 'X', 'type' => 'textfield', 'required' => false]]];
        $r = $runner->run($case);
        $this->assertFalse($r['passed']);
        $this->assertSame('invalid', $r['status']);
        $this->assertStringContainsString('esperava proposal', (string) $r['reason']);

        $case = $runner->cases('aprovacao-do-gestor')[0];
        $case['expect']['assert'][] = ['op' => 'add_stage', 'type' => 'end', 'min' => 1];
        $this->assertFalse($runner->run($case)['passed']);
    }

    public function test_the_command_runs_offline_writes_the_report_and_honors_the_minimum_score(): void
    {
        Http::fake();
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ai-eval-'.uniqid().'.json';
        $this->assertSame(0, Artisan::call('bpm:ai-eval', ['--report' => $path, '--min' => '1']));
        Http::assertNothingSent();
        $report = json_decode((string) file_get_contents($path), true);
        @unlink($path);
        $this->assertSame(['offline', AiPrompt::VERSION, 1.0], [$report['mode'], $report['promptVersion'], (float) $report['score']]);
        $this->assertSame($report['cases'], $report['passed']);
        $this->assertSame([], array_filter($report['results'], fn ($r) => $r['pending'] !== null), 'nenhum caso espera ticket');

        $this->assertSame(0, Artisan::call('bpm:ai-eval', ['--case' => 'pedido-sem-sentido', '--min' => '1']));
        $this->assertSame(2, Artisan::call('bpm:ai-eval', ['--case' => 'nao-existe']));
        $this->assertSame(2, Artisan::call('bpm:ai-eval', ['--mode' => 'talvez']));
        $this->assertSame(2, Artisan::call('bpm:ai-eval', ['--min' => '2']));
    }

    public function test_the_online_mode_refuses_to_run_with_the_agent_off_and_sends_nothing(): void
    {
        Http::fake();
        $this->assertSame(1, Artisan::call('bpm:ai-eval', ['--mode' => 'online']));
        $this->assertStringContainsString('Nada foi enviado', Artisan::output());
        // provedor real configurado, mas agente desligado ou provedor ainda não liberado: continua recusando
        $this->as('admin')->putJson('/api/v1/admin/settings/ai-agent', ['enabled' => false, 'provider' => 'anthropic', 'model' => 'claude-x', 'apiKey' => 'sk-teste'])->assertOk();
        $this->assertSame(1, Artisan::call('bpm:ai-eval', ['--mode' => 'online']));
        Http::assertNothingSent();
    }
}
