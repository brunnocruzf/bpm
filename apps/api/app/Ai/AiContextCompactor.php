<?php

namespace App\Ai;

/**
 * Compacta a definição do rascunho que vai ao provedor (ADR-0030, B13), sem perder o que importa para o pedido.
 *
 * O servidor valida a resposta contra o contexto **completo**; só o que é enviado ao provedor é compactado. Rotas e grupos nunca saem
 * (são pequenos e essenciais). Níveis, do mais leve ao mais pesado, até caber em `bpm.ai.context_budget_tokens`:
 *  1. etapas fora do alvo (o `focus`, as vizinhas até 2 saltos e as citadas pelo nome no pedido) viram uma linha
 *     `{key, name, type, group, fieldCount, hasCondition, compact: true}`;
 *  2. campos das vizinhas (que não são o foco nem citadas) viram `{key, label, type}`;
 *  3. cortam-se descrições, textos de exemplo e opções acima de 10 itens;
 *  4. não coube: {@see AiContextTooLarge}.
 * O foco e as etapas citadas ficam completos em todos os níveis. Tokens são estimados por caracteres (÷ {@see self::CHARS_PER_TOKEN}).
 */
final class AiContextCompactor
{
    /** Caracteres por token, para a estimativa (JSON em português com chaves e nomes técnicos); conferido contra o `usage` real nos testes. */
    public const CHARS_PER_TOKEN = 3.5;

    private const NEIGHBOR_HOPS = 2;

