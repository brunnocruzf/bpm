<?php

namespace App\Ai;

use App\Models\AiConversation as Conversation;

final class AiThreadHistory
{
    public const MAX_TURNS = 6;

    private const MAX_TEXT = 1000;

    private const DEFAULT_TOKENS = 4000;

    /** @return list<array<string,mixed>> */
    public static function before(Conversation $conversation): array
    {
        $rows = Conversation::where('thread_id', $conversation->thread_id ?? $conversation->id)
            ->where('definition_version_id', $conversation->definition_version_id)->where('user_id', $conversation->user_id)
            ->where('turn', '<', $conversation->turn)->where('expires_at', '>=', now())
            ->where('status', '!=', Conversation::PREPARING)
            ->orderByDesc('turn')->limit(self::MAX_TURNS)->get()->reverse();

        return self::messages($rows->map(fn (Conversation $row) => [
            'prompt' => $row->prompt, 'text' => $row->response_text, 'result' => self::result($row),
        ])->values()->all());
    }

    /**
     * @param  list<array{prompt:string,text?:?string,result?:string}>  $turns  turnos em ordem cronológica
     * @return list<array<string,mixed>>
     */
    public static function messages(array $turns): array
    {
        $messages = [];
        $budget = (int) config('bpm.ai.thread_max_tokens', self::DEFAULT_TOKENS);
        foreach (array_reverse(array_slice($turns, -self::MAX_TURNS)) as $turn) {
            $text = (string) ($turn['text'] ?? '');
            $result = $turn['result'] ?? 'Respondeu em texto.';
            if (config('bpm.ai.block_personal_data') && PersonalDataDetector::scan($turn['prompt']."\n".$text."\n".$result) !== []) {
                continue;
            }
            $candidate = [
                ['role' => 'user', 'content' => mb_substr($turn['prompt'], 0, self::MAX_TEXT)],
                ['role' => 'assistant', 'text' => trim(mb_substr($text, 0, self::MAX_TEXT)."\nResultado: ".mb_substr($result, 0, self::MAX_TEXT)), 'calls' => []],
                ...$messages,
            ];
            if (AiContextCompactor::tokens($candidate) > $budget) {
                break;
            }
            $messages = $candidate;
        }

        return $messages;
    }

    private static function result(Conversation $row): string
    {
        $items = (array) ($row->proposal['items'] ?? []);

        return match ($row->status) {
            Conversation::PROPOSAL => 'Propôs '.count($items).' itens (não aplicados).',
            Conversation::APPLIED => self::applied($row, $items),
            Conversation::DISCARDED => 'A pessoa descartou a proposta.',
            Conversation::STALE => 'A proposta ficou desatualizada e não foi aplicada.',
            Conversation::TEXT_ONLY => 'Respondeu em texto.',
            Conversation::CANCELLED => 'A pessoa cancelou o pedido.',
            default => 'O pedido terminou sem proposta.',
        };
    }

    /** @param array<array<string,mixed>> $items */
    private static function applied(Conversation $row, array $items): string
    {
        $selected = (array) ($row->applied['itemIds'] ?? []);
        $titles = array_column(array_filter($items, fn ($item) => $item['type'] !== 'text' && in_array($item['id'], $selected, true)), 'label');

        return 'Aplicou '.count($titles).' itens: '.implode(', ', $titles).'.';
    }
}
