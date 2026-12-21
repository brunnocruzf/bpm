<?php

namespace App\Flow;

use App\Authorization\Permissions;
use App\Flow\History\DraftHistory;
use App\FlowDoc\FlowDocAccess;
use App\Identity\UserPhotoService;
use App\Models\DraftEditLock;
use App\Models\DraftEditWatch;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Edição exclusiva do rascunho (ADR-0024): no máximo uma aba com a edição, comprovada por `sessionId`.
 * A expiração é preguiçosa (lock vencido vale como livre) e o comando `bpm:draft-locks-expire` limpa e audita.
 * Só o `renew` conta como atividade; ler não renova.
 */
class DraftEditLocks
{
    public static function canEdit(User $user): bool
    {
        return $user->hasRole('designer', 'admin');
    }

    /** Assumir de outra pessoa exige administração de processos e poder editar. */
    public static function canTakeOver(User $user): bool
    {
        return self::canEdit($user) && Permissions::allows($user, Permissions::PROCESSES_MANAGE);
    }

    public function canEditVersion(ProcessDefinitionVersion $version, User $user): bool
    {
        $version->loadMissing('catalog');
        if ($version->catalog?->isDocumentation()) {
            return app(FlowDocAccess::class)->canEdit($user, $version->catalog);
        }

        return self::canEdit($user);
    }

    public function canTakeOverVersion(ProcessDefinitionVersion $version, User $user): bool
    {
        return $this->canEditVersion($version, $user) && Permissions::allows($user, Permissions::PROCESSES_MANAGE);
    }

    /** O lock vigente (vencido não conta). */
    public function active(ProcessDefinitionVersion $version): ?DraftEditLock
    {
        $lock = DraftEditLock::with('user')->find($version->id);

        return $lock && ! $lock->isExpired() ? $lock : null;
    }

    /** @return array<string,mixed>|null null quando a versão não é rascunho */
    public function state(ProcessDefinitionVersion $version, User $viewer, ?string $sessionId): ?array
    {
        if (! $version->isDraft()) {
            return null;
        }

        return [...$this->describe($this->active($version), $viewer, $sessionId, $version), 'watching' => DraftEditWatch::where('definition_version_id', $version->id)->where('user_id', $viewer->id)->exists()];
    }

    /** @return array<string,mixed> */
    public function describe(?DraftEditLock $lock, User $viewer, ?string $sessionId, ?ProcessDefinitionVersion $version = null): array
    {
        if (! $lock) {
            return ['holder' => null, 'since' => null, 'lastActivityAt' => null, 'expiresAt' => null, 'mine' => false, 'sameUserOtherSession' => false, 'canTakeOver' => false];
        }
        $sameUser = $lock->user_id === $viewer->id;
        $mine = $sameUser && $sessionId !== null && hash_equals($lock->session_id, $sessionId);
        $canEdit = $version !== null ? $this->canEditVersion($version, $viewer) : self::canEdit($viewer);
        $canTake = $version !== null ? $this->canTakeOverVersion($version, $viewer) : self::canTakeOver($viewer);

        return [
            'holder' => $this->userRef($lock->user),
            'since' => $lock->acquired_at->toIso8601String(),
            'lastActivityAt' => $lock->last_activity_at->toIso8601String(),
            'expiresAt' => $lock->expires_at->toIso8601String(),
            'mine' => $mine,
            'sameUserOtherSession' => $sameUser && ! $mine,
            'canTakeOver' => ! $mine && ($sameUser ? $canEdit : $canTake),
        ];
    }

    /**
     * Quem está editando cada catálogo (coluna "Em edição por" do catálogo). `mine` vale para qualquer aba do usuário.
     *
     * @param  list<string>  $catalogIds
     * @return array<string,array<string,mixed>> catalog_id => {id,name,since,mine}
     */
    public function draftEditors(array $catalogIds, User $viewer): array
    {
        if ($catalogIds === []) {
            return [];
        }
        $drafts = ProcessDefinitionVersion::whereIn('catalog_id', $catalogIds)->where('status', ProcessDefinitionVersion::STATUS_DRAFT)->pluck('id', 'catalog_id');
        $locks = DraftEditLock::with('user')->whereIn('definition_version_id', $drafts->values()->all())->where('expires_at', '>', now())->get()->keyBy('definition_version_id');
        $out = [];
        foreach ($drafts as $catalogId => $versionId) {
            if ($lock = $locks->get($versionId)) {
                $out[$catalogId] = ['id' => $lock->user_id, 'name' => $lock->user?->name, 'photo' => $this->userRef($lock->user)['photo'] ?? null, 'since' => $lock->acquired_at->toIso8601String(), 'mine' => $lock->user_id === $viewer->id];
            }
        }

        return $out;
    }

