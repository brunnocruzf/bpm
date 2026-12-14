<?php

namespace App\Tenancy;

use App\Integrations\Rest\HostResolver;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Administração de tenants e domínios pela interface (console da plataforma, só SuperAdmin). Todas as regras do roadmap (seções 5, 8 e 11)
 * ficam aqui: o controller só autoriza e repassa. Toda mudança é auditada.
 *
 * Tenant e domínio são tabelas da plataforma (sem tenant_id de negócio): a lista e a contagem de usuários são leituras DELIBERADAMENTE entre
 * tenants (TenantRls::withoutRls) e por isso este arquivo está na lista de SQL revisado do lint.
 */
final class TenantAdmin
{
    /** Transições de estado permitidas (roadmap, seção 11). Qualquer outra é recusada. */
    public const TRANSITIONS = [
        Tenant::STATUS_PROVISIONING => [Tenant::STATUS_ACTIVE, Tenant::STATUS_ARCHIVED],
        Tenant::STATUS_ACTIVE => [Tenant::STATUS_SUSPENDED],
        Tenant::STATUS_SUSPENDED => [Tenant::STATUS_ACTIVE, Tenant::STATUS_ARCHIVED],
    ];

    private const SLUG = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';

    /** @return array{multiTenantEnabled: bool, baseDomain: string|null, reservedSlugs: list<string>} */
    public function meta(): array
    {
        $config = TenancyConfig::fromConfig();

        return ['multiTenantEnabled' => $config->enabled, 'baseDomain' => $config->baseDomain !== '' ? $config->baseDomain : null, 'reservedSlugs' => Tenant::RESERVED_SLUGS];
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $counts = TenantRls::withoutRls('lista de tenants e usuários do console da plataforma', fn () => DB::table('users')->selectRaw('tenant_id, count(*) as c')->groupBy('tenant_id')->pluck('c', 'tenant_id')->all());

        return Tenant::query()->with('domains')->orderBy('created_at')->orderBy('slug')->get()
            ->map(fn (Tenant $t) => $this->present($t, (int) ($counts[$t->id] ?? 0)))->values()->all();
    }

    /** @return array<string, mixed> */
    public function show(Tenant $tenant): array
    {
        $users = TenantRls::withoutRls('contagem de usuários do tenant no console da plataforma', fn () => DB::table('users')->where('tenant_id', $tenant->id)->count());

        return $this->present($tenant->load('domains'), (int) $users);
    }

