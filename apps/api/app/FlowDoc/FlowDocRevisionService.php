<?php

namespace App\FlowDoc;

use App\Flow\DraftEditLocks;
use App\Flow\History\DraftHistory;
use App\Flow\History\DraftSnapshot;
use App\Flow\StageService;
use App\Models\BpmGroup;
use App\Models\DefinitionVersionEvent as Event;
use App\Models\FlowDocElement;
use App\Models\FlowDocProfile;
use App\Models\FlowDocReview;
use App\Models\FlowDocRevision;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Notifications\Notifier;
use App\Reports\ReportDocument;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Revisões imutáveis, aprovação, devolução, retirada, comparação e PDF (somente texto)
 * da documentação de processos (N37, Back-end 2).
 */
final class FlowDocRevisionService
{
    public function __construct(
        private readonly FlowDocAccess $access,
        private readonly FlowDocStore $store,
        private readonly FlowDocService $docs,
        private readonly DraftEditLocks $locks,
        private readonly DraftHistory $history,
        private readonly StageService $stages,
        private readonly Notifier $notifier,
        private readonly FlowDocPdfBuilder $pdfBuilder,
    ) {}

    /**
     * SHA-256 determinístico sobre XML + perfil normalizado + elementos ativos (sem órfãs).
     *
     * @param  array<string,mixed>  $profile
     * @param  array<string,array<string,mixed>>  $elements
     */
    public static function canonicalHash(string $xml, array $profile, array $elements): string
    {
        ksort($elements);
        $payload = [
            'xml' => $xml,
            'profile' => DraftSnapshot::canon($profile),
            'elements' => DraftSnapshot::canon($elements),
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string,mixed> */
    public function current(ProcessCatalog $catalog, User $viewer): array
    {
        $ctx = $this->access->assertCanSee($viewer, $catalog);
        $current = $ctx['current'];
        if ($current === null) {
            throw ApiProblem::notFound('Este documento ainda não tem revisão vigente.');
        }
        $current->loadMissing('review');

        return $this->presentSnapshot($current);
    }

    /** @return array{data:list<array<string,mixed>>} */
    public function index(ProcessCatalog $catalog, User $viewer): array
    {
        $ctx = $this->access->assertCanSee($viewer, $catalog);
        $canSeeDraft = $this->access->canSeeDraft($viewer, $catalog, $ctx['profile'], $ctx['pending'], true);

        $query = FlowDocRevision::with('review')
            ->where('catalog_id', $catalog->id)
            ->orderByDesc('number');
        if (! $canSeeDraft) {
            $query->whereIn('status', FlowDocRevision::APPROVED_STATUSES);
        }

        return [
            'data' => $query->get()->map(fn (FlowDocRevision $r) => $this->presentRevision($r))->values()->all(),
        ];
    }

    /** @return array<string,mixed> */
    public function show(ProcessCatalog $catalog, int $number, User $viewer): array
    {
        $ctx = $this->access->assertCanSee($viewer, $catalog);
        $canSeeDraft = $this->access->canSeeDraft($viewer, $catalog, $ctx['profile'], $ctx['pending'], true);

        $revision = FlowDocRevision::with('review')
            ->where('catalog_id', $catalog->id)
            ->where('number', $number)
            ->first();
        if ($revision === null || (! $canSeeDraft && ! $revision->isApproved())) {
            throw ApiProblem::notFound('Revisão não encontrada.');
        }

        return $this->presentSnapshot($revision);
    }

    /**
     * Fecha o rascunho atual numa revisão imutável (`pending`) e envia para o revisor escolhido.
     *
     * @param  array{title:string,reviewer:array{type:string,id:string}}  $data
     */
    public function create(ProcessCatalog $catalog, ProcessDefinitionVersion $version, array $data, User $author, ?string $sessionId): FlowDocRevision
    {
        $this->access->assertCanEdit($author, $catalog);

        $title = trim((string) $data['title']);
        $this->plain($title, 'title');
        if ($title === '') {
            throw ApiProblem::validation(['title' => ['Informe um título para a revisão.']]);
        }
        if (mb_strlen($title, 'UTF-8') < 3) {
            throw ApiProblem::validation(['title' => ['O título da revisão precisa ter pelo menos 3 caracteres.']]);
        }

        [$reviewerType, $reviewerId, $reviewerName] = $this->resolveReviewer($data['reviewer'], $author);

        $revision = DB::transaction(function () use ($catalog, $version, $title, $reviewerType, $reviewerId, $reviewerName, $author, $sessionId) {
            $locked = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'archived') {
                throw ApiProblem::conflict('Este documento está arquivado e não pode receber novas revisões.', 'document_archived');
            }

            $this->locks->assertFreeOrSameTab($version, $author, $sessionId);

            if (FlowDocRevision::where('catalog_id', $locked->id)->where('status', FlowDocRevision::STATUS_PENDING)->exists()) {
                throw ApiProblem::conflict('Já existe uma revisão aguardando aprovação. Retire o pedido aberto ou aguarde a decisão.', 'request_open');
            }

            $validation = $this->docs->validation($locked, $version);
            if ($validation['blockers'] !== []) {
                throw new ApiProblem(
                    422,
                    'Pendências para fechar a revisão',
                    'Corrija os bloqueios indicados antes de enviar para aprovação.',
                    'revision_blockers',
                    [],
                    ['blockers' => $validation['blockers'], 'warnings' => $validation['warnings']],
                );
            }

            $xml = $this->store->xml($version);
            $profileRow = $this->store->profile($locked);
            $profile = FlowDocService::normalizeProfile((array) ($profileRow->data ?? []));
            $elements = FlowDocElement::where('catalog_id', $locked->id)
                ->whereNull('orphaned_at')
                ->orderBy('element_id')
                ->get()
                ->mapWithKeys(fn (FlowDocElement $row) => [$row->element_id => $row->data])
                ->all();

            // Documentação de elementos removidos (órfãs) não entra no retrato e é descartada ao fechar a revisão (D6).
            FlowDocElement::where('catalog_id', $locked->id)->whereNotNull('orphaned_at')->delete();

            $hash = self::canonicalHash($xml, $profile, $elements);
            $nextNumber = (int) FlowDocRevision::where('catalog_id', $locked->id)->max('number') + 1;

            $revision = FlowDocRevision::create([
                'catalog_id' => $locked->id,
                'number' => $nextNumber,
                'status' => FlowDocRevision::STATUS_PENDING,
                'title' => $title,
                'area' => $locked->category,
                'author_id' => $author->id,
                'author_name' => $author->name,
                'reviewer_type' => $reviewerType,
                'reviewer_id' => $reviewerId,
                'reviewer_name' => $reviewerName,
                'xml' => $xml,
                'profile' => $profile,
                'elements' => $elements,
                'hash' => $hash,
                'requested_at' => now('UTC'),
            ]);

            $locked->touch();
            $this->history->note($version, $author, 'revision_requested', "Fechou a Rev. {$revision->number} ({$revision->title}) e pediu aprovação para {$reviewerName}.");
            AuditLogger::record(
                'docflow.revision.requested',
                'flow_doc_revision',
                $revision->id,
                [
                    'number' => $revision->number,
                    'title' => $revision->title,
                    'reviewer' => ['type' => $reviewerType, 'id' => $reviewerId, 'name' => $reviewerName],
                    'hash' => $hash,
                ],
                null,
                $author,
                context: $this->context($locked) + ['revision_number' => $revision->number],
            );
            $this->notifier->docFlowReviewRequested($locked, $version, $revision);

            return $revision;
        });

        return $revision->load('review');
    }

    public function approve(ProcessCatalog $catalog, ProcessDefinitionVersion $version, int $number, ?string $comment, User $reviewer): FlowDocRevision
    {
        $this->plain($comment, 'comment');
        $comment = $comment !== null && trim($comment) !== '' ? trim($comment) : null;
        $this->access->assertCanSeeDraft($reviewer, $catalog);

        $revision = DB::transaction(function () use ($catalog, $version, $number, $comment, $reviewer) {
            $locked = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'archived') {
                throw ApiProblem::conflict('Este documento está arquivado e não pode ter revisões aprovadas.', 'document_archived');
            }
            $profile = $this->store->profile($locked);
            $revision = FlowDocRevision::where('catalog_id', $locked->id)
                ->where('number', $number)
                ->lockForUpdate()
                ->first();
            if ($revision === null) {
                throw ApiProblem::notFound('Revisão não encontrada.');
            }
            if (! $revision->isPending()) {
                throw ApiProblem::conflict('Esta revisão não está mais aguardando aprovação.', 'revision_not_pending');
            }
            if ($revision->author_id === $reviewer->id) {
                throw new ApiProblem(403, 'Acesso negado', 'Quem fechou a revisão não pode aprovar a própria revisão.', 'author_cannot_review');
            }
            if (! $this->access->canReview($reviewer, $locked, $profile, $revision, true)) {
                throw ApiProblem::forbidden('Você não é revisor designado nem tem papel para aprovar esta revisão.');
            }

            // Troca atômica da vigente: rebaixa a anterior antes de promover a nova (índice único parcial).
            $previous = FlowDocRevision::where('catalog_id', $locked->id)
                ->where('status', FlowDocRevision::STATUS_CURRENT)
                ->lockForUpdate()
                ->first();
            if ($previous !== null) {
                $previous->forceFill([
                    'status' => FlowDocRevision::STATUS_SUPERSEDED,
                    'superseded_by' => $revision->number,
                ])->save();
            }
            $revision->forceFill(['status' => FlowDocRevision::STATUS_CURRENT])->save();

            $review = FlowDocReview::create([
                'revision_id' => $revision->id,
                'action' => FlowDocReview::ACTION_APPROVED,
                'decided_by' => $reviewer->id,
                'decided_by_name' => $reviewer->name,
                'comment' => $comment,
                'decided_at' => now('UTC'),
            ]);

            $locked->touch();
            $this->history->note($version, $reviewer, 'revision_approved', "Aprovou a Rev. {$revision->number} como vigente.");
            AuditLogger::record(
                'docflow.revision.approved',
                'flow_doc_revision',
                $revision->id,
                [
                    'number' => $revision->number,
                    'previous_current' => $previous?->number,
                    'hash' => $revision->hash,
                    'has_comment' => $comment !== null,
                ],
                null,
                $reviewer,
                context: $this->context($locked) + ['revision_number' => $revision->number],
            );
            $this->notifier->docFlowReviewDecided($locked, $version, $revision, $review);

            return $revision;
        });

        return $revision->fresh(['review']);
    }

