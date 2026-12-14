<?php

namespace App\Tenancy;

use App\Models\Tenant;
use App\Models\TenantSupportAccess;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;

/**
 * Break-glass (roadmap, seções 5 e 12, T10): o operador da plataforma só entra num tenant com concessão justificada, aprovada por OUTRO operador
 * (a menos que BPM_SUPPORT_SELF_APPROVAL, só para demonstração), com validade curta e revogável. Tudo auditado; o acesso expira sozinho.
 */
final class SupportAccessService
{
    public const MIN_JUSTIFICATION = 20;

    public const DEFAULT_MINUTES = 120;

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return TenantSupportAccess::query()->with('tenant:id,slug,name')->orderByDesc('created_at')->limit(200)->get()->map(fn (TenantSupportAccess $a) => $this->present($a))->all();
    }

    public function request(Tenant $tenant, User $operator, string $justification, ?int $minutes): TenantSupportAccess
    {
        $justification = trim($justification);
        if (mb_strlen($justification) < self::MIN_JUSTIFICATION) {
            throw ApiProblem::validation(['justification' => ['Descreva o motivo do acesso (mínimo de '.self::MIN_JUSTIFICATION.' caracteres): chamado, cliente e o que será feito.']]);
        }
        $max = (int) config('bpm.support_access.max_minutes', 480);
        $minutes = $minutes ?? self::DEFAULT_MINUTES;
        if ($minutes < 15 || $minutes > $max) {
            throw ApiProblem::validation(['minutes' => ["A duração deve ficar entre 15 e {$max} minutos."]]);
        }
        if (in_array($tenant->status, [Tenant::STATUS_ARCHIVED], true)) {
            throw new ApiProblem(409, 'Tenant arquivado', 'Um tenant arquivado não recebe acesso de suporte.', 'tenant_archived');
        }
        if (TenantSupportAccess::query()->where('operator_id', $operator->id)->where('tenant_id', $tenant->id)->whereIn('status', [TenantSupportAccess::PENDING, TenantSupportAccess::APPROVED])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists()) {
            throw new ApiProblem(409, 'Já há um pedido em aberto', 'Você já tem um pedido pendente ou um acesso ativo para este cliente.', 'support_access_open');
        }
        $access = TenantSupportAccess::create(['tenant_id' => $tenant->id, 'operator_id' => $operator->id, 'operator_name' => $operator->name, 'justification' => $justification, 'minutes' => $minutes, 'status' => TenantSupportAccess::PENDING]);
        AuditLogger::record('tenant.support_requested', 'tenant', $tenant->id, ['accessId' => $access->id, 'minutes' => $minutes, 'justification' => $justification], context: ['object_name' => $tenant->name]);

        return $access;
    }

    public function approve(TenantSupportAccess $access, User $approver): TenantSupportAccess
    {
        $this->assertPending($access);
        if ($approver->id === $access->operator_id && ! (bool) config('bpm.support_access.self_approval', false)) {
            throw new ApiProblem(403, 'Aprovação por outro operador', 'Quem pede o acesso não pode aprová-lo: outro operador da plataforma precisa aprovar.', 'support_self_approval');
        }
        $access->forceFill(['status' => TenantSupportAccess::APPROVED, 'decided_by' => $approver->id, 'decided_by_name' => $approver->name, 'decided_at' => now(), 'starts_at' => now(), 'expires_at' => now()->addMinutes($access->minutes)])->save();
        AuditLogger::record('tenant.support_approved', 'tenant', $access->tenant_id, ['accessId' => $access->id, 'operator' => $access->operator_name, 'expiresAt' => $access->expires_at?->toIso8601String(), 'selfApproved' => $approver->id === $access->operator_id]);

        return $access->refresh();
    }

    public function reject(TenantSupportAccess $access, User $by): TenantSupportAccess
    {
        $this->assertPending($access);
        $access->forceFill(['status' => TenantSupportAccess::REJECTED, 'decided_by' => $by->id, 'decided_by_name' => $by->name, 'decided_at' => now()])->save();
        AuditLogger::record('tenant.support_rejected', 'tenant', $access->tenant_id, ['accessId' => $access->id, 'operator' => $access->operator_name]);

        return $access->refresh();
    }

    public function revoke(TenantSupportAccess $access, User $by): TenantSupportAccess
    {
        if (! in_array($access->status, [TenantSupportAccess::PENDING, TenantSupportAccess::APPROVED], true)) {
            throw new ApiProblem(409, 'Acesso já encerrado', 'Este acesso já foi rejeitado ou revogado.', 'support_access_closed');
        }
        $access->forceFill(['status' => TenantSupportAccess::REVOKED, 'decided_by' => $by->id, 'decided_by_name' => $by->name, 'decided_at' => now(), 'expires_at' => now()])->save();
        AuditLogger::record('tenant.support_revoked', 'tenant', $access->tenant_id, ['accessId' => $access->id, 'operator' => $access->operator_name]);

        return $access->refresh();
    }

    /** @return array<string, mixed> */
    public function present(TenantSupportAccess $a): array
    {
        $effective = $a->status === TenantSupportAccess::APPROVED && ! $a->isActive() ? 'expired' : $a->status;

        return [
            'id' => $a->id, 'tenantId' => $a->tenant_id, 'tenantName' => $a->tenant?->name, 'tenantSlug' => $a->tenant?->slug, 'operatorId' => $a->operator_id, 'operatorName' => $a->operator_name,
            'justification' => $a->justification, 'minutes' => $a->minutes, 'status' => $effective, 'decidedByName' => $a->decided_by_name,
            'startsAt' => $a->starts_at?->toIso8601String(), 'expiresAt' => $a->expires_at?->toIso8601String(), 'uses' => $a->uses, 'createdAt' => $a->created_at?->toIso8601String(),
        ];
    }

    private function assertPending(TenantSupportAccess $access): void
    {
        if ($access->status !== TenantSupportAccess::PENDING) {
            throw new ApiProblem(409, 'Pedido já decidido', 'Este pedido já foi aprovado, rejeitado ou revogado.', 'support_access_closed');
        }
    }
}
