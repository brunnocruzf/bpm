<?php

namespace App\Console\Commands;

use App\Ai\AiAgentService;
use App\Ai\AiPrompt;
use App\Ai\Eval\AiEvalRunner;
use App\Ai\Providers\ProviderFactory;
use App\Support\ApiProblem;
use Illuminate\Console\Command;

/**
 * Avaliação do agente de BPMN (B02). Offline (padrão): usa a resposta gravada em cada caso, sem rede. Online: chama o
 * provedor configurado e envia a ele SÓ os fluxos sintéticos dos casos; só roda com o agente ligado e provedor real liberado.
 */
class AiEvalCommand extends Command
{
    protected $signature = 'bpm:ai-eval {--mode=offline : offline|online} {--case= : id de um caso} {--repeat=1 : repetições por caso (online)} {--min= : nota mínima de 0 a 1} {--report= : caminho do relatório JSON}';

    protected $description = 'Avalia o agente de BPMN com casos sintéticos (offline na suíte; online só por comando manual)';

    public function handle(AiEvalRunner $runner, AiAgentService $agent, ProviderFactory $providers): int
    {
        $mode = (string) $this->option('mode');
        $repeat = max(1, (int) $this->option('repeat'));
        $min = $this->option('min');
        if (! in_array($mode, ['offline', 'online'], true) || ($min !== null && (! is_numeric($min) || $min < 0 || $min > 1))) {
            $this->error('Use --mode=offline|online e --min entre 0 e 1.');

            return self::INVALID;
        }
        $config = $agent->config();
        $provider = null;
        if ($mode === 'online') {
            if (! $config['enabled'] || ($config['provider'] ?? 'mock') === 'mock' || ! (bool) config('bpm.ai.real_providers')) {
                $this->error('O modo online exige o agente ligado, um provedor real configurado e BPM_AI_REAL_PROVIDERS=true. Nada foi enviado.');

                return self::FAILURE;
            }
            $this->warn('Modo online: os fluxos sintéticos dos casos serão enviados ao provedor '.$config['provider'].' ('.$config['model'].').');
            try {
                $provider = $providers->make($config);
            } catch (ApiProblem $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        } else {
            $repeat = 1;
        }

        $cases = $runner->cases($this->option('case') ?: null);
        if ($cases === []) {
            $this->error('Nenhum caso encontrado.');

            return self::INVALID;
        }
        $rows = [];
        $totalRuns = $passedRuns = 0;
        $tokens = ['input' => 0, 'output' => 0];
        $latencies = [];
        foreach ($cases as $case) {
            $runs = [];
            for ($i = 0; $i < $repeat; $i++) {
                $r = $runner->run($case, $provider);
                $runs[] = $r;
                $totalRuns++;
                $passedRuns += $r['passed'] ? 1 : 0;
                $tokens['input'] += (int) ($r['usage']['inputTokens'] ?? 0);
                $tokens['output'] += (int) ($r['usage']['outputTokens'] ?? 0);
                if ($r['latencyMs'] !== null) {
                    $latencies[] = (int) $r['latencyMs'];
                }
            }
            $ok = count(array_filter($runs, fn ($r) => $r['passed']));
            $first = $runs[0];
            $rows[] = ['id' => $first['id'], 'title' => $first['title'], 'passed' => $ok === $repeat, 'passes' => $ok, 'runs' => $repeat, 'expected' => $first['expected'], 'pending' => $first['pending'],
                'status' => array_values(array_unique(array_map(fn ($r) => $r['status'], $runs))), 'reasons' => array_values(array_unique(array_filter(array_map(fn ($r) => $r['reason'], $runs)))),
                'warnings' => array_values(array_unique(array_merge(...array_map(fn ($r) => $r['warnings'], $runs))))];
            $this->line(($ok === $repeat ? '  ok   ' : ' FALHA ').str_pad($first['id'], 34).($first['pending'] ? ' [esperado: não suportado até '.$first['pending'].']' : '').($ok === $repeat ? '' : ' → '.implode('; ', $rows[array_key_last($rows)]['reasons'])));
        }
        $score = round($passedRuns / $totalRuns, 4); // há pelo menos um caso e uma execução
        $price = [$config['inputPricePerMillion'] ?? null, $config['outputPricePerMillion'] ?? null];
        $report = [
            'mode' => $mode, 'promptVersion' => AiPrompt::VERSION, 'model' => $mode === 'online' ? (string) $config['model'] : null, 'provider' => $mode === 'online' ? (string) $config['provider'] : null,
            'cases' => count($cases), 'runs' => $totalRuns, 'passed' => $passedRuns, 'score' => $score, 'results' => $rows,
        ];
        if ($mode === 'online') {
            $report['tokens'] = $tokens;
            $report['avgLatencyMs'] = $latencies ? (int) round(array_sum($latencies) / count($latencies)) : null;
            $report['cost'] = is_numeric($price[0]) && is_numeric($price[1])
                ? ['amount' => round($tokens['input'] / 1_000_000 * (float) $price[0] + $tokens['output'] / 1_000_000 * (float) $price[1], 4), 'currency' => (string) ($config['currency'] ?? 'USD')] : null;
        }
        $this->info(sprintf('Nota: %d de %d (%.1f%%) · prompt %s · %s', $passedRuns, $totalRuns, $score * 100, AiPrompt::VERSION, $mode === 'online' ? $config['model'] : 'respostas gravadas'));
        if ($path = (string) $this->option('report')) {
            file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->line('Relatório: '.$path);
        }

        return $min !== null && $score < (float) $min ? self::FAILURE : self::SUCCESS;
    }
}