    public function returnRevision(ProcessCatalog $catalog, ProcessDefinitionVersion $version, int $number, string $comment, User $reviewer): FlowDocRevision
    {
        $this->plain($comment, 'comment');
        $comment = trim($comment);
        if ($comment === '') {
            throw ApiProblem::validation(['comment' => ['Informe o comentário explicando o que precisa ser ajustado.']]);
        }
        $this->access->assertCanSeeDraft($reviewer, $catalog);

        $revision = DB::transaction(function () use ($catalog, $version, $number, $comment, $reviewer) {
            $locked = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'archived') {
                throw ApiProblem::conflict('Este documento está arquivado e não pode ter revisões devolvidas.', 'document_archived');
            }
            $profile = $this->store->profile($locked);
            $revision = FlowDocRevision::where('catalog_id', $locked->id)
                ->where('number', $number)
                ->lockForUpdate()
                ->first();
            if ($revision === null) {
                throw ApiProblem::notFound('Revisão não encontrada.');
            }
            if (! $revision->isPending()) {
                throw ApiProblem::conflict('Esta revisão não está mais aguardando aprovação.', 'revision_not_pending');
            }
            if ($revision->author_id === $reviewer->id) {
                throw new ApiProblem(403, 'Acesso negado', 'Quem fechou a revisão não pode devolvê-la. Para cancelar o envio, use Retirar pedido.', 'author_cannot_review');
            }
            if (! $this->access->canReview($reviewer, $locked, $profile, $revision, true)) {
                throw ApiProblem::forbidden('Você não é revisor designado nem tem papel para devolver esta revisão.');
            }

            $revision->forceFill(['status' => FlowDocRevision::STATUS_RETURNED])->save();
            $review = FlowDocReview::create([
                'revision_id' => $revision->id,
                'action' => FlowDocReview::ACTION_RETURNED,
                'decided_by' => $reviewer->id,
                'decided_by_name' => $reviewer->name,
                'comment' => $comment,
                'decided_at' => now('UTC'),
            ]);

            $locked->touch();
            $this->history->note($version, $reviewer, 'revision_returned', "Devolveu a Rev. {$revision->number} para ajustes.");
            AuditLogger::record(
                'docflow.revision.returned',
                'flow_doc_revision',
                $revision->id,
                [
                    'number' => $revision->number,
                    'hash' => $revision->hash,
                ],
                null,
                $reviewer,
                context: $this->context($locked) + ['revision_number' => $revision->number],
            );
            $this->notifier->docFlowReviewDecided($locked, $version, $revision, $review);

            return $revision;
        });