    /** @return array<string, mixed> */
    public function present(Tenant $t, int $users): array
    {
        $domains = $t->domains->sortBy([['is_primary', 'desc'], ['hostname', 'asc']])->values();

        return [
            'id' => $t->id, 'slug' => $t->slug, 'name' => $t->name, 'status' => $t->status, 'strategy' => $t->strategy,
            'isLegacy' => $this->isLegacy($t), 'users' => $users, 'createdAt' => $t->created_at?->toIso8601String(),
            'domains' => $domains->map(fn (TenantDomain $d) => [
                'id' => $d->id, 'hostname' => $d->hostname, 'isPrimary' => (bool) $d->is_primary, 'status' => $d->status,
                'verifiedAt' => $d->verified_at?->toIso8601String(), 'releasedAt' => $d->released_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function isLegacy(Tenant $t): bool
    {
        return strtolower($t->slug) === strtolower(trim((string) config('bpm.organization.key')));
    }

    // ---- tenant ----

    /** @param array{name: string, slug: string, hostname?: string|null} $data */
    public function create(array $data): Tenant
    {
        $name = $this->validName($data['name']);
        $slug = $this->validSlug($data['slug']);
        $hostname = isset($data['hostname']) && trim((string) $data['hostname']) !== '' ? $this->validHostname((string) $data['hostname'], $slug) : null;

        return DB::transaction(function () use ($name, $slug, $hostname) {
            $tenant = Tenant::create(['slug' => $slug, 'name' => $name, 'status' => Tenant::STATUS_PROVISIONING, 'strategy' => 'shared']);
            AuditLogger::record('tenant.created', 'tenant', $tenant->id, ['slug' => $slug, 'status' => $tenant->status], context: ['object_name' => $name]);
            if ($hostname !== null) {
                $this->attachDomain($tenant, $hostname);
            }

            return $tenant->load('domains');
        });
    }

    public function rename(Tenant $tenant, string $name): Tenant
    {
        $name = $this->validName($name);
        if ($name !== $tenant->name) {
            $before = $tenant->name;
            $tenant->update(['name' => $name]);
            AuditLogger::record('tenant.updated', 'tenant', $tenant->id, ['from' => $before, 'to' => $name], context: ['object_name' => $name]);
        }

        return $tenant->load('domains');
    }

    public function changeStatus(Tenant $tenant, string $to): Tenant
    {
        $from = $tenant->status;
        if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new ApiProblem(409, 'Mudança de estado não permitida', "Um tenant {$this->statusLabel($from)} não pode passar para {$this->statusLabel($to)}.", 'tenant_invalid_transition');
        }
        if ($this->isLegacy($tenant) && in_array($to, [Tenant::STATUS_SUSPENDED, Tenant::STATUS_ARCHIVED], true)) {
            throw new ApiProblem(409, 'Tenant protegido', 'O tenant original desta instância não pode ser suspenso nem arquivado.', 'tenant_legacy_protected');
        }
        if ($to === Tenant::STATUS_ACTIVE && ! $tenant->domains()->where('status', TenantDomain::STATUS_ACTIVE)->exists()) {
            throw new ApiProblem(409, 'Falta um endereço ativo', 'Ative ao menos um endereço de acesso antes de ativar o tenant.', 'tenant_needs_active_domain');
        }

        DB::transaction(function () use ($tenant, $from, $to) {
            $tenant->update(['status' => $to]);
            if ($to === Tenant::STATUS_ARCHIVED) {
                // arquivar libera os endereços (entram em quarentena); a linha nunca é apagada
                $tenant->domains()->where('status', '!=', TenantDomain::STATUS_RELEASED)->update(['status' => TenantDomain::STATUS_RELEASED, 'released_at' => now(), 'is_primary' => false]);
            }
            AuditLogger::record('tenant.status_changed', 'tenant', $tenant->id, ['from' => $from, 'to' => $to], context: ['object_name' => $tenant->name]);
        });

        return $tenant->refresh()->load('domains');
    }

    // ---- domínio ----

    public function addDomain(Tenant $tenant, string $hostname): TenantDomain
    {
        if ($tenant->status === Tenant::STATUS_ARCHIVED) {
            throw new ApiProblem(409, 'Tenant arquivado', 'Um tenant arquivado não recebe novos endereços.', 'tenant_archived');
        }
        $hostname = $this->validHostname($hostname, $tenant->slug);

        return DB::transaction(fn () => $this->attachDomain($tenant, $hostname));
    }

    public function activateDomain(TenantDomain $domain, bool $force): TenantDomain
    {
        if (! in_array($domain->status, [TenantDomain::STATUS_PENDING, TenantDomain::STATUS_SUSPENDED], true)) {
            throw new ApiProblem(409, 'Endereço não pode ser ativado', 'Só um endereço aguardando ou suspenso pode ser ativado.', 'domain_invalid_transition');
        }
        $records = $this->dnsRecords($domain->hostname);
        if ($records === [] && ! $force) {
            throw new ApiProblem(422, 'O endereço ainda não resolve no DNS', 'Crie o registro no DNS e o certificado antes de ativar, ou confirme a ativação mesmo assim.', 'dns_not_resolving');
        }
        $domain->update(['status' => TenantDomain::STATUS_ACTIVE, 'verified_at' => now()]);
        $this->auditDomain($domain, 'activated', ['dnsRecords' => $records, 'forced' => $force && $records === []]);

        return $domain->refresh();
    }

    public function suspendDomain(TenantDomain $domain): TenantDomain
    {
        if ($domain->status !== TenantDomain::STATUS_ACTIVE) {
            throw new ApiProblem(409, 'Endereço não pode ser suspenso', 'Só um endereço ativo pode ser suspenso.', 'domain_invalid_transition');
        }
        $domain->update(['status' => TenantDomain::STATUS_SUSPENDED]);
        $this->auditDomain($domain, 'suspended');

        return $domain->refresh();
    }

    public function makePrimary(TenantDomain $domain): TenantDomain
    {
        if ($domain->status !== TenantDomain::STATUS_ACTIVE) {
            throw new ApiProblem(409, 'Endereço não pode ser o principal', 'Só um endereço ativo pode ser o principal.', 'domain_invalid_transition');
        }
        DB::transaction(function () use ($domain) {
            // índice único parcial: um principal por tenant; solta o atual antes de marcar o novo
            TenantDomain::query()->where('tenant_id', $domain->tenant_id)->where('is_primary', true)->update(['is_primary' => false]);
            $domain->update(['is_primary' => true]);
            $this->auditDomain($domain, 'made_primary');
        });

        return $domain->refresh();
    }

    public function releaseDomain(TenantDomain $domain): TenantDomain
    {
        if ($domain->status === TenantDomain::STATUS_RELEASED) {
            throw new ApiProblem(409, 'Endereço já liberado', 'Este endereço já foi liberado.', 'domain_invalid_transition');
        }
        $tenant = Tenant::query()->findOrFail($domain->tenant_id);
        if ($tenant->status === Tenant::STATUS_ACTIVE && $domain->status === TenantDomain::STATUS_ACTIVE
            && ! $tenant->domains()->where('status', TenantDomain::STATUS_ACTIVE)->where('id', '!=', $domain->id)->exists()) {
            throw new ApiProblem(409, 'Último endereço ativo', 'Um tenant ativo precisa de ao menos um endereço ativo: suspenda o tenant ou ative outro endereço antes.', 'domain_last_active');
        }
        $domain->update(['status' => TenantDomain::STATUS_RELEASED, 'released_at' => now(), 'is_primary' => false]);
        AuditLogger::record('tenant.domain_released', 'tenant', $domain->tenant_id, ['hostname' => $domain->hostname, 'quarantineDays' => TenantDomain::QUARANTINE_DAYS]);

        return $domain->refresh();
    }

    /** @return array{hostname: string, records: list<string>, resolves: bool} */
    public function dnsCheck(TenantDomain $domain): array
    {
        $records = $this->dnsRecords($domain->hostname);

        return ['hostname' => $domain->hostname, 'records' => $records, 'resolves' => $records !== []];
    }

    // ---- validação ----

    public function validName(string $name): string
    {
        $name = trim($name);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 200) {
            throw ApiProblem::validation(['name' => ['Informe o nome do cliente (2 a 200 caracteres).']]);
        }

        return $name;
    }

    public function validSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));
        if (preg_match(self::SLUG, $slug) !== 1) {
            throw ApiProblem::validation(['slug' => ['Use letras minúsculas, números e hífen (não no início nem no fim), até 63 caracteres.']]);
        }
        if (Tenant::isReservedSlug($slug)) {
            throw ApiProblem::validation(['slug' => ['Este identificador é reservado e não pode ser usado.']]);
        }
        if (Tenant::query()->whereRaw('lower(slug) = ?', [$slug])->exists()) {
            throw ApiProblem::validation(['slug' => ['Já existe um tenant com este identificador.']]);
        }

