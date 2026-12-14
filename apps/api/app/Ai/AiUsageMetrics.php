<?php

namespace App\Ai;

use App\Models\AiConversation as Conversation;
use App\Models\DefinitionVersionEvent as Event;
use App\Tenancy\TenantDB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Métricas do agente de BPMN (ADR-0030, B01). Só números e rótulos de modelo; nenhum texto de pedido ou de resposta.
 *
 * Duas fontes que nunca se sobrepõem: o acúmulo diário (`ai_usage_daily`, alimentado pelo `bpm:ai-purge` na mesma transação
 * que apaga a conversa) e as conversas ainda vivas. Por isso as métricas de um período não mudam quando a limpeza roda.
 * Exceção: conversa apagada em cascata (rascunho, fluxo ou pessoa excluídos) some sem passar pelo acúmulo.
 */
class AiUsageMetrics
{
    /** Retenção do acúmulo, em dias. */
    public const RETENTION_DAYS = 400;

    /** Intervalo máximo de uma consulta, em dias. */
    public const MAX_RANGE_DAYS = 400;

    /** Limites superiores (ms) das faixas de latência; a última faixa é "acima de 30 min". */
    public const LATENCY_EDGES_MS = [1000, 2000, 5000, 10000, 30000, 60000, 120000, 300000, 600000, 1800000];

    private const COUNTERS = ['requests', 'answered', 'proposals', 'applied', 'discarded', 'undone', 'auto_applied', 'auto_undone', 'text_only', 'unsupported', 'invalid', 'provider_unavailable', 'limit_reached', 'cancelled', 'stale', 'latency_count', 'tool_calls', 'compacted', 'input_count', 'self_corrections', 'self_corrected'];

    private const BIG = ['input_tokens', 'output_tokens', 'latency_sum_ms', 'cache_read_tokens', 'cache_write_tokens'];

    private const MAX_REJECTIONS_PER_ROW = 100;

    // ------------------------------------------------------------------ acúmulo

    /** @param Collection<int,Conversation> $conversations */
    public function accumulate(Collection $conversations): void
    {
        if ($conversations->isEmpty()) {
            return;
        }
        $undone = $this->undoneEvents($conversations->map(fn (Conversation $c) => $c->applied['historyEntryId'] ?? null)->filter()->all());
        $groups = [];
        foreach ($conversations as $c) {
            $fact = $this->fact([
                'created_at' => $c->created_at, 'provider' => $c->provider, 'model' => $c->model, 'prompt_version' => $c->prompt_version,
                'status' => $c->status, 'error_code' => $c->error_code, 'has_proposal' => $c->proposal !== null, 'counted' => $c->counted_at !== null,
                'undone' => $c->status === Conversation::APPLIED && in_array($c->applied['historyEntryId'] ?? null, $undone, true),
                'automatic' => (bool) ($c->applied['automatic'] ?? false),
                'response_text' => $c->response_text, 'tool_calls' => $c->tool_calls, 'tool_names' => $c->tool_names, 'cache_read_tokens' => $c->cache_read_tokens, 'cache_write_tokens' => $c->cache_write_tokens, 'context_compacted' => $c->context_compacted, 'correction' => $c->correction, 'corrected' => $c->corrected, 'input_tokens' => $c->input_tokens, 'output_tokens' => $c->output_tokens, 'latency_ms' => $c->latency_ms,
            ]);
            $key = $fact['key'];
            $groups[$key] ??= $this->group($fact);
            $this->merge($groups[$key], $fact);
        }
        foreach ($groups as $g) {
            $where = ['day' => $g['day'], 'provider' => $g['provider'], 'model' => $g['model'], 'prompt_version' => $g['prompt_version']];
            $row = TenantDB::table('ai_usage_daily')->where($where)->lockForUpdate()->first();
            if ($row) {
                $this->merge($g, $this->fromRow((array) $row)); // soma o que já havia
                TenantDB::table('ai_usage_daily')->where($where)->update($this->toRow($g));
            } else {
                TenantDB::table('ai_usage_daily')->insert(TenantDB::stamp($where + $this->toRow($g)));
            }
        }
    }

