<?php

namespace App\Runtime;

use App\Authorization\Permissions;
use App\Models\Attachment;
use App\Models\InstanceComment;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Notifications\Notifier;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class InstanceComments
{
    public function __construct(private readonly Notifier $notifier) {}

    public function canComment(User $user, ProcessInstance $instance): bool
    {
        if (! Access::canViewInstance($user, $instance)) {
            return false;
        }
        if ($instance->ended_at === null) {
            return true;
        }

        return now('UTC')->lessThanOrEqualTo($instance->ended_at->copy()->addDays($this->days($instance)));
    }

    /** @param list<string> $mentionedUserIds @param list<string> $attachmentIds */
    public function create(ProcessInstance $instance, User $author, string $body, array $mentionedUserIds, array $attachmentIds): InstanceComment
    {
        $body = trim(strip_tags($body));
        if ($body === '') {
            throw ApiProblem::validation(['body' => ['Escreva um comentário.']]);
        }
        if (mb_strlen($body) > 5000) {
            throw ApiProblem::validation(['body' => ['O comentário pode ter até 5.000 caracteres.']]);
        }
        if (! $this->canComment($author, $instance)) {
            throw ApiProblem::conflict('Os comentários desta solicitação estão fechados.', 'comments_closed');
        }

        $mentioned = User::whereIn('id', array_values(array_unique($mentionedUserIds)))
            ->where('is_active', '!=', false)->get();
        if ($mentioned->count() !== count(array_unique($mentionedUserIds)) || $mentioned->first(fn (User $u) => ! Access::canViewInstance($u, $instance))) {
            throw ApiProblem::validation(['mentionedUserIds' => ['Só é possível mencionar pessoas que podem ver esta solicitação.']]);
        }
        $attachments = $this->attachments($instance, $attachmentIds);

        return DB::transaction(function () use ($instance, $author, $body, $mentioned, $attachments) {
            $comment = InstanceComment::create([
                'process_instance_id' => $instance->id,
                'author_id' => $author->id,
                'author_name' => $author->name,
                'body' => $body,
                'mentioned_user_ids' => $mentioned->pluck('id')->values()->all(),
                'attachment_ids' => $attachments->pluck('id')->values()->all(),
                'created_at' => now('UTC'),
            ]);
            AuditLogger::record('instance.commented', 'instance_comment', $comment->id, [
                'mentionedUserIds' => $mentioned->pluck('id')->values()->all(),
                'attachmentIds' => $attachments->pluck('id')->values()->all(),
            ], $instance->id, $author, context: ['object_name' => $instance->number]);

            foreach ($mentioned as $recipient) {
                if ($recipient->id !== $author->id) {
                    $this->notifier->instanceCommentMentioned($instance, $comment, $author, $recipient);
                } else {
                    // quem se menciona também é avisado, só no sino (sem e-mail: foi ele que escreveu)
                    $this->notifier->notifyUsers([$author->id], 'instance_comment_mentioned', 'Você se mencionou em '.$instance->number, $instance->id, null, 'instance.comment.mentioned:'.$comment->id);
                }
            }
            // comentário novo: avisa no sino o solicitante e quem responde pela solicitação agora, menos o autor e os já mencionados
            $this->notifier->notifyUsers(
                array_values(array_diff($this->watchers($instance), [$author->id], $mentioned->pluck('id')->all())),
                'instance_commented', $author->name.' comentou em '.$instance->number, $instance->id, null, 'instance.commented:'.$comment->id,
            );

            return $comment;
        });
    }

    public function hide(ProcessInstance $instance, InstanceComment $comment, User $actor, string $reason): InstanceComment
    {
        if ($comment->process_instance_id !== $instance->id) {
            throw ApiProblem::notFound();
        }
        $comment->update([
            'hidden_at' => now('UTC'), 'hidden_by' => $actor->id, 'hidden_by_name' => $actor->name, 'hidden_reason' => trim($reason),
        ]);
        AuditLogger::record('instance.comment_hidden', 'instance_comment', $comment->id, ['reason' => trim($reason)], $instance->id, $actor);
        if ($comment->author_id !== $actor->id) {
            // o motivo fica no comentário; o aviso só diz que foi ocultado
            $this->notifier->notifyUsers([$comment->author_id], 'comment_hidden', 'Seu comentário em '.$instance->number.' foi ocultado', $instance->id, null, 'instance.comment.hidden:'.$comment->id);
        }

        return $comment->fresh();
    }

    /**
     * Quem acompanha a solicitação para avisos de comentário: o solicitante e as pessoas com uma tarefa aberta.
     * Tarefa só de grupo não gera sino (ADR-0027, §1: aviso a grupo vai por e-mail da caixa do grupo).
     *
     * @return list<string>
     */
    private function watchers(ProcessInstance $instance): array
    {
        $assignees = TaskProjection::where('process_instance_id', $instance->id)->whereIn('status', [TaskProjection::OPEN, TaskProjection::CLAIMED])->whereNotNull('assignee_id')->pluck('assignee_id')->all();

        return array_values(array_unique(array_filter([$instance->requester_id, ...$assignees])));
    }

    /** @return list<array<string,mixed>> */
    public function present(ProcessInstance $instance, User $viewer): array
    {
        $canManage = Permissions::allows($viewer, Permissions::PROCESSES_MANAGE);

        /** @var Collection<int, InstanceComment> $comments */
        $comments = InstanceComment::where('process_instance_id', $instance->id)->orderBy('created_at')->get();

        return $comments->map(function (InstanceComment $comment) use ($canManage) {
            $hidden = $comment->hidden_at !== null;

            return [
                'id' => $comment->id,
                'author' => ['id' => $comment->author_id, 'name' => $comment->author_name],
                'body' => $hidden ? 'Comentário oculto por '.$comment->hidden_by_name.': '.$comment->hidden_reason : $comment->body,
                'createdAt' => Carbon::parse((string) $comment->created_at)->toIso8601String(),
                'hidden' => $hidden,
                'hiddenBy' => $hidden ? ['name' => $comment->hidden_by_name, 'reason' => $comment->hidden_reason, 'at' => Carbon::parse((string) $comment->hidden_at)->toIso8601String()] : null,
                'attachments' => Attachment::whereIn('id', (array) $comment->attachment_ids)->get()->map(fn (Attachment $a) => AttachmentService::present($a))->all(),
                'canHide' => $canManage && ! $hidden,
            ];
        })->all();
    }

    /** @return list<array{id:string,name:string,area:string|null}> */
    public function mentionable(ProcessInstance $instance): array
    {
        return User::where('is_active', '!=', false)->orderBy('name')->get(['id', 'name', 'area'])
            ->filter(fn (User $user) => Access::canViewInstance($user, $instance))
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'area' => $user->area])->values()->all();
    }

    private function days(ProcessInstance $instance): int
    {
        return max(0, min(365, (int) (data_get($instance->definitionVersion?->settings, 'comments.days') ?? config('bpm.comments.days', 30))));
    }

    private function attachments(ProcessInstance $instance, array $ids)
    {
        if ($ids === []) {
            return collect();
        }
        $attachments = Attachment::whereIn('id', $ids)->where('process_instance_id', $instance->id)->get();
        if ($attachments->count() !== count(array_unique($ids))) {
            throw ApiProblem::validation(['attachmentIds' => ['Um ou mais anexos não pertencem a esta solicitação.']]);
        }
        if ($attachments->contains(fn (Attachment $a) => in_array($a->av_status, ['infected', 'pending', 'not_scanned'], true))) {
            throw ApiProblem::conflict('O anexo ainda não pode ser usado.', 'attachment_scan_pending');
        }

        return $attachments;
    }
}
