<?php

namespace App\Ai\Providers;

use App\Ai\AiProviderException;

/**
 * Driver determinístico para testes e stack local: nenhuma chamada de rede. O pedido que contém `#mock:<estado>` força
 * o resultado; sem marca, devolve uma proposta de uma etapa de revisão do gestor com um campo de parecer.
 * Marcas tratadas aqui: text_only, unsupported, invalid, provider_unavailable (provider_error) e limit_reached (throttled).
 * `preparing` e `stale` são tratadas pelo serviço (ficam em andamento / nascem desatualizadas).
 */
final class MockProvider implements AiProvider
{
    public const STATES = ['preparing', 'text_only', 'proposal', 'stale', 'unsupported', 'invalid', 'provider_unavailable', 'limit_reached'];

    /** Além dos estados: `#mock:edit` propõe renomear o primeiro campo existente e a primeira tarefa. */
    public const MARKERS = [...self::STATES, 'edit'];

    public static function marker(string $prompt): ?string
    {
        return preg_match('/#mock:([a-z_]+)/i', $prompt, $m) && in_array(strtolower($m[1]), self::MARKERS, true) ? strtolower($m[1]) : null;
    }

    public function complete(string $prompt, array $context, ?array $previous = null): array
    {
        switch (self::marker($prompt)) {
            case 'provider_unavailable':
                throw new AiProviderException('provider_error', 'O provedor simulado está indisponível.');
            case 'limit_reached':
                throw new AiProviderException('throttled', 'O provedor simulado atingiu o limite.');
            case 'edit':
                $operations = [];
                foreach ($context['stages'] ?? [] as $stage) {
                    if (($stage['type'] ?? null) !== 'user_task') {
                        continue;
                    }
                    if ($stage['fields'] !== [] && ! array_filter($operations, fn ($o) => $o['op'] === 'update_form_field')) {
                        $operations[] = ['op' => 'update_form_field', 'stage' => $stage['key'], 'key' => $stage['fields'][0]['key'], 'label' => $stage['fields'][0]['label'].' (revisado)'];
                    }
                    if (! array_filter($operations, fn ($o) => $o['op'] === 'rename_stage')) {
                        $operations[] = ['op' => 'rename_stage', 'stage' => $stage['key'], 'name' => $stage['name'].' (revisada)'];
                    }
                }

                return ['text' => 'Proponho ajustar o rótulo de um campo e o nome de uma etapa. A chave do campo não muda.', 'operations' => $operations];
            case 'text_only':
                return ['text' => 'Para isso é preciso saber qual é o critério. Me diga qual campo do formulário decide o caminho e eu proponho as rotas.', 'operations' => []];
            case 'unsupported':
                return ['text' => 'Criar grupos, publicar o fluxo e mexer em integrações está fora do que o agente faz. Posso ajudar com etapas, rotas, condições, quem executa e campos.', 'operations' => [], 'unsupported' => true];
            case 'invalid':
                return ['text' => 'Proposta simulada com referência inexistente.', 'operations' => [
                    ['op' => 'add_form_field', 'stage' => 'etapa_inexistente', 'field' => ['key' => 'parecer', 'label' => 'Parecer', 'type' => 'textarea', 'required' => true]],
                ]];
        }

        $after = null;
        foreach ($context['stages'] ?? [] as $stage) {
            if (($stage['type'] ?? null) !== 'end') {
                $after = $stage['key'];
            }
        }
        $name = $previous ? 'Revisão do gestor (ajustada)' : 'Revisão do gestor';
        $operations = [
            ['op' => 'add_stage', 'ref' => 'new:1', 'name' => $name, 'type' => 'user_task', 'after' => $after, 'assignment' => ['mode' => 'requester_manager']],
            ['op' => 'add_form_field', 'stage' => 'new:1', 'field' => ['key' => 'parecer_gestor', 'label' => 'Parecer do gestor', 'type' => 'textarea', 'required' => true]],
        ];
        if (! $previous) {
            $operations[] = ['op' => 'note', 'text' => 'Depois de aplicar, revise o prazo e o aviso por e-mail da nova etapa.'];
        }

        return ['text' => 'Proponho uma etapa de revisão do gestor com um campo de parecer obrigatório.', 'operations' => $operations];
    }

    public function ping(): void {}
}