    /** Apaga o acúmulo mais antigo que a retenção. */
    public function prune(): int
    {
        return TenantDB::table('ai_usage_daily')->where('day', '<', now()->subDays(self::RETENTION_DAYS)->toDateString())->delete();
    }

    // ------------------------------------------------------------------ consulta

    /**
     * @param  array<string,mixed>  $config  valor efetivo de ai.agent (preços)
     * @return array<string,mixed>
     */
    public function report(Carbon $from, Carbon $to, array $config): array
    {
        $groups = [];
        foreach (TenantDB::table('ai_usage_daily')->whereBetween('day', [$from->toDateString(), $to->toDateString()])->get() as $row) {
            $day = substr((string) $row->day, 0, 10);
            $head = ['key' => $this->key($day, $row->provider, $row->model, $row->prompt_version), 'day' => $day, 'provider' => $row->provider, 'model' => $row->model, 'prompt_version' => $row->prompt_version];
            $groups[$head['key']] ??= $this->group($head);
            $this->merge($groups[$head['key']], $this->fromRow((array) $row));
        }
        $live = TenantDB::table('ai_conversation')->whereBetween('created_at', [$from->copy()->startOfDay()->toDateTimeString(), $to->copy()->endOfDay()->toDateTimeString()])
            ->selectRaw('id, created_at, provider, model, prompt_version, status, error_code, case when proposal is not null then 1 else 0 end as has_proposal, case when counted_at is not null then 1 else 0 end as counted, applied, response_text, input_tokens, output_tokens, latency_ms, tool_calls, tool_names, cache_read_tokens, cache_write_tokens, context_compacted, correction, corrected')->get();
        $undone = $this->undoneEvents($live->map(fn ($r) => $r->status === Conversation::APPLIED ? (json_decode((string) $r->applied, true)['historyEntryId'] ?? null) : null)->filter()->all());
        foreach ($live as $r) {
            $applied = json_decode((string) $r->applied, true);
            $fact = $this->fact([
                'created_at' => $r->created_at, 'provider' => $r->provider, 'model' => $r->model, 'prompt_version' => $r->prompt_version,
                'status' => $r->status, 'error_code' => $r->error_code, 'has_proposal' => (bool) $r->has_proposal, 'counted' => (bool) $r->counted,
                'undone' => $r->status === Conversation::APPLIED && in_array($applied['historyEntryId'] ?? null, $undone, true),
                'automatic' => (bool) ($applied['automatic'] ?? false),
                'response_text' => $r->response_text, 'input_tokens' => $r->input_tokens, 'output_tokens' => $r->output_tokens, 'latency_ms' => $r->latency_ms,
                'tool_calls' => $r->tool_calls, 'tool_names' => json_decode((string) ($r->tool_names ?? ''), true) ?: [], 'cache_read_tokens' => $r->cache_read_tokens, 'cache_write_tokens' => $r->cache_write_tokens, 'context_compacted' => (bool) $r->context_compacted, 'correction' => json_decode((string) ($r->correction ?? ''), true) ?: null, 'corrected' => (bool) $r->corrected,
            ]);
            $groups[$fact['key']] ??= $this->group($fact);
            $this->merge($groups[$fact['key']], $fact);
        }

        return $this->present($groups, $from, $to, $config);
    }

    // ------------------------------------------------------------------ fatos

