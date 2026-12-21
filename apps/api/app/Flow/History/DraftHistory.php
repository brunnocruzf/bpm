<?php

namespace App\Flow\History;

use App\Flow\StageService;
use App\FlowDoc\FlowDocDiff;
use App\Models\DefinitionVersionEvent as Event;
use App\Models\FlowDocElement;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Histórico do rascunho (ADR-0024, fase B). Toda alteração grava um evento na mesma transação, com o antes e o depois
 * só do que mudou. Desfazer, refazer e voltar a um ponto são eventos novos: nunca se apaga nada.
 */
class DraftHistory
{
    public function __construct(
        private readonly DraftStateApplier $applier,
        private readonly StageService $stages,
        private readonly HistoryReader $reader,
    ) {}

    /**
     * Executa uma alteração do rascunho e grava o evento dela. Se nada mudou, não grava.
     *
     * @template T
     *
     * @param  callable():T  $mutation
     * @return T
     */
    public function capture(ProcessDefinitionVersion $version, User $user, string $area, string $kind, callable $mutation, ?string $summary = null, ?array $context = null): mixed
    {
        return DB::transaction(function () use ($version, $user, $area, $kind, $mutation, $summary, $context) {
            $this->lock($version);
            $before = DraftSnapshot::take($version);
            $result = $mutation();
            $after = DraftSnapshot::take($version);
            [$b, $a] = DraftSnapshot::diff($before, $after);
            if (($b !== [] || $a !== []) && $kind === 'doc_saved') {
                $this->insertDocChanges($version, $user, $before, $after, $b, $a);

                return $result;
            }
            if (($b !== [] || $a !== []) && $kind === 'form_saved' && $this->mergeFormSave($version, $user, $before, $after, $b, $a)) {
                return $result;
            }
            if ($b !== [] || $a !== []) {
                [$key, $label] = HistoryText::target($kind, $before, $after);
                $this->insert($version, $user, $area, $kind, $summary ?? HistoryText::summarize($kind, $before, $after), $key, $label, array_keys($a + $b), $b, $a, null, $context);
            }

            return $result;
        });
    }

    /**
     * Salvamento automático: salvamentos seguidos da mesma pessoa no mesmo formulário, dentro da janela
     * (`bpm.drafts.form_merge_minutes`), viram uma entrada só, com o antes do primeiro e o depois e a hora do último.
     * Só funde com a última entrada do rascunho: qualquer coisa no meio (outra área, outra pessoa, desfazer, voltar,
     * assumir ou liberar a edição) separa. Se o resultado voltar ao estado de antes, a entrada fundida sai do histórico.
     *
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     * @param  array<string,mixed>  $b
     * @param  array<string,mixed>  $a
     */
    private function mergeFormSave(ProcessDefinitionVersion $version, User $user, array $before, array $after, array $b, array $a): bool
    {
        $minutes = (int) config('bpm.drafts.form_merge_minutes', 10);
        if ($minutes <= 0) {
            return false;
        }
        $last = Event::where('definition_version_id', $version->id)->orderByDesc('seq')->lockForUpdate()->first();
        $touches = array_keys($a + $b);
        if (! $last || $last->kind !== 'form_saved' || $last->user_id !== $user->id || $last->undone_by_event_id !== null
            || $last->at->lt(now()->subMinutes($minutes)) || $last->touches !== $touches) {
            return false;
        }
        // antes da primeira gravação da série, para as chaves que ela já tinha; o resto vem do retrato atual
        $firstBefore = array_replace($before, (array) $last->before);
        [$mb, $ma] = DraftSnapshot::diff($firstBefore, $after);
        if ($mb === [] && $ma === []) {
            $last->delete();

            return true;
        }
        [$key, $label] = HistoryText::target('form_saved', $firstBefore, $after);
        $last->forceFill([
            'at' => now(), 'summary' => HistoryText::summarize('form_saved', $firstBefore, $after), 'target_key' => $key,
            'target_label' => $label ? mb_substr($label, 0, 200) : null, 'touches' => array_keys($ma + $mb), 'before' => $mb, 'after' => $ma,
        ])->save();

        return true;
    }

