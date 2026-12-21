<?php

namespace App\Flow\History;

use App\Flow\DraftEditLocks;
use App\Models\DefinitionVersionEvent as Event;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Leitura do histórico do rascunho: lista, detalhe, estado dos botões Desfazer/Refazer e prévia de "voltar a um ponto". */
class HistoryReader
{
    private const LIGHT = ['id', 'definition_version_id', 'seq', 'at', 'user_id', 'area', 'kind', 'target_key', 'target_label', 'summary', 'touches', 'reverts_event_id', 'undone_by_event_id', 'context'];

    private const UNDO_AREAS = ['stages' => Event::AREA_STAGE, 'forms' => Event::AREA_FORM, 'diagram' => Event::AREA_DIAGRAM];

    private const DOC_UNDO_AREAS = ['diagram' => Event::AREA_DIAGRAM, 'doc' => Event::AREA_DOC, 'elems' => Event::AREA_ELEMENTS];

    /** @var array<string,array<string,mixed>> */
    private array $userRefs = [];

    public function __construct(private readonly DraftEditLocks $locks) {}

    /** Todos os eventos da versão, sem os retratos antes/depois, em ordem de sequência. */
    public function light(ProcessDefinitionVersion $version): Collection
    {
        return Event::where('definition_version_id', $version->id)->orderBy('seq')->get(self::LIGHT);
    }

    /** O evento é de um tipo que Desfazer entende (alteração ou desfazer/refazer, para refazer). */
    public static function undoable(Event $e): bool
    {
        return in_array($e->area, Event::CHANGE_AREAS, true) || ($e->area === Event::AREA_HISTORY && in_array($e->kind, ['undo', 'redo'], true));
    }

    /** A alteração posterior, ainda ativa, que mexe nas mesmas chaves (a mais recente: é a que se desfaz primeiro). */
    public function blocker(Event $target, Collection $events): ?Event
    {
        return $events->filter(fn (Event $o) => $o->seq > $target->seq && in_array($o->area, Event::CHANGE_AREAS, true) && $o->undone_by_event_id === null
            && array_intersect((array) $target->touches, (array) $o->touches) !== [])->sortByDesc('seq')->first();
    }

    /** @return array<string,mixed> */
    public function userRef(?string $userId): array
    {
        if ($userId === null) {
            return ['id' => null, 'name' => 'Usuário removido', 'photo' => null];
        }

        return $this->userRefs[$userId] ??= ($user = User::find($userId)) ? $this->locks->userRef($user) : ['id' => $userId, 'name' => 'Usuário removido', 'photo' => null];
    }

    /** @return array<string,mixed> */
    public function item(Event $e, Collection $events, bool $draft): array
    {
        $byId = $events->keyBy('id');
        [$can, $reason] = $this->canUndo($e, $events, $draft);
        $undoing = $e->undone_by_event_id ? $byId->get($e->undone_by_event_id) : null;
        $reverted = $e->reverts_event_id ? $byId->get($e->reverts_event_id) : null;
        $point = ($e->context['restoredTo'] ?? null) ? $byId->get($e->context['restoredTo']) : null;

        return [
            'id' => $e->id, 'seq' => $e->seq, 'at' => $e->at->toIso8601String(), 'user' => $this->userRef($e->user_id),
            'area' => $e->area, 'kind' => $e->kind, 'summary' => $e->summary, 'targetKey' => $e->target_key, 'targetLabel' => $e->target_label,
            'undone' => $e->undone_by_event_id !== null,
            'undoneBy' => $undoing ? ['eventId' => $undoing->id, 'at' => $undoing->at->toIso8601String(), 'user' => $this->userRef($undoing->user_id)] : null,
            'revertsEventId' => $e->reverts_event_id,
            'reverts' => $reverted ? ['id' => $reverted->id, 'at' => $reverted->at->toIso8601String()] : null,
            'restoredTo' => $point ? ['id' => $point->id, 'at' => $point->at->toIso8601String()] : null,
            'canUndo' => $can, 'cannotUndoReason' => $reason,
            'origin' => $e->area === Event::AREA_AGENT ? 'agent' : 'user',
            'agent' => $e->area === Event::AREA_AGENT ? ($e->context['agent'] ?? null) : null,
        ];
    }

    /** @return array{0:bool,1:?string} */
    private function canUndo(Event $e, Collection $events, bool $draft): array
    {
        if ($e->area === Event::AREA_HISTORY && $e->kind === 'restore') {
            return [false, 'Voltar a um ponto não se desfaz. Se não era isso, volte a outro ponto do histórico.'];
        }
        if (! self::undoable($e)) {
            return [false, 'Esta entrada é só um registro; não há o que desfazer.'];
        }
        if (! $draft) {
            return [false, 'O rascunho já foi publicado e não pode mais ser alterado.'];
        }
        if ($e->undone_by_event_id !== null) {
            return [false, 'Esta alteração já foi desfeita.'];
        }
        if ($blocker = $this->blocker($e, $events)) {
            return [false, 'O que ela mudou foi alterado depois, por '.($this->userRef($blocker->user_id)['name']).'. Desfaça primeiro essa alteração.'];
        }

        return [true, null];
    }