    /**
     * Um fato é uma conversa reduzida a números e rótulos. Nada do texto sobrevive, exceto o motivo de recusa normalizado.
     *
     * @param  array<string,mixed>  $c
     * @return array<string,mixed>
     */
    private function fact(array $c): array
    {
        $day = Carbon::parse($c['created_at'])->toDateString();
        $provider = (string) $c['provider'];
        $model = (string) ($c['model'] ?? '');
        $version = (string) ($c['prompt_version'] ?? '');
        $kind = $this->kind($c);
        $f = self::blank();
        $f['requests'] = 1;
        $f['answered'] = $c['counted'] ? 1 : 0;
        $f['proposals'] = $c['has_proposal'] ? 1 : 0;
        $f['applied'] = $c['status'] === Conversation::APPLIED ? 1 : 0;
        $f['discarded'] = $c['status'] === Conversation::DISCARDED ? 1 : 0;
        $f['undone'] = $c['undone'] ? 1 : 0;
        $f['auto_applied'] = $c['automatic'] ? $f['applied'] : 0;
        $f['auto_undone'] = $c['automatic'] ? $f['undone'] : 0;
        $f['stale'] = $c['status'] === Conversation::STALE ? 1 : 0;
        foreach (['text_only', 'unsupported', 'invalid', 'provider_unavailable', 'limit_reached', 'cancelled'] as $k) {
            $f[$k] = $kind === $k ? 1 : 0;
        }
        $f['input_tokens'] = (int) ($c['input_tokens'] ?? 0);
        $f['tool_calls'] = max(0, (int) ($c['tool_calls'] ?? 0));
        $f['cache_read_tokens'] = (int) ($c['cache_read_tokens'] ?? 0);
        $f['cache_write_tokens'] = (int) ($c['cache_write_tokens'] ?? 0);
        $f['compacted'] = ! empty($c['context_compacted']) ? 1 : 0;
        $f['self_corrections'] = ! empty($c['correction']) ? 1 : 0;
        $f['self_corrected'] = ! empty($c['corrected']) ? 1 : 0;
        if ($c['input_tokens'] !== null) {
            // tamanho do contexto = tudo o que entrou no provedor (entrada normal, leitura e gravação de cache)
            $f['input_count'] = 1;
            $f['input_max'] = (int) $c['input_tokens'] + $f['cache_read_tokens'] + $f['cache_write_tokens'];
        }
        foreach ((array) ($c['tool_names'] ?? []) as $tool => $n) {
            $f['tools'][(string) $tool] = (int) $n;
        }
        $f['output_tokens'] = (int) ($c['output_tokens'] ?? 0);
        if ($c['latency_ms'] !== null) {
            $ms = (int) $c['latency_ms'];
            $f['latency_sum_ms'] = $ms;
            $f['latency_count'] = 1;
            $f['latency_buckets'][self::bucket($ms)] = 1;
        }
        if ($kind === 'invalid' && is_string($c['response_text']) && $c['response_text'] !== '') {
            $f['rejections'][self::normalizeReason($c['response_text'])] = 1;
        }

        return $f + ['key' => $this->key($day, $provider, $model, $version), 'day' => $day, 'provider' => $provider, 'model' => $model, 'prompt_version' => $version];
    }

    /** @param array<string,mixed> $c */
    private function kind(array $c): ?string
    {
        $code = $c['error_code'];
        if ($code === 'throttled') {
            return 'limit_reached';
        }
        if ($code === 'invalid_proposal' || $code === 'context_too_large') {
            return 'invalid';
        }
        if ($code === 'unsupported_operation') {
            return 'unsupported';
        }
        if ($code !== null) {
            return 'provider_unavailable';
        }
        if ($c['status'] === Conversation::CANCELLED) {
            return 'cancelled';
        }
        if ($c['status'] === Conversation::PREPARING || $c['has_proposal']) {
            return null;
        }

        return $c['counted'] ? 'text_only' : null;
    }

    /** Troca o que está entre aspas por "…" (as mensagens citam nomes de etapa e de campo) e limita o tamanho. */
    public static function normalizeReason(string $message): string
    {
        $text = preg_replace('/"[^"]*"|“[^”]*”|«[^»]*»|\'[^\']*\'/u', '…', $message) ?? $message;
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_substr($text, 0, 200);
    }

