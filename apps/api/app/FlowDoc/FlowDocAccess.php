<?php

namespace App\FlowDoc;

use App\Models\FlowDocProfile;
use App\Models\FlowDocRevision;
use App\Models\ProcessCatalog;
use App\Models\User;
use App\Support\ApiProblem;

/**
 * Política de acesso aos documentos de processo — Opção B (D4, N37 Back-end 2).
 *
 * Regras:
 * - A área do catálogo não concede nem restringe acesso.
 * - `editors` apenas estreita quem já tem papel de autoria (`designer`/`admin`); nunca amplia.
 * - `readers`: `'all'` ou grupos específicos (`readers_restricted = true`). Fora dos grupos e sem
 *   `canSeeDraft`, o documento não existe para o usuário (404 e fora do catálogo).
 * - Documento sem revisão vigente nunca é visível a leitor comum (404).
 * - O autor nunca aprova nem devolve a própria revisão, nem sendo `admin`.
 */
final class FlowDocAccess
{
    /**
     * Papel de autoria de documentação. Mantém um ponto único para incluir um futuro papel
     * dedicado (ex.: `doc_author`) sem alterar a política nem os controladores.
     */
    public function hasAuthorRole(User $user): bool
    {
        return $user->hasRole('designer', 'admin');
    }

    public function isOwner(User $user, ?FlowDocProfile $profile): bool
    {
        return $profile !== null && $profile->owner_id !== null && $profile->owner_id === $user->id;
    }

    public function isListedEditor(User $user, ?FlowDocProfile $profile): bool
    {
        return $profile !== null && in_array($user->id, (array) ($profile->editors ?? []), true);
    }

    public function matchesReviewer(User $user, string $type, string $id): bool
    {
        if ($type === 'user') {
            return $id !== '' && $user->id === $id;
        }
        if ($type === 'group') {
            return $id !== '' && $user->inGroup($id);
        }

        return false;
    }

    public function isDesignatedReviewer(User $user, ?FlowDocProfile $profile, ?FlowDocRevision $revision = null): bool
    {
        if ($revision !== null && $this->matchesReviewer($user, $revision->reviewer_type, $revision->reviewer_id)) {
            return true;
        }
        foreach ($profile !== null ? $profile->reviewers : [] as $entry) {
            if ($this->matchesReviewer($user, $entry['type'], $entry['id'])) {
                return true;
            }
        }

        return false;
    }

    public function passesReaders(User $user, ?FlowDocProfile $profile): bool
    {
        if ($profile === null || ! $profile->readers_restricted) {
            return true;
        }
        $allowed = array_values(array_filter($profile->reader_groups, fn (string $k) => $k !== ''));
        if ($allowed === []) {
            return false;
        }

        return array_intersect($allowed, (array) ($user->groups ?? [])) !== [];
    }

    /**
     * Leitura de rascunho, histórico, comparação e revisões não aprovadas:
     * papéis de definição/auditoria OU no documento: dono, editores ou revisores (inclusive do pedido atual).
     */
    public function canSeeDraft(User $user, ProcessCatalog $catalog, ?FlowDocProfile $profile = null, ?FlowDocRevision $pending = null, bool $loaded = false): bool
    {
        if ($user->hasRole('designer', 'publisher', 'admin', 'auditor')) {
            return true;
        }
        if (! $loaded) {
            $profile ??= $this->loadProfile($catalog);
            $pending ??= $this->loadPending($catalog);
        }

        return $this->isOwner($user, $profile)
            || $this->isListedEditor($user, $profile)
            || $this->isDesignatedReviewer($user, $profile, $pending);
    }

    /**
     * Leitura do documento: quem lê rascunho OU (não arquivado + tem revisão vigente + passa em `readers`).
     */
    public function canSee(User $user, ProcessCatalog $catalog, ?FlowDocProfile $profile = null, ?FlowDocRevision $current = null, ?FlowDocRevision $pending = null, bool $loaded = false): bool
    {
        if (! $loaded) {
            $profile ??= $this->loadProfile($catalog);
            $pending ??= $this->loadPending($catalog);
        }
        if ($this->canSeeDraft($user, $catalog, $profile, $pending, true)) {
            return true;
        }
        if ($catalog->status === 'archived') {
            return false;
        }
        if (! $loaded) {
            $current ??= $this->loadCurrent($catalog);
        }

        return $current !== null && $this->passesReaders($user, $profile);
    }

    /**
     * Edição do rascunho e metadados do documento.
     * `editors` vazio = todo designer/admin edita; preenchido = admin, listados em `editors` (que sigam designer/admin)
     * e o dono (se tiver papel designer/admin).
     */
    public function canEdit(User $user, ProcessCatalog $catalog, ?FlowDocProfile $profile = null, bool $loaded = false): bool
    {
        if (! $this->hasAuthorRole($user)) {
            return false;
        }
        if ($user->hasRole('admin')) {
            return true;
        }
        if (! $loaded) {
            $profile ??= $this->loadProfile($catalog);
        }
        $editors = $profile !== null ? array_values(array_filter($profile->editors, fn (string $id) => $id !== '')) : [];
        if ($editors === []) {
            return true;
        }

        return in_array($user->id, $editors, true) || $this->isOwner($user, $profile);
    }

    public function canRequestReview(User $user, ProcessCatalog $catalog, ?FlowDocProfile $profile = null, bool $loaded = false): bool
    {
        return $catalog->status !== 'archived' && $this->canEdit($user, $catalog, $profile, $loaded);
    }