    /** Toma a edição (idempotente para a mesma aba). Com `takeover`, assume a de outra aba ou pessoa. */
    public function acquire(ProcessDefinitionVersion $version, User $user, string $sessionId, bool $takeover = false, ?string $resumeSessionId = null): DraftEditLock
    {
        $this->assertCanHold($version, $user);

        return DB::transaction(function () use ($version, $user, $sessionId, $takeover, $resumeSessionId) {
            $lock = DraftEditLock::whereKey($version->id)->lockForUpdate()->first();
            if ($lock && $lock->isExpired()) {
                $this->auditExpired($lock, $version);
                $lock->delete();
                $lock = null;
            }
            $now = now();
            if (! $lock) {
                $fresh = DraftEditLock::create($this->row($version, $user, $sessionId, $now));
                AuditLogger::record('draft.edit_acquired', 'process_definition_version', $version->id, [], null, $user, context: $this->context($version));
                app(DraftHistory::class)->note($version, $user, 'edit_acquired', 'Assumiu a edição do rascunho.');

                return $fresh->load('user');
            }
            if ($lock->user_id === $user->id && hash_equals($lock->session_id, $sessionId)) {
                $lock->forceFill(['last_activity_at' => $now, 'expires_at' => $this->expiry($now), 'released_at' => null])->save();

                return $lock->load('user');
            }
            // F5: a aba recarregada tem sessionId novo e informa o anterior; só vale com a liberação adiada pendente
            // (a aba antiga saiu). Aba duplicada não passa: a original continua aberta, sem liberação pendente.
            if ($resumeSessionId !== null && $lock->user_id === $user->id && $lock->released_at !== null && hash_equals($lock->session_id, $resumeSessionId)) {
                $lock->forceFill(['session_id' => $sessionId, 'last_activity_at' => $now, 'expires_at' => $this->expiry($now), 'released_at' => null])->save();

                return $lock->load('user');
            }
            if (! $takeover) {
                throw $this->heldByOther($lock, $user, $sessionId, $version);
            }
            if ($lock->user_id !== $user->id && ! $this->canTakeOverVersion($version, $user)) {
                throw new ApiProblem(403, 'Acesso negado', 'Só quem administra processos pode assumir a edição de outra pessoa.', 'takeover_forbidden', [], ['edit' => $this->describe($lock, $user, $sessionId, $version)]);
            }
            $previous = $lock->user;
            $lock->forceFill(['user_id' => $user->id, 'session_id' => $sessionId, 'previous_session_id' => $lock->session_id, 'acquired_at' => $now, 'last_activity_at' => $now, 'expires_at' => $this->expiry($now)])->save();
            AuditLogger::record('draft.edit_taken_over', 'process_definition_version', $version->id, ['from_user_id' => $previous?->id, 'from_user_name' => $previous?->name], null, $user, context: $this->context($version));
            app(DraftHistory::class)->note($version, $user, 'edit_taken_over', $previous && $previous->id !== $user->id ? 'Assumiu a edição do rascunho de '.$previous->name.'.' : 'Continuou a edição do rascunho em outra aba.');

            return $lock->load('user');
        });
    }

    /** Atividade: renova o prazo. Sem edição vigente e livre, retoma; se for de outra aba, 423 edit_lock_lost. */
    public function renew(ProcessDefinitionVersion $version, User $user, string $sessionId): DraftEditLock
    {
        $this->assertCanHold($version, $user);
        $lock = $this->active($version);
        if (! $lock) {
            return $this->acquire($version, $user, $sessionId);
        }
        if ($lock->user_id !== $user->id || ! hash_equals($lock->session_id, $sessionId)) {
            throw $this->lostTo($lock, $user, $sessionId, $version);
        }
        $now = now();
        $lock->forceFill(['last_activity_at' => $now, 'expires_at' => $this->expiry($now), 'released_at' => null])->save();

        return $lock;
    }

    /** Janela para a aba que saiu (F5) retomar a edição com o mesmo sessionId. */
    public const RELOAD_GRACE_SECONDS = 15;