    /**
     * Um salvamento do N37 vira um evento por entidade: desenho, documentação do fluxo e cada elemento.
     * A fusão de dez minutos vale por entidade e só com a última entrada, como no formulário.
     *
     * @param  array<string,mixed>  $before
     * @param  array<string,mixed>  $after
     * @param  array<string,mixed>  $b
     * @param  array<string,mixed>  $a
     */
    private function insertDocChanges(ProcessDefinitionVersion $version, User $user, array $before, array $after, array $b, array $a): void
    {
        $labels = FlowDocElement::where('catalog_id', $version->catalog_id)->get()->mapWithKeys(fn (FlowDocElement $row) => [
            $row->element_id => ($row->meta['name'] ?? '') !== '' ? $row->meta['name'] : $row->element_id,
        ])->all();
        foreach (array_keys($a + $b) as $key) {
            if ($key === 'diagram') {
                $this->saveDocEntity($version, $user, $before, $after, $key, Event::AREA_DIAGRAM, 'doc_diagram_saved', null, 'o diagrama');
            } elseif ($key === 'flowdoc') {
                $this->saveDocEntity($version, $user, $before, $after, $key, Event::AREA_DOC, 'doc_profile_saved', null, 'a documentação do fluxo');
            } elseif (str_starts_with($key, 'element:')) {
                $id = substr($key, 8);
                $this->saveDocEntity($version, $user, $before, $after, $key, Event::AREA_ELEMENTS, 'doc_element_saved', $id, $labels[$id] ?? $id);
            }
        }
    }

    /** @param array<string,mixed> $before @param array<string,mixed> $after */
    private function saveDocEntity(ProcessDefinitionVersion $version, User $user, array $before, array $after, string $key, string $area, string $kind, ?string $targetKey, string $targetLabel): void
    {
        $minutes = (int) config('bpm.drafts.form_merge_minutes', 10);
        $last = Event::where('definition_version_id', $version->id)->orderByDesc('seq')->lockForUpdate()->first();
        if ($minutes > 0 && $last && $last->kind === $kind && $last->user_id === $user->id && $last->target_key === $targetKey
            && $last->undone_by_event_id === null && $last->at->gte(now()->subMinutes($minutes)) && $last->touches === [$key]) {
            $firstBefore = array_replace($before, (array) $last->before);
            [$mb, $ma] = DraftSnapshot::diff($firstBefore, $after);
            if ($mb === [] && $ma === []) {
                $last->delete();

                return;
            }
            $last->forceFill([
                'at' => now(),
                'summary' => $this->docSummary($kind, $targetLabel, $firstBefore, $after),
                'target_label' => mb_substr($targetLabel, 0, 200),
                'touches' => array_keys($ma + $mb),
                'before' => [$key => $mb[$key] ?? null],
                'after' => [$key => $ma[$key] ?? null],
            ])->save();

            return;
        }
        $this->insert($version, $user, $area, $kind, $this->docSummary($kind, $targetLabel, $before, $after), $targetKey, $targetLabel,
            [$key], [$key => $before[$key] ?? null], [$key => $after[$key] ?? null]);
    }

    /** @param array<string,mixed> $before @param array<string,mixed> $after */
    private function docSummary(string $kind, string $label, array $before, array $after): string
    {
        if ($kind === 'doc_profile_saved') {
            return 'Alterou a documentação do fluxo.';
        }
        if ($kind === 'doc_element_saved') {
            $key = null;
            foreach (array_keys($after + $before) as $candidate) {
                if (str_starts_with((string) $candidate, 'element:')) {
                    $key = $candidate;
                    break;
                }
            }
            if ($key === null) {
                return 'Alterou a documentação do elemento '.$label.'.';
            }
            $new = $after[$key] ?? null;
            $old = $before[$key] ?? null;
            if ($old === null && $new !== null) {
                return 'Documentou o elemento '.$label.'.';
            }
            if ($new === null) {
                return 'Removeu a documentação do elemento '.$label.'.';
            }

            return 'Alterou a documentação do elemento '.$label.'.';
        }
        $diff = FlowDocDiff::xml((string) $before['diagram'], (string) $after['diagram']);
        if ($diff['layoutOnly']) {
            return 'Reorganizou a posição dos elementos no diagrama.';
        }
        $counts = array_count_values(array_column($diff['elements'], 'change'));
        $parts = [];
        $verbs = ['added' => ['adicionou', 'elemento', 'elementos'], 'removed' => ['removeu', 'elemento', 'elementos'], 'renamed' => ['renomeou', 'elemento', 'elementos'],
            'retyped' => ['mudou o tipo de', 'elemento', 'elementos'], 'linked' => ['criou', 'ligação', 'ligações'], 'unlinked' => ['removeu', 'ligação', 'ligações']];
        foreach ($verbs as $change => [$verb, $one, $many]) {
            $n = $counts[$change] ?? 0;
            if ($n > 0) {
                $parts[] = $verb.' '.$n.' '.($n === 1 ? $one : $many);
            }
        }
        if ($diff['moved'] > 0) {
            $parts[] = 'reorganizou a posição';
        }

        return 'Alterou o diagrama'.($parts ? ': '.implode(', ', $parts).'.' : '.');
    }

