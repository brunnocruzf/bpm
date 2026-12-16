<?php

namespace App\Runtime;

use App\Models\Attachment;
use App\Models\ProcessInstance;
use App\Models\TaskProjection;
use App\Models\User;
use App\Storage\AttachmentStorage;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Support\Masker;
use App\Tenancy\TenantQuota;
use App\Tenancy\TenantStorage;
use App\Tenancy\TenantUrls;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Anexos: metadados e permissões no SQL; binário no storage S3-compatível.
 * Valida extensão, MIME real, tamanho, antivírus; chave de objeto aleatória;
 * download apenas por URL assinada de curta duração após autorização.
 */
class AttachmentService
{
    public function __construct(private readonly VirusScanner $scanner) {}

    public function upload(UploadedFile $file, User $user, ?TaskProjection $task, ?string $fieldKey, ?string $supplierActionId = null, ?ProcessInstance $instance = null, ?string $publicFlowId = null): Attachment
    {
        TenantQuota::attempt('uploads', 3600);
        if ($task && ! Access::canWork($user, $task)) {
            throw ApiProblem::forbidden('Você não pode anexar arquivos nesta tarefa.');
        }
        if (! $task && ! $instance && $publicFlowId === null && ! $user->hasRole('initiator')) {
            throw ApiProblem::forbidden();
        }
        if ($instance && $publicFlowId === null && ! Access::canViewInstance($user, $instance)) {
            throw ApiProblem::forbidden();
        }

        $cfg = config('bpm.attachments');
        $errors = [];
        if (! $file->isValid()) {
            $errors['file'][] = 'Falha no envio do arquivo.';
        } else {
            $extension = strtolower($file->getClientOriginalExtension());
            $mime = (string) $file->getMimeType(); // detectado pelo conteúdo (finfo)
            if ($file->getSize() > $cfg['max_kb'] * 1024) {
                $errors['file'][] = 'Arquivo acima de '.round($cfg['max_kb'] / 1024).' MB.';
            }
            if (! in_array($extension, $cfg['allowed_extensions'], true)) {
                $errors['file'][] = "Extensão .$extension não permitida.";
            }
            if (! in_array($mime, $cfg['allowed_mimes'], true)) {
                $errors['file'][] = 'Tipo de arquivo não permitido.';
            }
            if ($mime === 'application/octet-stream' && ! in_array($extension, ['xlsx', 'xls', 'docx', 'doc', 'zip'], true)) {
                $errors['file'][] = 'Tipo de arquivo não reconhecido.';
            }
        }
        if ($errors) {
            throw ApiProblem::validation($errors);
        }

        $av = $this->scanner->scan($file->getRealPath());
        if ($av === 'infected') {
            AuditLogger::record('attachment.rejected_infected', 'attachment', null, ['name' => $file->getClientOriginalName()], $task?->process_instance_id);
            throw ApiProblem::validation(['file' => ['O arquivo foi bloqueado pelo antivírus.']]);
        }
        if ($av === 'not_scanned' && config('bpm.attachments.scan_policy', 'optional') !== 'optional') {
            $av = 'pending';
        }

        $storage = app(AttachmentStorage::class);
        $disk = $storage->currentDisk();
        $objectKey = TenantStorage::prefix().'attachments/'.now()->format('Y/m').'/'.Str::uuid()->toString();
        try {
            if ($storage->disk($disk)->putFileAs(dirname($objectKey), $file, basename($objectKey)) === false) {
                throw new \RuntimeException('putFileAs devolveu false');
            }
        } catch (Throwable $e) {
            // sem fallback silencioso para outro destino: o administrador precisa ver e corrigir o armazenamento
            Log::warning('Anexo: falha ao gravar no armazenamento', ['disk' => $disk, 'reason' => Masker::error($e)]);
            throw new ApiProblem(503, 'Armazenamento indisponível', 'Não foi possível gravar o arquivo no armazenamento. Tente novamente em instantes.', 'storage_unavailable');
        }

        $name = preg_replace('/[^\pL\pN ._()\-]/u', '_', $file->getClientOriginalName()) ?: 'arquivo';

        $attachment = Attachment::create([
            'disk' => $disk,
            'object_key' => $objectKey,
            'original_name' => mb_substr($name, 0, 255),
            'content_type' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'uploader_id' => $user->id,
            'process_instance_id' => $task ? $task->process_instance_id : $instance?->id,
            'task_projection_id' => $task?->id,
            'supplier_action_id' => $supplierActionId,
            'field_key' => $fieldKey && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/', $fieldKey) ? $fieldKey : null,
            'av_status' => $av,
            'public_flow_id' => $publicFlowId,
        ]);
        AuditLogger::record('attachment.uploaded', 'attachment', $attachment->id, ['size' => $attachment->size, 'type' => $attachment->content_type, 'av' => $av], $task?->process_instance_id);

        return $attachment;
    }