    /** Libera quando a aba é quem tem a edição; qualquer outro pedido é ignorado. */
    public function release(ProcessDefinitionVersion $version, User $user, ?string $sessionId, bool $deferred = false, bool $byOwner = false): void
    {
        $lock = DraftEditLock::whereKey($version->id)->first();
        if (! $lock || $lock->user_id !== $user->id) {
            return;
        }
        // "Liberar edição" explícito (DELETE): basta ser o dono, de qualquer aba (ex.: o catálogo depois de um F5).
        // Fechar a aba (release/deferred) continua exigindo a aba dona, para uma aba duplicada não soltar a edição da outra.
        $sameTab = $sessionId !== null && hash_equals($lock->session_id, $sessionId);
        if (! $sameTab && ! ($byOwner && ! $deferred)) {
            return;
        }
        if ($deferred) {
            // a aba está saindo (pagehide), talvez só recarregando: a edição fica com ela por alguns segundos; a mesma
            // aba (mesmo sessionId) retoma com acquire/renew, senão vence e vale como livre (expiração preguiçosa)
            $lock->forceFill(['expires_at' => now()->addSeconds(self::RELOAD_GRACE_SECONDS), 'released_at' => now()])->save();

            return;
        }
        $lock->delete();
        $this->notifyWatchers($version);
        AuditLogger::record('draft.edit_released', 'process_definition_version', $version->id, ['reason' => 'released'], null, $user, context: $this->context($version));
        app(DraftHistory::class)->note($version, $user, 'edit_released', 'Liberou a edição do rascunho.');
    }

    /** Publicar ou descartar encerram a edição, seja de quem for. */
    public function clear(ProcessDefinitionVersion $version, User $by, string $reason): void
    {
        $lock = DraftEditLock::whereKey($version->id)->first();
        if (! $lock) {
            return;
        }
        $lock->delete();
        AuditLogger::record('draft.edit_released', 'process_definition_version', $version->id, ['reason' => $reason, 'holder_user_id' => $lock->user_id], null, $by, context: $this->context($version));
        if ($reason === 'published') {
            app(DraftHistory::class)->note($version, $by, 'published', 'Publicou a versão '.$version->version.'; a edição foi encerrada.');
        }
    }

    public function watch(ProcessDefinitionVersion $version, User $user): void
    {
        DraftEditWatch::firstOrCreate(['definition_version_id' => $version->id, 'user_id' => $user->id]);
    }

    public function unwatch(ProcessDefinitionVersion $version, User $user): void
    {
        DraftEditWatch::where('definition_version_id', $version->id)->where('user_id', $user->id)->delete();
    }

    private function notifyWatchers(ProcessDefinitionVersion $version): void
    {
        $version->loadMissing('catalog');
        $catalog = $version->catalog;
        $isDoc = $catalog !== null && $catalog->isDocumentation();
        $key = 'draft-free:'.$version->id.':'.now()->timestamp;
        foreach (DraftEditWatch::where('definition_version_id', $version->id)->get() as $watch) {
            if ($isDoc) {
                $watcher = User::find($watch->user_id);
                if (! $watcher || ! app(FlowDocAccess::class)->canSeeDraft($watcher, $catalog)) {
                    $watch->delete();

                    continue;
                }
            }
            UserNotification::firstOrCreate(['dedupe_key' => $key.':'.$watch->user_id], [
                'user_id' => $watch->user_id,
                'type' => 'draft_edit_released',
                'title' => 'Rascunho liberado para edição',
                'subtitle' => ($isDoc ? 'O documento ' : 'O fluxo ').($catalog !== null ? $catalog->name : '').' está disponível para edição.',
                'definition_version_id' => $version->id,
                'expires_at' => now('UTC')->addDays((int) config('bpm.notifications.center_days', 90)),
            ]);
            $watch->delete();
        }
    }

    /**
     * Só a aba com a edição altera o rascunho. Sem edição vigente: 423 edit_lock_required; com outra pessoa/aba:
     * 423 edit_lock_lost (a aba perdeu a edição) ou draft_locked (nunca teve).
     */
    public function assertHolder(ProcessDefinitionVersion $version, User $user, ?string $sessionId): void
    {
        $lock = $this->active($version);
        if (! $lock) {
            throw ApiProblem::locked('Para alterar este rascunho, assuma a edição primeiro.', 'edit_lock_required', ['edit' => $this->describe(null, $user, $sessionId, $version)]);
        }
        if ($sessionId !== null && $lock->user_id === $user->id && hash_equals($lock->session_id, $sessionId)) {
            return;
        }
        throw $sessionId !== null && $lock->previous_session_id !== null && hash_equals($lock->previous_session_id, $sessionId)
            ? $this->lostTo($lock, $user, $sessionId, $version)
            : $this->heldByOther($lock, $user, $sessionId, $version);
    }