    /** Registro informativo (edição assumida/liberada, rascunho criado): não muda o estado e não se desfaz. */
    public function note(ProcessDefinitionVersion $version, ?User $user, string $kind, string $summary): Event
    {
        return DB::transaction(fn () => $this->insert($version, $user, Event::AREA_EDIT, $kind, $summary, null, null, [], null, null));
    }

    /** Desfaz uma alteração (ou refaz, quando o alvo é um desfazer). Nunca apaga: grava um evento novo. */
    public function undo(ProcessDefinitionVersion $version, User $user, string $eventId): Event
    {
        return DB::transaction(function () use ($version, $user, $eventId) {
            $this->lock($version);
            $target = Event::where('definition_version_id', $version->id)->whereKey($eventId)->first() ?? throw ApiProblem::notFound('Alteração não encontrada.');
            $events = $this->reader->light($version);
            $this->assertUndoable($version, $target, $events);

            $current = DraftSnapshot::take($version);
            if (! DraftSnapshot::matches($current, (array) $target->after)) {
                throw $this->conflict($target, null);
            }
            $this->applier->apply($version, (array) $target->before);
            $this->stages->touch($version, $user);
            [$b, $a] = DraftSnapshot::diff($current, DraftSnapshot::take($version));

            $redo = in_array($target->kind, ['undo'], true);
            $original = $redo && $target->reverts_event_id ? ($events->firstWhere('id', $target->reverts_event_id)->summary) : $target->summary;
            $summary = ($redo ? 'Refez a alteração: ' : 'Desfez a alteração: ').self::lowerFirst($original);
            $revertsArea = $target->area === Event::AREA_HISTORY ? ($target->context['revertsArea'] ?? null) : $target->area;
            $event = $this->insert($version, $user, Event::AREA_HISTORY, $redo ? 'redo' : 'undo', $summary, $target->target_key, $target->target_label,
                array_keys($a + $b), $b, $a, $target->id, ['revertsArea' => $revertsArea]);
            $this->recompute($version);
            AuditLogger::record('draft.change_undone', 'process_definition_version', $version->id, ['event' => $target->id, 'summary' => $target->summary, 'redo' => $redo],
                null, $user, context: self::context($version));

            return $event->fresh();
        });
    }

    /** Volta o rascunho ao estado logo depois do evento `$pointId`: desfaz o que veio depois, numa transação só. */
    public function restore(ProcessDefinitionVersion $version, User $user, string $pointId): Event
    {
        return DB::transaction(function () use ($version, $user, $pointId) {
            $this->lock($version);
            if (! $version->isDraft()) {
                throw ApiProblem::conflict('Versões publicadas são imutáveis. Crie uma nova versão para editar.', 'version_not_draft');
            }
            $point = Event::where('definition_version_id', $version->id)->whereKey($pointId)->first() ?? throw ApiProblem::notFound('Ponto do histórico não encontrado.');
            $active = $this->reader->activeAfter($version, $point);
            if ($active->isEmpty()) {
                throw ApiProblem::conflict('O rascunho já está nesse ponto: não há alterações depois dele.', 'nothing_to_restore');
            }
            $current = DraftSnapshot::take($version);
            // desfaz, em ordem inversa, tudo o que mudou o estado depois do ponto (inclusive desfazer/refazer já feitos)
            $later = Event::where('definition_version_id', $version->id)->where('seq', '>', $point->seq)->orderByDesc('seq')->get()->filter(fn (Event $e) => $e->changesState());
            foreach ($later as $e) {
                $this->applier->apply($version, (array) $e->before);
            }
            $this->stages->touch($version, $user);
            [$b, $a] = DraftSnapshot::diff($current, DraftSnapshot::take($version));

            $n = $active->count();
            $event = $this->insert($version, $user, Event::AREA_HISTORY, 'restore', 'Voltou o rascunho ao estado e desfez '.$n.' '.($n === 1 ? 'alteração' : 'alterações').'.',
                null, null, array_keys($a + $b), $b, $a, null, ['restoredTo' => $point->id, 'revertedIds' => $active->pluck('id')->all()]);
            $this->recompute($version);
            AuditLogger::record('draft.restored_to_point', 'process_definition_version', $version->id, ['point' => $point->id, 'reverted' => $n],
                null, $user, context: self::context($version));

            return $event->fresh();
        });
    }