        return $slug;
    }

    /** Normaliza e valida o endereço. Com BPM_TENANT_BASE_DOMAIN, só um nível sob ele (domínio próprio do cliente é fase futura). */
    public function validHostname(string $raw, ?string $slug = null): string
    {
        $host = HostNormalizer::normalize($raw);
        if ($host === null || ! str_contains($host, '.') || preg_match('/^\d+(\.\d+){3}$/', $host) === 1) {
            throw ApiProblem::validation(['hostname' => ['Informe um nome de endereço válido (ex.: cliente.tmsa.ind.br). Endereço IP não é aceito.']]);
        }
        $base = TenancyConfig::fromConfig()->baseDomain;
        if ($base !== '') {
            $suffix = '.'.$base;
            $label = str_ends_with($host, $suffix) ? substr($host, 0, -strlen($suffix)) : null;
            if ($label === null || $label === '' || str_contains($label, '.')) {
                throw ApiProblem::validation(['hostname' => ["O endereço deve ser um nome direto sob {$base} (ex.: cliente.{$base})."]]);
            }
            if (Tenant::isReservedSlug($label)) {
                throw ApiProblem::validation(['hostname' => ["O nome “{$label}” é reservado e não pode ser usado como endereço."]]);
            }
        }

        return $host;
    }

    // ---- interno ----

    private function attachDomain(Tenant $tenant, string $hostname): TenantDomain
    {
        $existing = TenantDomain::query()->whereRaw('lower(hostname) = ?', [$hostname])->first();
        if ($existing !== null) {
            if ($existing->status !== TenantDomain::STATUS_RELEASED) {
                throw ApiProblem::validation(['hostname' => ['Este endereço já está em uso.']]);
            }
            $quarantineEnds = $existing->released_at?->copy()->addDays(TenantDomain::QUARANTINE_DAYS);
            if ($existing->tenant_id !== $tenant->id && $quarantineEnds !== null && $quarantineEnds->isFuture()) {
                throw new ApiProblem(409, 'Endereço em quarentena', 'Este endereço foi liberado há pouco e só pode ser reutilizado a partir de '.$quarantineEnds->format('d/m/Y').'.', 'domain_in_quarantine');
            }
            // a linha nunca é apagada: o endereço liberado volta como aguardando, no tenant que o pediu
            $previous = $existing->tenant_id;
            $existing->forceFill(['tenant_id' => $tenant->id, 'status' => TenantDomain::STATUS_PENDING, 'released_at' => null, 'verified_at' => null, 'is_primary' => false])->save();
            $domain = $existing;
            AuditLogger::record('tenant.domain_added', 'tenant', $tenant->id, ['hostname' => $hostname, 'reused' => true, 'previousTenantId' => $previous]);
        } else {
            $domain = $tenant->domains()->create(['hostname' => $hostname, 'status' => TenantDomain::STATUS_PENDING, 'is_primary' => false]);
            AuditLogger::record('tenant.domain_added', 'tenant', $tenant->id, ['hostname' => $hostname]);
        }
        // o primeiro endereço do tenant é o principal
        if (! TenantDomain::query()->where('tenant_id', $tenant->id)->where('is_primary', true)->where('status', '!=', TenantDomain::STATUS_RELEASED)->exists()) {
            $domain->update(['is_primary' => true]);
        }

        return $domain->refresh();
    }

    /** @return list<string> */
    private function dnsRecords(string $hostname): array
    {
        try {
            return array_values(array_unique(app(HostResolver::class)->ips($hostname)));
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $extra */
    private function auditDomain(TenantDomain $domain, string $what, array $extra = []): void
    {
        AuditLogger::record('tenant.domain_changed', 'tenant', $domain->tenant_id, ['hostname' => $domain->hostname, 'change' => $what, ...$extra]);
    }

    private function statusLabel(string $status): string
    {
        return ['provisioning' => 'em provisionamento', 'active' => 'ativo', 'suspended' => 'suspenso', 'decommissioning' => 'em encerramento', 'archived' => 'arquivado'][$status] ?? $status;
    }
}