    /**
     * Fechamento de revisão de documento (N37): permitido se o rascunho estiver livre ou sob edição
     * da própria aba do usuário; recusado (423) se outra pessoa ou outra aba estiver editando.
     */
    public function assertFreeOrSameTab(ProcessDefinitionVersion $version, User $user, ?string $sessionId): void
    {
        $lock = $this->active($version);
        if (! $lock) {
            return;
        }
        if ($sessionId !== null && $lock->user_id === $user->id && hash_equals($lock->session_id, $sessionId)) {
            return;
        }
        throw $sessionId !== null && $lock->previous_session_id !== null && hash_equals($lock->previous_session_id, $sessionId)
            ? $this->lostTo($lock, $user, $sessionId, $version)
            : $this->heldByOther($lock, $user, $sessionId, $version);
    }

    /** Quem não pode editar (ex.: só publica) só age em rascunho livre; quem pode editar precisa ter a edição. */
    public function assertHolderOrFree(ProcessDefinitionVersion $version, User $user, ?string $sessionId): void
    {
        if (self::canEdit($user)) {
            $this->assertHolder($version, $user, $sessionId);

            return;
        }
        if ($lock = $this->active($version)) {
            throw $this->heldByOther($lock, $user, $sessionId, $version);
        }
    }

    /** Limpa os vencidos e audita (agendador). */
    public function expireStale(): int
    {
        $n = 0;
        foreach (DraftEditLock::with('user')->where('expires_at', '<=', now())->get() as $lock) {
            $version = ProcessDefinitionVersion::find($lock->definition_version_id);
            if (DraftEditLock::whereKey($lock->definition_version_id)->where('expires_at', '<=', now())->delete()) {
                $n++;
                if ($version) {
                    $this->auditExpired($lock, $version);
                    $this->notifyWatchers($version);
                }
            }
        }

        return $n;
    }

    private function assertCanHold(ProcessDefinitionVersion $version, User $user): void
    {
        if (! $this->canEditVersion($version, $user)) {
            throw ApiProblem::forbidden();
        }
        if (! $version->isDraft()) {
            throw ApiProblem::conflict('Versões publicadas são imutáveis. Crie uma nova versão para editar.', 'version_not_draft');
        }
    }

    private function heldByOther(DraftEditLock $lock, User $viewer, ?string $sessionId = null, ?ProcessDefinitionVersion $version = null): ApiProblem
    {
        $sameUser = $lock->user_id === $viewer->id;
        $detail = $sameUser
            ? 'Este rascunho está em edição em outra aba sua. Você pode ver, mas não alterar.'
            : 'Este rascunho está em edição por '.$lock->user?->name.'. Você pode ver, mas não alterar.';

        return ApiProblem::locked($detail, 'draft_locked', ['edit' => $this->describe($lock, $viewer, $sessionId, $version)]);
    }

    private function lostTo(DraftEditLock $lock, User $viewer, ?string $sessionId = null, ?ProcessDefinitionVersion $version = null): ApiProblem
    {
        $who = $lock->user_id === $viewer->id ? 'Você assumiu' : $lock->user?->name.' assumiu';

        return ApiProblem::locked($who.' a edição deste rascunho'.($lock->user_id === $viewer->id ? ' em outra aba' : '').'. O que você já salvou continua no histórico.', 'edit_lock_lost', ['edit' => $this->describe($lock, $viewer, $sessionId, $version)]);
    }

    /** @return array<string,mixed> */
    private function row(ProcessDefinitionVersion $version, User $user, string $sessionId, \DateTimeInterface $now): array
    {
        return ['definition_version_id' => $version->id, 'user_id' => $user->id, 'session_id' => $sessionId, 'acquired_at' => $now, 'last_activity_at' => $now, 'expires_at' => $this->expiry($now)];
    }

    private function expiry(\DateTimeInterface $now): \DateTimeInterface
    {
        return Carbon::instance($now)->addMinutes((int) config('bpm.drafts.edit_idle_minutes', 15));
    }

    private function auditExpired(DraftEditLock $lock, ProcessDefinitionVersion $version): void
    {
        AuditLogger::record('draft.edit_expired', 'process_definition_version', $version->id, ['holder_user_id' => $lock->user_id, 'holder_name' => $lock->user?->name], context: $this->context($version));
        app(DraftHistory::class)->note($version, $lock->user, 'edit_expired', 'A edição de '.$lock->user->name.' expirou por inatividade.');
    }

    /** @return array<string,mixed> */
    private function context(ProcessDefinitionVersion $version): array
    {
        return ['flow_key' => $version->catalog->key ?? null, 'object_name' => $version->catalog->name ?? null, 'definition_version' => $version->version];
    }

    /** @return array<string,mixed>|null */
    public function userRef(?User $user): ?array
    {
        if (! $user) {
            return null;
        }
        $photos = app(UserPhotoService::class);
        $v = $photos->enabled() ? $photos->version($user) : null;

        return ['id' => $user->id, 'name' => $user->name, 'photo' => $v ? ['version' => $v] : null];
    }
}