    /**
     * Resolver usado na validação de submissões: só aceita anexos da própria instância
     * ou enviados pelo próprio usuário ainda sem vínculo (formulário de abertura).
     *
     * @return \Closure(string, string): (array<string,mixed>|null)
     */
    public function resolver(User $user, ?ProcessInstance $instance): \Closure
    {
        return function (string $id, string $fieldKey) use ($user, $instance): ?array {
            if (! Str::isUuid($id)) {
                return null;
            }
            $a = Attachment::find($id);
            if (! $a || $a->av_status === 'infected') {
                return null;
            }
            $allowed = ($instance && $a->process_instance_id === $instance->id)
                || ($a->process_instance_id === null && $a->uploader_id === $user->id);

            if ($user->auth_source === User::SOURCE_SERVICE) {
                $allowed = $allowed && $a->uploader_id === $user->id && $a->getAttribute('public_flow_id') === $instance?->catalog_id;
            }

            return $allowed ? self::canonical($a) : null;
        };
    }

    /** @param array<string,mixed> $data payload validado; vincula anexos referenciados (attachmentId) à instância */
    public function linkToInstance(ProcessInstance $instance, array $data): void
    {
        $ids = [];
        array_walk_recursive($data, function ($value, $key) use (&$ids) {
            if ($key === 'attachmentId' && is_string($value)) {
                $ids[] = $value;
            }
        });
        if ($ids) {
            Attachment::whereIn('id', $ids)->whereNull('process_instance_id')->update(['process_instance_id' => $instance->id]);
        }
    }

    public function canDownload(User $user, Attachment $a): bool
    {
        if ($a->av_status === 'infected') {
            return false;
        }
        if ($a->process_instance_id === null) {
            return $a->uploader_id === $user->id;
        }
        $instance = ProcessInstance::find($a->process_instance_id);
        if (! $instance || ! Access::canViewInstance($user, $instance)) {
            return false;
        }
        if ($a->task_projection_id === null) {
            return true;
        }
        // ADR-0029: o anexo de uma etapa restrita só baixa quem vê a etapa
        $stageKey = TaskProjection::whereKey($a->task_projection_id)->value('stage_key');

        return $stageKey === null || StageVisibility::isVisible($user, $instance, $stageKey);
    }

    public function signedUrl(Attachment $a, User $user, string $disposition = 'attachment'): string
    {
        $disposition = $disposition === 'attachment' ? 'attachment' : 'inline';
        AuditLogger::record('attachment.download_url', 'attachment', $a->id, ['disposition' => $disposition], $a->process_instance_id, $user);

        return URL::temporarySignedRoute('attachments.download', now()->addMinutes((int) config('bpm.attachments.signed_url_minutes', 5)), ['attachment' => $a->id, 'disposition' => $disposition] + TenantUrls::signedParams());
    }

    public static function canPreviewInline(string $contentType): bool
    {
        return in_array($contentType, ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/avif', 'application/pdf'], true);
    }

    /** @return array<string,mixed> */
    public static function canonical(Attachment $a): array
    {
        return [
            'storage' => 'tmsa',
            'name' => $a->id,
            'originalName' => $a->original_name,
            'size' => $a->size,
            'type' => $a->content_type,
            'data' => ['attachmentId' => $a->id],
        ];
    }

    /** @return array<string,mixed> */
    public static function present(Attachment $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->original_name,
            'size' => $a->size,
            'type' => $a->content_type,
            'fieldKey' => $a->field_key,
            'avStatus' => $a->av_status,
            'taskId' => $a->task_projection_id,
            'supplierActionId' => $a->supplier_action_id,
            'uploadedAt' => $a->created_at?->toIso8601String(),
        ];
    }
}