    /**
     * @param  list<string>  $touches
     * @param  array<string,mixed>|null  $before
     * @param  array<string,mixed>|null  $after
     * @param  array<string,mixed>|null  $context
     */
    private function insert(ProcessDefinitionVersion $version, ?User $user, string $area, string $kind, string $summary, ?string $targetKey, ?string $targetLabel,
        array $touches, ?array $before, ?array $after, ?string $reverts = null, ?array $context = null): Event
    {
        $this->lock($version);

        return Event::create([
            'definition_version_id' => $version->id,
            'seq' => (int) Event::where('definition_version_id', $version->id)->max('seq') + 1,
            'at' => now(), 'user_id' => $user?->id, 'area' => $area, 'kind' => $kind, 'summary' => $summary,
            'target_key' => $targetKey, 'target_label' => $targetLabel ? mb_substr($targetLabel, 0, 200) : null,
            'touches' => $touches, 'before' => $before, 'after' => $after, 'reverts_event_id' => $reverts, 'context' => $context,
        ]);
    }

    private function lock(ProcessDefinitionVersion $version): void
    {
        ProcessDefinitionVersion::whereKey($version->id)->lockForUpdate()->first();
    }

    private function assertUndoable(ProcessDefinitionVersion $version, Event $target, Collection $events): void
    {
        if (! $version->isDraft()) {
            throw ApiProblem::conflict('Versões publicadas são imutáveis. Crie uma nova versão para editar.', 'version_not_draft');
        }
        if (! HistoryReader::undoable($target)) {
            throw ApiProblem::conflict('Esta entrada do histórico é só um registro; não há o que desfazer.', 'not_undoable');
        }
        if ($target->undone_by_event_id !== null) {
            throw ApiProblem::conflict('Esta alteração já foi desfeita.', 'already_undone');
        }
        if ($blocker = $this->reader->blocker($target, $events)) {
            throw $this->conflict($target, $blocker);
        }
    }

    private function conflict(Event $target, ?Event $blocker): ApiProblem
    {
        $who = $blocker ? ($this->reader->userRef($blocker->user_id)['name']) : null;
        $alvo = $target->target_label ?: 'o rascunho';
        $detail = 'Não dá para desfazer só esta alteração: o que ela mudou ('.$alvo.') foi alterado depois'.($who ? ', por '.$who : '').'. Desfaça primeiro essa alteração.';

        return ApiProblem::conflict($detail, 'undo_conflict', ['blockedBy' => $blocker ? [
            'id' => $blocker->id, 'at' => $blocker->at->toIso8601String(), 'user' => $this->reader->userRef($blocker->user_id), 'summary' => $blocker->summary,
        ] : null]);
    }

    /**
     * Refaz o campo `undone_by_event_id` de toda a versão: uma alteração está desfeita quando um desfazer ativo a reverte
     * (ou um "voltar a um ponto" a listou). Um desfazer desfeito (refazer) volta a deixar a alteração ativa.
     */
    private function recompute(ProcessDefinitionVersion $version): void
    {
        $events = Event::where('definition_version_id', $version->id)->orderByDesc('seq')->get(['id', 'seq', 'kind', 'area', 'reverts_event_id', 'undone_by_event_id', 'context']);
        $reverting = [];
        foreach ($events as $e) {
            if ($e->reverts_event_id && in_array($e->kind, ['undo', 'redo'], true)) {
                $reverting[$e->reverts_event_id][] = $e->id;
            }
            foreach ((array) ($e->context['revertedIds'] ?? []) as $id) {
                $reverting[$id][] = $e->id;
            }
        }
        $undoneBy = [];
        foreach ($events as $e) { // do mais novo ao mais antigo: quem reverte vem sempre depois
            $undoneBy[$e->id] = null;
            foreach ($reverting[$e->id] ?? [] as $by) {
                if (($undoneBy[$by] ?? null) === null) {
                    $undoneBy[$e->id] = $by;
                    break;
                }
            }
            if ($e->undone_by_event_id !== $undoneBy[$e->id]) {
                Event::whereKey($e->id)->update(['undone_by_event_id' => $undoneBy[$e->id]]);
            }
        }
    }

    private static function lowerFirst(string $text): string
    {
        return mb_strtolower(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /** @return array<string,mixed> */
    private static function context(ProcessDefinitionVersion $version): array
    {
        return ['flow_key' => $version->catalog->key ?? null, 'object_name' => $version->catalog->name ?? null, 'definition_version' => $version->version];
    }
}