    /**
     * Pode decidir revisões do documento (revisor designado do documento/pedido ou reserva publisher/admin).
     */
    public function canReview(User $user, ProcessCatalog $catalog, ?FlowDocProfile $profile = null, ?FlowDocRevision $revision = null, bool $loaded = false): bool
    {
        if ($user->hasRole('publisher', 'admin')) {
            return true;
        }
        if (! $loaded) {
            $profile ??= $this->loadProfile($catalog);
            $revision ??= $this->loadPending($catalog);
        }

        return $this->isDesignatedReviewer($user, $profile, $revision);
    }

    /**
     * Pode aprovar/devolver o pedido aberto agora: há `pending`, não arquivado, pode revisar e NÃO é o autor.
     */
    public function canApprove(User $user, ProcessCatalog $catalog, ?FlowDocProfile $profile = null, ?FlowDocRevision $pending = null, bool $loaded = false): bool
    {
        if (! $loaded) {
            $profile ??= $this->loadProfile($catalog);
            $pending ??= $this->loadPending($catalog);
        }
        if ($pending === null || $catalog->status === 'archived') {
            return false;
        }
        if ($pending->author_id === $user->id) {
            return false;
        }

        return $this->canReview($user, $catalog, $profile, $pending, true);
    }

    public function canManageAccess(User $user, ?FlowDocProfile $profile): bool
    {
        return $user->hasRole('admin') || $this->isOwner($user, $profile);
    }

    public function canArchive(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function canDelete(User $user, ProcessCatalog $catalog, ?FlowDocProfile $profile = null, ?bool $hasApproved = null, bool $loaded = false): bool
    {
        if (! $this->canEdit($user, $catalog, $profile, $loaded)) {
            return false;
        }
        $hasApproved ??= FlowDocRevision::where('catalog_id', $catalog->id)
            ->whereIn('status', FlowDocRevision::APPROVED_STATUSES)
            ->exists();

        return ! $hasApproved;
    }

    /** @return array{profile:?FlowDocProfile,current:?FlowDocRevision,pending:?FlowDocRevision} */
    public function assertCanSee(User $user, ProcessCatalog $catalog): array
    {
        $profile = $this->loadProfile($catalog);
        $pending = $this->loadPending($catalog);
        $current = $this->loadCurrent($catalog);
        if (! $this->canSee($user, $catalog, $profile, $current, $pending, true)) {
            throw ApiProblem::notFound('Documento não encontrado.');
        }

        return ['profile' => $profile, 'current' => $current, 'pending' => $pending];
    }

    /** @return array{profile:?FlowDocProfile,current:?FlowDocRevision,pending:?FlowDocRevision} */
    public function assertCanSeeDraft(User $user, ProcessCatalog $catalog): array
    {
        $ctx = $this->assertCanSee($user, $catalog);
        if (! $this->canSeeDraft($user, $catalog, $ctx['profile'], $ctx['pending'], true)) {
            throw ApiProblem::forbidden('Você só pode ver a revisão vigente deste documento.');
        }

        return $ctx;
    }

    /** @return array{profile:?FlowDocProfile,current:?FlowDocRevision,pending:?FlowDocRevision} */
    public function assertCanEdit(User $user, ProcessCatalog $catalog): array
    {
        $ctx = $this->assertCanSee($user, $catalog);
        if (! $this->canEdit($user, $catalog, $ctx['profile'], true)) {
            throw ApiProblem::forbidden('Você não tem permissão para editar este documento.');
        }

        return $ctx;
    }

    /** @return array{profile:?FlowDocProfile,current:?FlowDocRevision,pending:?FlowDocRevision} */
    public function assertCanManageAccess(User $user, ProcessCatalog $catalog): array
    {
        $ctx = $this->assertCanSee($user, $catalog);
        if (! $this->canManageAccess($user, $ctx['profile'])) {
            throw ApiProblem::forbidden('Somente o dono do documento ou um administrador pode alterar o controle de acesso.');
        }

        return $ctx;
    }

    /** @return array<string,bool> */
    public function permissions(User $user, ProcessCatalog $catalog, ?FlowDocProfile $profile, ?FlowDocRevision $pending, bool $hasApproved): array
    {
        return [
            'canSeeDraft' => $this->canSeeDraft($user, $catalog, $profile, $pending, true),
            'canEdit' => $this->canEdit($user, $catalog, $profile, true),
            'canRequestReview' => $this->canRequestReview($user, $catalog, $profile, true),
            'canReview' => $this->canReview($user, $catalog, $profile, $pending, true),
            'canApprove' => $this->canApprove($user, $catalog, $profile, $pending, true),
            'canManageAccess' => $this->canManageAccess($user, $profile),
            'canArchive' => $this->canArchive($user),
            'canDelete' => $this->canDelete($user, $catalog, $profile, $hasApproved, true),
        ];
    }

    private function loadProfile(ProcessCatalog $catalog): ?FlowDocProfile
    {
        return FlowDocProfile::with('owner')->where('catalog_id', $catalog->id)->first();
    }

    private function loadCurrent(ProcessCatalog $catalog): ?FlowDocRevision
    {
        return FlowDocRevision::where('catalog_id', $catalog->id)->where('status', FlowDocRevision::STATUS_CURRENT)->first();
    }

    private function loadPending(ProcessCatalog $catalog): ?FlowDocRevision
    {
        return FlowDocRevision::where('catalog_id', $catalog->id)->where('status', FlowDocRevision::STATUS_PENDING)->first();
    }
}