        return $revision->fresh(['review']);
    }

    public function withdraw(ProcessCatalog $catalog, ProcessDefinitionVersion $version, int $number, User $actor): FlowDocRevision
    {
        $this->access->assertCanSeeDraft($actor, $catalog);

        $revision = DB::transaction(function () use ($catalog, $version, $number, $actor) {
            $locked = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'archived') {
                throw ApiProblem::conflict('Este documento está arquivado e não pode ter o pedido retirado.', 'document_archived');
            }
            $revision = FlowDocRevision::where('catalog_id', $locked->id)
                ->where('number', $number)
                ->lockForUpdate()
                ->first();
            if ($revision === null) {
                throw ApiProblem::notFound('Revisão não encontrada.');
            }
            if (! $revision->isPending()) {
                throw ApiProblem::conflict('Esta revisão não está mais aguardando aprovação.', 'revision_not_pending');
            }
            if ($revision->author_id !== $actor->id && ! $actor->hasRole('admin')) {
                throw ApiProblem::forbidden('Somente quem enviou a revisão ou um administrador pode retirar o pedido.');
            }

            $revision->forceFill(['status' => FlowDocRevision::STATUS_WITHDRAWN])->save();
            FlowDocReview::create([
                'revision_id' => $revision->id,
                'action' => FlowDocReview::ACTION_WITHDRAWN,
                'decided_by' => $actor->id,
                'decided_by_name' => $actor->name,
                'comment' => null,
                'decided_at' => now('UTC'),
            ]);

            $locked->touch();
            $this->history->note($version, $actor, 'revision_withdrawn', "Retirou o pedido da Rev. {$revision->number}.");
            AuditLogger::record(
                'docflow.revision.withdrawn',
                'flow_doc_revision',
                $revision->id,
                ['number' => $revision->number],
                null,
                $actor,
                context: $this->context($locked) + ['revision_number' => $revision->number],
            );

            return $revision;
        });

        return $revision->fresh(['review']);
    }

    /**
     * Copia uma revisão fechada para o rascunho atual, preservando o controle de acesso
     * e registrando a restauração no histórico do rascunho e na auditoria.
     *
     * @return array<string,mixed>
     */
    public function draftFromRevision(ProcessCatalog $catalog, ProcessDefinitionVersion $version, int $number, User $actor, ?string $sessionId): array
    {
        $this->access->assertCanEdit($actor, $catalog);
        if ($catalog->status === 'archived') {
            throw ApiProblem::conflict('Este documento está arquivado. Desarquive-o antes de alterar o rascunho.', 'document_archived');
        }

        $revision = FlowDocRevision::where('catalog_id', $catalog->id)
            ->where('number', $number)
            ->first();
        if ($revision === null) {
            throw ApiProblem::notFound('Revisão não encontrada.');
        }

        $seqBefore = (int) Event::where('definition_version_id', $version->id)->max('seq');

        $this->history->capture(
            $version,
            $actor,
            Event::AREA_EDIT,
            'draft_from_revision',
            function () use ($catalog, $version, $revision, $actor, $sessionId) {
                $this->locks->assertHolder($version, $actor, $sessionId);

                $profile = $this->store->profile($catalog);
                $profileData = FlowDocFields::profile([], (array) $revision->profile);
                $profile->forceFill([
                    'data' => $profileData,
                    'code' => $profileData['code'] ?? null,
                    'tags_text' => isset($profileData['tags']) ? implode(' ', $profileData['tags']) : null,
                ])->save();

                FlowDocElement::where('catalog_id', $catalog->id)->delete();
                $index = FlowDocXml::elements(FlowDocXml::load($revision->xml));
                foreach ((array) $revision->elements as $elId => $elData) {
                    if ($elData === []) {
                        continue;
                    }
                    $meta = isset($index[$elId])
                        ? ['name' => $index[$elId]['name'], 'type' => $index[$elId]['type'], 'kind' => $index[$elId]['kind'], 'lane' => $index[$elId]['laneName']]
                        : [];
                    FlowDocElement::create([
                        'catalog_id' => $catalog->id,
                        'element_id' => (string) $elId,
                        'data' => $elData,
                        'meta' => $meta,
                    ]);
                }

                $this->store->setXml($catalog, $version, $revision->xml);
                $this->stages->touch($version, $actor);
                $catalog->touch();
            },
            summary: "Criou o rascunho a partir da Rev. {$revision->number}.",
            context: ['revisionNumber' => $revision->number],
        );

        if ((int) Event::where('definition_version_id', $version->id)->max('seq') === $seqBefore) {
            $this->history->note($version, $actor, 'draft_from_revision', "Criou o rascunho a partir da Rev. {$revision->number}.");
        }

        AuditLogger::record(
            'docflow.revision.draft_restored',
            'process_definition_version',
            $version->id,
            ['from_revision' => $revision->number, 'hash' => $revision->hash],
            null,
            $actor,
            context: $this->context($catalog) + ['revision_number' => $revision->number],
        );

        return $this->docs->draft($catalog, $version->fresh(), $actor, $sessionId);
    }

    /** @return array<string,mixed> */
    public function compare(ProcessCatalog $catalog, ProcessDefinitionVersion $version, string $fromToken, string $toToken, User $viewer): array
    {
        $ctx = $this->access->assertCanSeeDraft($viewer, $catalog);
        $from = $this->resolveSide($catalog, $version, $fromToken, 'from', $ctx['profile'], $ctx['current']);
        $to = $this->resolveSide($catalog, $version, $toToken, 'to', $ctx['profile'], $ctx['current']);

        $sameDraft = $from['kind'] === 'draft' && $to['kind'] === 'draft';
        $sameRev = $from['number'] !== null && $to['number'] !== null && $from['number'] === $to['number'];
        if ($sameDraft || $sameRev) {
            throw ApiProblem::validation(['to' => ['Escolha duas versões diferentes para comparar.']]);
        }

        return FlowDocDiff::compare($from, $to);
    }

    public function buildPdf(ProcessCatalog $catalog, ProcessDefinitionVersion $version, string $token, User $viewer): ReportDocument
    {
        $ctx = $this->access->assertCanSee($viewer, $catalog);
        $canSeeDraft = $this->access->canSeeDraft($viewer, $catalog, $ctx['profile'], $ctx['pending'], true);
        $profileRow = $ctx['profile'] ?? $this->store->profile($catalog);
        $profileRow->loadMissing('owner');

        if ($token === 'draft') {
            if (! $canSeeDraft) {
                throw ApiProblem::forbidden('Você só pode exportar revisões aprovadas deste documento.');
            }
            $xml = $this->store->xml($version);
            $profile = FlowDocService::normalizeProfile((array) ($profileRow->data ?? []));
            $elements = FlowDocElement::where('catalog_id', $catalog->id)
                ->whereNull('orphaned_at')
                ->get()
                ->mapWithKeys(fn (FlowDocElement $r) => [$r->element_id => $r->data])
                ->all();

            return $this->pdfBuilder->build($catalog, $profileRow, null, 'rascunho', $xml, $profile, $elements);
        }

        if ($token === 'current') {
            $rev = $ctx['current'];
            if ($rev === null) {
                throw ApiProblem::notFound('Este documento ainda não tem revisão vigente.');
            }
            $rev->loadMissing('review');

            return $this->pdfBuilder->build(
                $catalog,
                $profileRow,
                $rev,
                'rev-'.$rev->number,
                $rev->xml,
                FlowDocService::normalizeProfile((array) $rev->profile),
                (array) $rev->elements,
            );
        }

        if (ctype_digit($token) && (int) $token >= 1) {
            $rev = FlowDocRevision::with('review')
                ->where('catalog_id', $catalog->id)
                ->where('number', (int) $token)
                ->first();
            if ($rev === null || (! $canSeeDraft && ! $rev->isApproved())) {
                throw ApiProblem::notFound('Revisão não encontrada.');
            }

            return $this->pdfBuilder->build(
                $catalog,
                $profileRow,
                $rev,
                'rev-'.$rev->number,
                $rev->xml,
                FlowDocService::normalizeProfile((array) $rev->profile),
                (array) $rev->elements,
            );
        }

        throw ApiProblem::validation(['revision' => ['Informe a revisão vigente, o rascunho ou o número de uma revisão.']]);
    }

    /** @return array<string,mixed> */
    public function presentRevision(FlowDocRevision $revision): array
    {
        $revision->loadMissing('review');

        return [
            'number' => $revision->number,
            'status' => $revision->status,
            'title' => $revision->title,
            'author' => [
                'id' => (string) ($revision->author_id ?? ''),
                'name' => $revision->author_name,
            ],
            'reviewer' => [
                'type' => $revision->reviewer_type,
                'id' => $revision->reviewer_id,
                'name' => $revision->reviewer_name,
            ],
            'requestedAt' => $revision->requested_at->toIso8601String(),
            'area' => $revision->area,
            'hash' => $revision->hash,
            'decision' => $revision->review ? [
                'by' => [
                    'id' => (string) ($revision->review->decided_by ?? ''),
                    'name' => $revision->review->decided_by_name,
                ],
                'at' => $revision->review->decided_at->toIso8601String(),
                'comment' => $revision->review->comment,
            ] : null,
            'supersededBy' => $revision->superseded_by,
        ];
    }

    /** @return array<string,mixed> */
    public function presentSnapshot(FlowDocRevision $revision): array
    {
        $presented = $this->presentRevision($revision);

        return [
            'revision' => $presented,
            'xml' => $revision->xml,
            'profile' => FlowDocService::normalizeProfile((array) $revision->profile),
            'elements' => (array) $revision->elements,
            'decision' => $presented['decision'],
        ];
    }

    /**
     * @param  array{type?:mixed,id?:mixed}  $reviewer
     * @return array{0:string,1:string,2:string}
     */
    private function resolveReviewer(array $reviewer, User $author): array
    {
        $type = (string) ($reviewer['type'] ?? '');
        $id = trim((string) ($reviewer['id'] ?? ''));

        if ($type === 'user') {
            if (! Str::isUuid($id)) {
                throw ApiProblem::validation(['reviewer.id' => ['Escolha um revisor válido.']]);
            }
            $user = User::find($id);
            if (! $user || $user->is_active === false || $user->account_enabled === false) {
                throw ApiProblem::validation(['reviewer.id' => ['Escolha uma pessoa ativa como revisor.']]);
            }
            if ($user->id === $author->id) {
                throw new ApiProblem(
                    422,
                    'Revisor inválido',
                    'Escolha outra pessoa para revisar: quem fecha a revisão não pode revisar a própria revisão.',
                    'author_cannot_review',
                    ['reviewer' => ['Escolha outra pessoa para revisar: quem fecha a revisão não pode revisar a própria revisão.']],
                );
            }

            return ['user', $user->id, $user->name];
        }

        if ($type === 'group') {
            if ($id === '') {
                throw ApiProblem::validation(['reviewer.id' => ['Escolha um grupo revisor válido.']]);
            }
            $group = BpmGroup::where('key', $id)->first();
            if (! $group) {
                throw ApiProblem::validation(['reviewer.id' => ["O grupo \"$id\" não existe."]]);
            }
            if ($group->isArchived()) {
                throw ApiProblem::validation(['reviewer.id' => ['Grupo arquivado não pode ser selecionado como revisor.']]);
            }

            return ['group', $group->key, $group->name];
        }

        throw ApiProblem::validation(['reviewer.type' => ['O revisor deve ser uma pessoa ou um grupo.']]);
    }

    /**
     * @return array{kind:string,number:?int,xml:string,profile:array<string,mixed>,elements:array<string,array<string,mixed>>}
     */
    private function resolveSide(
        ProcessCatalog $catalog,
        ProcessDefinitionVersion $version,
        string $token,
        string $field,
        ?FlowDocProfile $profileRow,
        ?FlowDocRevision $current,
    ): array {
        if ($token === 'draft') {
            $profileRow ??= $this->store->profile($catalog);
            $elements = FlowDocElement::where('catalog_id', $catalog->id)
                ->whereNull('orphaned_at')
                ->get()
                ->mapWithKeys(fn (FlowDocElement $r) => [$r->element_id => $r->data])
                ->all();

            return [
                'kind' => 'draft',
                'number' => null,
                'xml' => $this->store->xml($version),
                'profile' => FlowDocService::normalizeProfile((array) ($profileRow->data ?? [])),
                'elements' => $elements,
            ];
        }

        if ($token === 'current') {
            if ($current === null) {
                throw ApiProblem::notFound('Este documento ainda não tem revisão vigente.');
            }

            return [
                'kind' => 'current',
                'number' => $current->number,
                'xml' => $current->xml,
                'profile' => FlowDocService::normalizeProfile((array) $current->profile),
                'elements' => (array) $current->elements,
            ];
        }

        if (ctype_digit($token) && (int) $token >= 1) {
            $rev = FlowDocRevision::where('catalog_id', $catalog->id)
                ->where('number', (int) $token)
                ->first();
            if ($rev === null) {
                throw ApiProblem::notFound('Revisão não encontrada.');
            }

            return [
                'kind' => 'revision',
                'number' => $rev->number,
                'xml' => $rev->xml,
                'profile' => FlowDocService::normalizeProfile((array) $rev->profile),
                'elements' => (array) $rev->elements,
            ];
        }

        throw ApiProblem::validation([$field => ['Informe a revisão vigente, o rascunho ou o número de uma revisão.']]);
    }

    private function plain(?string $value, string $field): void
    {
        if ($value !== null && preg_match('/<[a-zA-Z\/!?]/', $value)) {
            throw new ApiProblem(422, 'Texto não aceito', FlowDocFields::HTML_DETAIL, 'html_not_allowed', [$field => [FlowDocFields::HTML_DETAIL]]);
        }
    }

    /** @return array<string,mixed> */
    private function context(ProcessCatalog $catalog): array
    {
        return ['flow_key' => $catalog->key, 'object_name' => $catalog->name, 'kind' => $catalog->kind];
    }
}