    /**
     * @param  array{area?:?string,userId?:?string,from?:?string,to?:?string,q?:?string,limit?:?int,cursor?:?string}  $filters
     * @return array<string,mixed>
     */
    public function page(ProcessDefinitionVersion $version, array $filters): array
    {
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 30)));
        $query = Event::where('definition_version_id', $version->id)
            ->when($filters['area'] ?? null, fn ($q, $v) => $q->where('area', $v))
            ->when($filters['userId'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('at', '<=', Carbon::parse($v)->endOfDay()))
            ->when(trim((string) ($filters['q'] ?? '')) !== '', fn ($q) => $q->where('summary', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], trim((string) $filters['q'])).'%'));
        $total = (clone $query)->count();
        $changeCount = (clone $query)->where('area', '!=', Event::AREA_EDIT)->count();
        $rows = $query->when($filters['cursor'] ?? null, fn ($q, $v) => $q->where('seq', '<', (int) $v))->orderByDesc('seq')->limit($limit + 1)->get(self::LIGHT);
        $next = $rows->count() > $limit ? (string) $rows[$limit - 1]->seq : null;
        $events = $this->light($version);
        $draft = $version->isDraft();

        return [
            'items' => $rows->take($limit)->map(fn (Event $e) => $this->item($e, $events, $draft))->values()->all(),
            'nextCursor' => $next, 'total' => $total, 'changeCount' => $changeCount, 'draftCreatedAt' => $version->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    public function detail(ProcessDefinitionVersion $version, Event $event): array
    {
        $events = $this->light($version);
        $before = (array) ($event->before ?? []);
        $after = (array) ($event->after ?? []);
        $key = $event->target_key;
        $stage = $key ? (($after['stage:'.$key] ?? $before['stage:'.$key] ?? null)['name'] ?? $version->stages()->where('stage_key', $key)->value('name')) : null;
        $form = null;
        foreach ($after + $before as $k => $v) {
            if (str_starts_with((string) $k, 'form:') && $v && $v['stageKey'] === $key) {
                $form = $v['title'];
            }
        }
        $form ??= $key ? $version->forms()->whereHas('stage', fn ($q) => $q->where('stage_key', $key))->value('title') : null;

        return [
            'event' => $this->item($event, $events, $version->isDraft()),
            'context' => ['stageName' => $stage, 'formTitle' => $form],
            'changes' => HistoryText::changes($before, $after),
            'laterChanges' => $events->filter(fn (Event $o) => $o->seq > $event->seq && in_array($o->area, Event::CHANGE_AREAS, true) && $o->undone_by_event_id === null
                && array_intersect((array) $event->touches, (array) $o->touches) !== [])->take(20)
                ->map(fn (Event $o) => ['id' => $o->id, 'at' => $o->at->toIso8601String(), 'user' => $this->userRef($o->user_id), 'summary' => $o->summary])->values()->all(),
        ];
    }

    /** As alterações ativas depois do ponto, de qualquer pessoa: o que "voltar a este ponto" desfaz. */
    public function activeAfter(ProcessDefinitionVersion $version, Event $point): Collection
    {
        return $this->light($version)->filter(fn (Event $o) => $o->seq > $point->seq && in_array($o->area, Event::CHANGE_AREAS, true) && $o->undone_by_event_id === null)->sortByDesc('seq')->values();
    }

    /** @return array<string,mixed> */
    public function restorePreview(ProcessDefinitionVersion $version, Event $point, User $viewer): array
    {
        $active = $this->activeAfter($version, $point);
        $others = $active->filter(fn (Event $o) => $o->user_id !== $viewer->id)->groupBy('user_id')
            ->map(fn (Collection $g, $uid) => ['id' => (string) $uid, 'name' => $this->userRef($uid ?: null)['name'], 'count' => $g->count()])->values()->all();

        return [
            'events' => $active->map(fn (Event $o) => ['id' => $o->id, 'at' => $o->at->toIso8601String(), 'user' => $this->userRef($o->user_id), 'summary' => $o->summary])->all(),
            'total' => $active->count(),
            'othersCount' => $active->filter(fn (Event $o) => $o->user_id !== $viewer->id)->count(),
            'others' => $others,
        ];
    }

    /**
     * Desfazer/Refazer por área, para os botões: Desfazer = a última alteração minha na área, ainda ativa e sem conflito;
     * Refazer = o último desfazer meu na área, enquanto eu não tiver feito alteração nova nela.
     *
     * @return array<string,array{undo:?array<string,mixed>,redo:?array<string,mixed>}>
     */
    public function undoState(ProcessDefinitionVersion $version, User $user): array
    {
        $events = $this->light($version);
        $out = [];
        $areas = $version->catalog?->isDocumentation() ? self::DOC_UNDO_AREAS : self::UNDO_AREAS;
        foreach ($areas as $name => $area) {
            $out[$name] = ['undo' => null, 'redo' => null];
            if (! $version->isDraft()) {
                continue;
            }
            $mine = $events->filter(fn (Event $e) => $e->area === $area && $e->user_id === $user->id);
            $activeChange = $mine->filter(fn (Event $e) => $e->undone_by_event_id === null)->sortByDesc('seq')->first();
            if ($activeChange && ! $this->blocker($activeChange, $events)) {
                $out[$name]['undo'] = $this->slot($activeChange);
            }
            $lastUndo = $events->filter(fn (Event $e) => $e->area === Event::AREA_HISTORY && $e->kind === 'undo' && $e->user_id === $user->id
                && $e->undone_by_event_id === null && ($e->context['revertsArea'] ?? null) === $area)->sortByDesc('seq')->first();
            $newest = $mine->max('seq');
            if ($lastUndo && ! ($newest !== null && $newest > $lastUndo->seq) && ! $this->blocker($lastUndo, $events)) {
                $out[$name]['redo'] = $this->slot($lastUndo);
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function slot(Event $e): array
    {
        return ['eventId' => $e->id, 'summary' => $e->summary, 'at' => $e->at->toIso8601String()];
    }
}