    public static function tokens(mixed $value): int
    {
        return (int) ceil(strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) / self::CHARS_PER_TOKEN);
    }

    /**
     * @param  array<string,mixed>  $context  contexto completo (AiContextBuilder::build)
     * @param  string|list<string>|null  $focus  chaves das etapas em foco
     * @return array{context:array<string,mixed>, compacted:bool}
     *
     * @throws AiContextTooLarge
     */
    public function compact(array $context, string $prompt, string|array|null $focus = null, ?int $budget = null): array
    {
        $budget ??= (int) config('bpm.ai.context_budget_tokens', 30000);
        if (self::tokens($context) <= $budget) {
            return ['context' => $context, 'compacted' => false];
        }
        [$focusKeys, $near, $cited] = $this->targets($context, $prompt, $focus);
        $detailed = array_values(array_unique([...$focusKeys, ...$cited]));
        $targets = array_values(array_unique([...$detailed, ...$near]));

        $level = $this->summarizeOutside($context, $targets);
        foreach ([fn (array $c) => $c, fn (array $c) => $this->shrinkNeighbors($c, $detailed, $near), fn (array $c) => $this->dropTexts($this->shrinkNeighbors($c, $detailed, $near), $detailed)] as $step) {
            $candidate = $this->flag($step($level));
            if (self::tokens($candidate) <= $budget) {
                return ['context' => $candidate, 'compacted' => true];
            }
        }

        throw new AiContextTooLarge('O fluxo é grande demais para um único pedido.');
    }

    /**
     * @param  array<string,mixed>  $context
     * @param  string|list<string>|null  $focus
     * @return array{0:list<string>,1:list<string>,2:list<string>} foco, vizinhas (até 2 saltos, sem o foco) e citadas pelo nome
     */
    private function targets(array $context, string $prompt, string|array|null $focus): array
    {
        $keys = array_column((array) $context['stages'], 'key');
        $focusKeys = array_values(array_intersect($keys, (array) $focus));
        $near = [];
        if ($focusKeys !== []) {
            $adjacent = [];
            foreach ((array) ($context['routes'] ?? []) as $r) {
                if (is_string($r['from'] ?? null) && is_string($r['to'] ?? null)) {
                    $adjacent[$r['from']][] = $r['to'];
                    $adjacent[$r['to']][] = $r['from'];
                }
            }
            $frontier = $focusKeys;
            $seen = array_fill_keys($focusKeys, true);
            for ($hop = 0; $hop < self::NEIGHBOR_HOPS; $hop++) {
                $next = [];
                foreach ($frontier as $k) {
                    foreach ($adjacent[$k] ?? [] as $n) {
                        if (! isset($seen[$n])) {
                            $seen[$n] = true;
                            $near[] = $n;
                            $next[] = $n;
                        }
                    }
                }
                $frontier = $next;
            }
        }
        $text = mb_strtolower($prompt);
        $cited = [];
        foreach ((array) $context['stages'] as $s) {
            $name = mb_strtolower((string) ($s['name'] ?? ''));
            if (($name !== '' && mb_strlen($name) >= 3 && str_contains($text, $name)) || (mb_strlen((string) $s['key']) >= 3 && preg_match('/(?<![a-z0-9_])'.preg_quote((string) $s['key'], '/').'(?![a-z0-9_])/i', $prompt) === 1)) {
                $cited[] = (string) $s['key'];
            }
        }

        return [$focusKeys, $near, $cited];
    }

    /**
     * @param  array<string,mixed>  $context
     * @param  list<string>  $targets
     * @return array<string,mixed>
     */
    private function summarizeOutside(array $context, array $targets): array
    {
        $withCondition = [];
        foreach ((array) ($context['routes'] ?? []) as $r) {
            if (! empty($r['condition']) && is_string($r['from'] ?? null)) {
                $withCondition[$r['from']] = true;
            }
        }
        foreach ($context['stages'] as $n => $s) {
            if (in_array($s['key'], $targets, true)) {
                continue;
            }
            $context['stages'][$n] = [
                'key' => $s['key'], 'name' => $s['name'], 'type' => $s['type'], 'group' => $s['group'] ?? null,
                'fieldCount' => count((array) ($s['fields'] ?? [])), 'hasCondition' => isset($withCondition[$s['key']]), 'compact' => true,
            ];
        }

        return $context;
    }

    /**
     * @param  array<string,mixed>  $context
     * @param  list<string>  $detailed
     * @param  list<string>  $near
     * @return array<string,mixed>
     */
    private function shrinkNeighbors(array $context, array $detailed, array $near): array
    {
        foreach ($context['stages'] as $n => $s) {
            if (! empty($s['compact']) || in_array($s['key'], $detailed, true) || ! in_array($s['key'], $near, true)) {
                continue;
            }
            $context['stages'][$n]['fields'] = array_map(fn ($f) => ['key' => $f['key'], 'label' => $f['label'], 'type' => $f['type']], (array) ($s['fields'] ?? []));
        }

        return $context;
    }

    /**
     * Corta descrições e textos de exemplo (de etapas e campos, menos do foco e das citadas) e limita opções a 10 itens.
     *
     * @param  array<string,mixed>  $context
     * @param  list<string>  $detailed
     * @return array<string,mixed>
     */
    private function dropTexts(array $context, array $detailed): array
    {
        // o resultado do validador também pesa: no último nível ficam só os 10 primeiros problemas (erros primeiro)
        if (isset($context['validation']['problems']) && count($context['validation']['problems']) > 10) {
            $context['validation']['total'] ??= count($context['validation']['problems']);
            $context['validation']['truncated'] = true;
            $context['validation']['problems'] = array_slice($context['validation']['problems'], 0, 10);
        }
        // fluxos que podem ser chamados (B14): ficam as chaves e a obrigatoriedade das entradas, sem os rótulos
        if (isset($context['callableFlows']) && is_array($context['callableFlows'])) {
            $context['callableFlows'] = array_map(fn ($f) => [
                'key' => $f['key'], 'name' => $f['name'], 'version' => $f['version'] ?? null,
                'inputs' => array_map(fn ($i) => ['key' => $i['key'], 'required' => (bool) ($i['required'] ?? false)], (array) ($f['inputs'] ?? [])),
                'outputs' => array_column((array) ($f['outputs'] ?? []), 'key'),
            ], $context['callableFlows']);
        }

        foreach ($context['stages'] as $n => $s) {
            if (! empty($s['compact']) || in_array($s['key'], $detailed, true)) {
                continue; // o foco e as citadas nunca perdem texto
            }
            unset($context['stages'][$n]['description']);
            $context['stages'][$n]['fields'] = array_map(function ($f) {
                unset($f['description'], $f['placeholder']);
                if (isset($f['options']) && count($f['options']) > 10) {
                    $f['options'] = array_slice($f['options'], 0, 10);
                    $f['optionsTruncated'] = true;
                }

                return $f;
            }, (array) ($s['fields'] ?? []));
        }

        return $context;
    }

    /**
     * @param  array<string,mixed>  $context
     * @return array<string,mixed>
     */
    private function flag(array $context): array
    {
        $summarized = count(array_filter((array) $context['stages'], fn ($s) => ! empty($s['compact'])));
        $context['contextTruncated'] = true;
        $context['contextNote'] = $summarized > 0
            ? "Há $summarized etapas resumidas (compact: true); use get_stage para o detalhe antes de propor mudança nelas."
            : 'O contexto foi reduzido (campos distantes sem descrição); use get_stage para o detalhe.';

        return $context;
    }
}