    public static function bucket(int $ms): int
    {
        foreach (self::LATENCY_EDGES_MS as $i => $edge) {
            if ($ms <= $edge) {
                return $i;
            }
        }

        return count(self::LATENCY_EDGES_MS);
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> eventos do histórico já desfeitos
     */
    private function undoneEvents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Event::whereIn('id', $ids)->whereNotNull('undone_by_event_id')->pluck('id')->all();
    }

    /**
     * @param  array<string,mixed>  $head  key, day, provider, model, prompt_version
     * @return array<string,mixed>
     */
    private function group(array $head): array
    {
        return array_intersect_key($head, array_flip(['key', 'day', 'provider', 'model', 'prompt_version'])) + self::blank();
    }

    private function key(string $day, string $provider, string $model, string $version): string
    {
        return $day.'|'.$provider.'|'.$model.'|'.$version;
    }

    // ------------------------------------------------------------------ somas

    /** @return array<string,mixed> */
    private static function blank(): array
    {
        return array_fill_keys(self::COUNTERS, 0) + array_fill_keys(self::BIG, 0)
            + ['latency_buckets' => array_fill(0, count(self::LATENCY_EDGES_MS) + 1, 0), 'rejections' => [], 'tools' => [], 'input_max' => 0];
    }

    /**
     * @param  array<string,mixed>  $into
     * @param  array<string,mixed>  $add
     */
    private function merge(array &$into, array $add): void
    {
        foreach ([...self::COUNTERS, ...self::BIG] as $k) {
            $into[$k] += (int) ($add[$k] ?? 0);
        }
        foreach ($add['latency_buckets'] as $i => $n) {
            $into['latency_buckets'][$i] = (int) ($into['latency_buckets'][$i] ?? 0) + (int) $n;
        }
        foreach ($add['rejections'] as $reason => $n) {
            $into['rejections'][$reason] = (int) ($into['rejections'][$reason] ?? 0) + (int) $n;
        }
        $into['input_max'] = max((int) ($into['input_max'] ?? 0), (int) ($add['input_max'] ?? 0));
        foreach ((array) ($add['tools'] ?? []) as $tool => $n) {
            $into['tools'][$tool] = (int) ($into['tools'][$tool] ?? 0) + (int) $n;
        }
        if (count($into['rejections']) > self::MAX_REJECTIONS_PER_ROW) {
            arsort($into['rejections']);
            $into['rejections'] = array_slice($into['rejections'], 0, self::MAX_REJECTIONS_PER_ROW, true);
        }
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function fromRow(array $row): array
    {
        $out = self::blank();
        foreach ([...self::COUNTERS, ...self::BIG] as $k) {
            $out[$k] = (int) ($row[$k] ?? 0);
        }
        $buckets = json_decode((string) ($row['latency_buckets'] ?? ''), true);
        foreach (is_array($buckets) ? $buckets : [] as $i => $n) {
            $out['latency_buckets'][$i] = (int) $n;
        }
        $rejections = json_decode((string) ($row['rejections'] ?? ''), true);
        $out['rejections'] = is_array($rejections) ? array_map('intval', $rejections) : [];
        $out['input_max'] = (int) ($row['input_max'] ?? 0);
        $tools = json_decode((string) ($row['tools'] ?? ''), true);
        $out['tools'] = is_array($tools) ? array_map('intval', $tools) : [];

        return $out;
    }

    /**
     * @param  array<string,mixed>  $g
     * @return array<string,mixed>
     */
    private function toRow(array $g): array
    {
        $row = [];
        foreach ([...self::COUNTERS, ...self::BIG] as $k) {
            $row[$k] = $g[$k];
        }

        return $row + ['input_max' => (int) $g['input_max'], 'tools' => json_encode($g['tools'], JSON_UNESCAPED_UNICODE), 'latency_buckets' => json_encode(array_values($g['latency_buckets'])), 'rejections' => json_encode($g['rejections'], JSON_UNESCAPED_UNICODE)];
    }

    /**
     * Taxa de acerto do cache de prompt: leitura ÷ (leitura + entrada normal). Nulo sem leitura nem entrada.
     *
     * @param  array<string,mixed>  $t
     */
    private function hitRate(array $t): ?float
    {
        $read = (int) $t['cache_read_tokens'];
        $base = $read + (int) $t['input_tokens'];

        return $base > 0 && ($read > 0 || (int) $t['cache_write_tokens'] > 0) ? round($read / $base, 4) : null;
    }

    /**
     * Ferramentas mais chamadas, por nome (sem argumentos nem resultados).
     *
     * @param  array<string,int>  $tools
     * @return list<array{name:string,count:int}>
     */
    private function topTools(array $tools): array
    {
        $rows = [];
        foreach ($tools as $name => $count) {
            $rows[] = ['name' => (string) $name, 'count' => (int) $count];
        }
        usort($rows, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return array_slice($rows, 0, 10);
    }

    // ------------------------------------------------------------------ apresentação

    /**
     * @param  array<string,array<string,mixed>>  $groups
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>
     */
    private function present(array $groups, Carbon $from, Carbon $to, array $config): array
    {
        $total = self::blank();
        $byDay = $byModel = $byVersion = [];
        foreach ($groups as $g) {
            $this->merge($total, $g);
            $byDay[$g['day']] ??= self::blank();
            $this->merge($byDay[$g['day']], $g);
            $mk = $g['provider']."\0".$g['model'];
            $byModel[$mk] ??= ['provider' => $g['provider'], 'model' => $g['model']] + self::blank();
            $this->merge($byModel[$mk], $g);
            $byVersion[$g['prompt_version']] ??= self::blank();
            $this->merge($byVersion[$g['prompt_version']], $g);
        }
        ksort($byDay);
        $cost = fn (array $t) => $this->cost($t, $config);
        arsort($total['rejections']);
        $rejections = [];
        foreach ($total['rejections'] as $message => $count) {
            $rejections[] = ['message' => (string) $message, 'count' => $count];
        }
        usort($rejections, fn ($a, $b) => [$b['count'], $a['message']] <=> [$a['count'], $b['message']]);

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => [
                'requests' => $total['requests'], 'answered' => $total['answered'], 'proposals' => $total['proposals'], 'applied' => $total['applied'], 'discarded' => $total['discarded'],
                'undone' => $total['undone'], 'autoApplied' => $total['auto_applied'], 'autoUndone' => $total['auto_undone'],
                'textOnly' => $total['text_only'], 'unsupported' => $total['unsupported'], 'invalid' => $total['invalid'],
                'providerUnavailable' => $total['provider_unavailable'], 'limitReached' => $total['limit_reached'], 'cancelled' => $total['cancelled'], 'stale' => $total['stale'],
            ],
            'rates' => $this->rates($total) + [
                'autoUndoRate' => $total['auto_applied'] > 0 ? round($total['auto_undone'] / $total['auto_applied'], 4) : null,
                'manualUndoRate' => $total['applied'] > $total['auto_applied']
                    ? round(($total['undone'] - $total['auto_undone']) / ($total['applied'] - $total['auto_applied']), 4)
                    : null,
            ],
            'latencyMs' => [
                'avg' => $total['latency_count'] ? (int) round($total['latency_sum_ms'] / $total['latency_count']) : null,
                'p50' => $this->percentile($total['latency_buckets'], 0.50), 'p95' => $this->percentile($total['latency_buckets'], 0.95),
            ],
            'tokens' => ['input' => $total['input_tokens'], 'output' => $total['output_tokens'], 'cacheRead' => $total['cache_read_tokens'], 'cacheWrite' => $total['cache_write_tokens']],
            'cacheHitRate' => $this->hitRate($total),
            'selfCorrected' => $total['self_corrected'],
            'correctionSuccessRate' => $total['self_corrections'] > 0 ? round($total['self_corrected'] / $total['self_corrections'], 4) : null,
            'context' => [
                'avgTokens' => $total['input_count'] ? (int) round(($total['input_tokens'] + $total['cache_read_tokens'] + $total['cache_write_tokens']) / $total['input_count']) : null,
                'maxTokens' => $total['input_max'] > 0 ? $total['input_max'] : null, 'compactedRequests' => $total['compacted'],
            ],
            'tools' => ['calls' => $total['tool_calls'], 'byName' => $this->topTools($total['tools'])],
            'cost' => $cost($total),
            'byDay' => array_map(fn ($d, $t) => ['date' => $d, 'requests' => $t['requests'], 'applied' => $t['applied'], 'invalid' => $t['invalid'], 'inputTokens' => $t['input_tokens'], 'outputTokens' => $t['output_tokens'], 'cacheRead' => $t['cache_read_tokens'], 'cacheWrite' => $t['cache_write_tokens'], 'cacheHitRate' => $this->hitRate($t)], array_keys($byDay), $byDay),
            'byModel' => array_values(array_map(fn ($t) => ['provider' => $t['provider'], 'model' => $t['model'] === '' ? null : $t['model'], 'requests' => $t['requests']]
                + array_diff_key($this->rates($t), ['undoRate' => 1])
                + ['avgLatencyMs' => $t['latency_count'] ? (int) round($t['latency_sum_ms'] / $t['latency_count']) : null, 'inputTokens' => $t['input_tokens'], 'outputTokens' => $t['output_tokens'], 'cacheRead' => $t['cache_read_tokens'], 'cacheWrite' => $t['cache_write_tokens'], 'cacheHitRate' => $this->hitRate($t), 'cost' => $cost($t)], $byModel)),
            'byPromptVersion' => array_map(fn ($v, $t) => ['promptVersion' => $v === '' ? null : (string) $v, 'requests' => $t['requests']] + array_diff_key($this->rates($t), ['undoRate' => 1]), array_keys($byVersion), $byVersion),
            'topRejections' => array_slice($rejections, 0, 10),
        ];
    }

    /**
     * @param  array<string,mixed>  $t
     * @return array{applyRate:?float,undoRate:?float,invalidRate:?float}
     */
    private function rates(array $t): array
    {
        $ratio = fn (int $a, int $b) => $b > 0 ? round($a / $b, 4) : null;

        return ['applyRate' => $ratio($t['applied'], $t['proposals']), 'undoRate' => $ratio($t['undone'], $t['applied']), 'invalidRate' => $ratio($t['invalid'], $t['answered'])];
    }

    /**
     * Estimativa por faixa: devolve o limite superior da faixa em que o percentil cai (na última faixa, o limite inferior).
     *
     * @param  array<int,int>  $buckets
     */
    private function percentile(array $buckets, float $p): ?int
    {
        $n = array_sum($buckets);
        if ($n === 0) {
            return null;
        }
        $target = (int) ceil($p * $n);
        $seen = 0;
        foreach ($buckets as $i => $count) {
            $seen += $count;
            if ($seen >= $target) {
                return self::LATENCY_EDGES_MS[$i] ?? self::LATENCY_EDGES_MS[array_key_last(self::LATENCY_EDGES_MS)];
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $t
     * @param  array<string,mixed>  $config
     * @return array{amount:float,currency:string}|null
     */
    private function cost(array $t, array $config): ?array
    {
        $in = $config['inputPricePerMillion'] ?? null;
        $out = $config['outputPricePerMillion'] ?? null;
        if (! is_numeric($in) || ! is_numeric($out)) {
            return null;
        }

        $cacheRead = $config['cacheReadPricePerMillion'] ?? null;
        $cacheWrite = $config['cacheWritePricePerMillion'] ?? null;
        $cache = (is_numeric($cacheRead) ? $t['cache_read_tokens'] / 1_000_000 * (float) $cacheRead : 0.0) + (is_numeric($cacheWrite) ? $t['cache_write_tokens'] / 1_000_000 * (float) $cacheWrite : 0.0);

        return ['amount' => round($t['input_tokens'] / 1_000_000 * (float) $in + $t['output_tokens'] / 1_000_000 * (float) $out + $cache, 4), 'currency' => (string) ($config['currency'] ?? 'USD')];
    }
}
