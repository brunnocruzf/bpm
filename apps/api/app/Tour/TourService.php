<?php

namespace App\Tour;

use App\Backup\RuntimeState;
use App\Flow\DraftEditLocks;
use App\Models\ProcessInstance;
use App\Models\TourProgress;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Progresso do tour guiado por pessoa e oferta (ADR-0031). Só ids de passo e contadores; nunca texto digitado.
 */
class TourService
{
    public function __construct(private readonly TourExampleService $examples, private readonly RuntimeState $runtime) {}

    private function row(User $user): TourProgress
    {
        return TourProgress::find($user->id) ?? new TourProgress(['user_id' => $user->id]);
    }

    /** Modo seguro, sessão SuperAdmin e manutenção não abrem o tour (a demonstração abre normalmente). */
    private function eligible(User $user): bool
    {
        return $this->runtime->mode() === RuntimeState::NORMAL && $user->auth_source !== User::SOURCE_SUPERADMIN;
    }

    private function offer(User $user, TourProgress $row): string
    {
        if (! $this->eligible($user) || $row->state !== TourProgress::NOT_STARTED || $row->snooze_count >= TourProgress::MAX_SNOOZES) {
            return 'none';
        }
        $cutoff = Carbon::parse((string) config('bpm.tour.new_user_from', '2026-11-30'))->startOfDay();

        return $user->created_at !== null && $user->created_at->lt($cutoff) ? 'strip' : 'dialog';
    }

    /** @return array<string,mixed>|null */
    private function example(User $user, TourProgress $row): ?array
    {
        $catalog = $this->examples->catalogFor($user);
        $canDesign = DraftEditLocks::canEdit($user);
        if (! $catalog) {
            return $row->example_used_at ? ['status' => 'missing', 'flowKey' => null, 'flowName' => null, 'instanceId' => null, 'instanceNumber' => null, 'canDesign' => $canDesign] : null;
        }
        $last = ProcessInstance::where('catalog_id', $catalog->id)->orderByDesc('started_at')->first(['id', 'number']);

        return [
            'status' => $this->examples->isReady($catalog) ? 'ready' : 'preparing', 'flowKey' => $catalog->key, 'flowName' => $catalog->name,
            'instanceId' => $last?->id, 'instanceNumber' => $last?->number, 'canDesign' => $canDesign,
        ];
    }

    /** @return array<string,mixed> */
    public function state(User $user): array
    {
        $row = $this->row($user);

        return [
            'offer' => $this->offer($user, $row), 'state' => $row->state, 'part' => $row->part, 'step' => $row->step,
            'completedParts' => $row->completed_parts, 'snoozeCount' => $row->snooze_count,
            'example' => $this->example($user, $row), 'updatedAt' => $row->exists ? $row->updated_at?->toIso8601String() : null,
        ];
    }

    /** @param list<int> $completedParts */
    public function progress(User $user, int $part, string $step, array $completedParts, bool $finished): array
    {
        $row = $this->row($user);
        $now = now();
        $row->fill([
            'state' => $finished ? TourProgress::COMPLETED : TourProgress::IN_PROGRESS, 'part' => $part, 'step' => $step, 'completed_parts' => array_values(array_unique($completedParts)),
            'started_at' => $row->started_at ?? $now, 'completed_at' => $finished ? $now : null,
        ]);
        if ($this->examples->catalogFor($user)) {
            $row->example_used_at = $now; // a limpeza de 14 dias conta daqui
        }
        $row->save();
        if ($finished) {
            $this->examples->remove($user, 'finished', clearUsage: true);
        }

        return $this->state($user);
    }

    /** "Agora não": no máximo 2 adiamentos; no segundo a oferta some. */
    public function snooze(User $user): array
    {
        $row = $this->row($user);
        $row->snooze_count = min(TourProgress::MAX_SNOOZES, $row->snooze_count + 1);
        $row->save();

        return $this->state($user);
    }

    /** "Não mostrar de novo" (e dispensar a faixa). */
    public function dismiss(User $user): array
    {
        $row = $this->row($user);
        $row->fill(['state' => TourProgress::DISMISSED, 'dismissed_at' => now()])->save();

        return $this->state($user);
    }

    /** Reinicia: progresso e adiamentos zerados, e o exemplo apagado. */
    public function reset(User $user): array
    {
        $this->examples->remove($user, 'reset', clearUsage: true);
        TourProgress::where('user_id', $user->id)->delete();

        return $this->state($user);
    }
}
