<?php

namespace App\Tenancy;

use App\Auth\PasswordPolicy;
use App\Integrations\Rest\HostResolver;
use App\Jobs\ExportTenantJob;
use App\Models\LocalCredential;
use App\Models\LocalIdentityToken;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantExport;
use App\Models\TenantIdentityProvider;
use App\Models\TenantIntegration;
use App\Models\TenantPurgeRequest;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
        Tenant::STATUS_SUSPENDED => [Tenant::STATUS_ACTIVE, Tenant::STATUS_DECOMMISSIONING, Tenant::STATUS_ARCHIVED],
        Tenant::STATUS_DECOMMISSIONING => [Tenant::STATUS_SUSPENDED, Tenant::STATUS_ARCHIVED],
    ];

    private const AUTHORITY_HOSTS = ['login.microsoftonline.com', 'login.microsoftonline.us', 'login.partner.microsoftonline.cn'];

    private const SLUG = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';

    /** @return array{multiTenantEnabled: bool, baseDomain: string|null, reservedSlugs: list<string>} */
    public function meta(): array
    {
        $config = TenancyConfig::fromConfig();

        return [
            'multiTenantEnabled' => $config->enabled, 'baseDomain' => $config->baseDomain !== '' ? $config->baseDomain : null, 'reservedSlugs' => Tenant::RESERVED_SLUGS,
            // pré-requisitos da ativação (guardas G4/G6): o painel mostra o que falta antes de alguém pedir para ligar
            'readiness' => ['dataFoundation' => DataFoundation::ready(), 'dataFoundationProblems' => array_slice(DataFoundation::problems(), 0, 10), 'rlsEnforced' => TenantRls::enforced(), 'strategy' => $config->strategy, 'trustedProxiesRestricted' => ! $config->trustsAnyProxy(), 'baseDomainSet' => $config->baseDomain !== ''],
        ];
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

        $created = DB::transaction(function () use ($name, $slug, $hostname) {
            $tenant = Tenant::create(['slug' => $slug, 'name' => $name, 'status' => Tenant::STATUS_PROVISIONING, 'strategy' => 'shared']);
            AuditLogger::record('tenant.created', 'tenant', $tenant->id, ['slug' => $slug, 'status' => $tenant->status], context: ['object_name' => $name]);
            if ($hostname !== null) {
                $this->attachDomain($tenant, $hostname);
            }

            return $tenant->load('domains');
        });
        if ($hostname !== null) {
            $this->requestIngress($created, $hostname);
        }

        return $created;
    }

    /** Pede ao agente do servidor o vhost e o certificado do endereço; nunca derruba o cadastro se o pedido falhar. */
    private function requestIngress(Tenant $tenant, string $hostname): void
    {
        try {
            if (app(IngressProvisioner::class)->request($hostname)) {
                AuditLogger::record('tenant.domain_changed', 'tenant', $tenant->id, ['hostname' => $hostname, 'change' => 'ingress_requested']);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Refaz o pedido (por exemplo depois de um erro do agente) e devolve o estado atual do endereço. */
    public function provisionIngress(TenantDomain $domain): array
    {
        if (! app(IngressProvisioner::class)->enabled()) {
            throw new ApiProblem(409, 'Ingress automático desligado', 'BPM_INGRESS_AUTO está desligado neste ambiente: crie o vhost e o certificado manualmente.', 'ingress_disabled');
        }
        if ($domain->status === TenantDomain::STATUS_RELEASED) {
            throw new ApiProblem(409, 'Endereço liberado', 'Um endereço liberado não recebe vhost nem certificado.', 'domain_invalid_transition');
        }
        if (! app(IngressProvisioner::class)->request($domain->hostname)) {
            throw new ApiProblem(409, 'Pedido não enviado', 'O endereço precisa ficar um nível abaixo do domínio base e a pasta de pedidos do servidor precisa estar montada.', 'ingress_unavailable');
        }
        $this->auditDomain($domain, 'ingress_requested');

        return $this->dnsCheck($domain);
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
        // encerrar é exportar, validar, entregar e SÓ ENTÃO arquivar: arquivar um tenant com dados exige uma exportação verificada
        if ($to === Tenant::STATUS_ARCHIVED && $from !== Tenant::STATUS_PROVISIONING && ! TenantExport::query()->where('tenant_id', $tenant->id)->where('status', 'completed')->whereNotNull('verified_at')->exists()) {
            throw new ApiProblem(409, 'Exporte antes de arquivar', 'Gere e valide a exportação dos dados do cliente antes de arquivar o tenant.', 'tenant_export_required');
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

        $domain = DB::transaction(fn () => $this->attachDomain($tenant, $hostname));
        $this->requestIngress($tenant, $domain->hostname);

        return $domain;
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
        $ingress = app(IngressProvisioner::class);
        $httpsReady = ! $ingress->enabled() || $ingress->certificate($domain->hostname)['valid'];
        if (! $httpsReady && ! $force) {
            $ingress->request($domain->hostname);
            throw new ApiProblem(422, 'O endereço ainda não tem HTTPS', 'O vhost e o certificado deste endereço ainda não estão prontos (o pedido foi enviado ao servidor). Aguarde e use Verificar DNS, ou confirme a ativação mesmo assim.', 'ingress_not_ready');
        }
        $domain->update(['status' => TenantDomain::STATUS_ACTIVE, 'verified_at' => now()]);
        $this->auditDomain($domain, 'activated', ['dnsRecords' => $records, 'forced' => $force && ($records === [] || ! $httpsReady)]);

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

    /** @return array{hostname: string, records: list<string>, resolves: bool, ingress: array<string, mixed>} */
    public function dnsCheck(TenantDomain $domain): array
    {
        $records = $this->dnsRecords($domain->hostname);

        // validar o endereço também confere o HTTPS: sem certificado válido o vhost/certificado é pedido ao agente do servidor
        return ['hostname' => $domain->hostname, 'records' => $records, 'resolves' => $records !== [], 'ingress' => app(IngressProvisioner::class)->inspect($domain->hostname)];
    }

    // ---- provedores de identidade (tenants do Entra) ----

    /** @return list<array<string, mixed>> */
    public function identityProviders(Tenant $tenant): array
    {
        return app(TenantContext::class)->runAs($tenant, fn () => TenantIdentityProvider::query()->where('tenant_id', $tenant->id)->orderBy('created_at')->get()
            ->map(fn (TenantIdentityProvider $p) => $this->presentProvider($p))->all());
    }

    /**
     * @param  array{externalTenantId: string, audience?: string|null, clientId?: string|null, authorityHost?: string|null, emailDomains?: list<string>|null}  $data
     * @return array<string, mixed>
     */
    public function addIdentityProvider(Tenant $tenant, array $data): array
    {
        if ($tenant->status === Tenant::STATUS_ARCHIVED) {
            throw new ApiProblem(409, 'Tenant arquivado', 'Um tenant arquivado não recebe provedores.', 'tenant_archived');
        }
        $tid = strtolower(trim($data['externalTenantId']));
        if (! Str::isUuid($tid)) {
            throw ApiProblem::validation(['externalTenantId' => ['Informe o ID do tenant do Microsoft Entra (um GUID).']]);
        }
        $host = strtolower(trim((string) ($data['authorityHost'] ?? 'login.microsoftonline.com')));
        if (! in_array($host, self::AUTHORITY_HOSTS, true)) {
            throw ApiProblem::validation(['authorityHost' => ['Endereço de autoridade não reconhecido.']]);
        }
        $clientId = isset($data['clientId']) && trim((string) $data['clientId']) !== '' ? strtolower(trim((string) $data['clientId'])) : null;
        if ($clientId !== null && ! Str::isUuid($clientId)) {
            throw ApiProblem::validation(['clientId' => ['O ID do aplicativo precisa ser um GUID.']]);
        }
        $domains = array_values(array_unique(array_filter(array_map(fn ($d) => strtolower(trim((string) $d)), (array) ($data['emailDomains'] ?? [])))));

        $presented = app(TenantContext::class)->runAs($tenant, function () use ($tenant, $tid, $host, $clientId, $domains, $data) {
            if (TenantIdentityProvider::query()->where('tenant_id', $tenant->id)->where('kind', 'entra')->where('external_tenant_id', $tid)->exists()) {
                throw ApiProblem::validation(['externalTenantId' => ['Este tenant do Entra já está cadastrado para o cliente.']]);
            }
            $provider = new TenantIdentityProvider;
            $provider->forceFill([
                'tenant_id' => $tenant->id, 'kind' => 'entra', 'external_tenant_id' => $tid, 'authority_host' => $host, 'client_id' => $clientId,
                'audience' => isset($data['audience']) && trim((string) $data['audience']) !== '' ? trim((string) $data['audience']) : null,
                'issuer' => "https://{$host}/{$tid}/v2.0", 'email_domains' => $domains, 'status' => 'active',
            ])->save();

            return $this->presentProvider($provider);
        });
        // a auditoria é do OPERADOR da plataforma (o ator pertence ao tenant da plataforma): gravada FORA do contexto do cliente, senão a chave
        // estrangeira composta (tenant_id, actor_id) recusa a linha e a operação vira erro 500
        AuditLogger::record('tenant.idp_added', 'tenant', $tenant->id, ['externalTenantId' => $tid, 'authorityHost' => $host], context: ['object_name' => $tenant->name]);

        return $presented;
    }

    public function removeIdentityProvider(Tenant $tenant, string $providerId): void
    {
        $externalTenantId = app(TenantContext::class)->runAs($tenant, function () use ($tenant, $providerId) {
            $provider = TenantIdentityProvider::query()->where('tenant_id', $tenant->id)->findOrFail($providerId);
            $provider->delete();

            return $provider->external_tenant_id;
        });
        // a auditoria é do OPERADOR da plataforma (o ator pertence ao tenant da plataforma): gravada FORA do contexto do cliente, senão a chave
        // estrangeira composta (tenant_id, actor_id) recusa a linha e a operação vira erro 500
        AuditLogger::record('tenant.idp_removed', 'tenant', $tenant->id, ['externalTenantId' => $externalTenantId], context: ['object_name' => $tenant->name]);
    }

    /** @return array<string, mixed> */
    private function presentProvider(TenantIdentityProvider $p): array
    {
        return ['id' => $p->id, 'kind' => $p->kind, 'externalTenantId' => $p->external_tenant_id, 'issuer' => $p->issuer, 'audience' => $p->audience, 'clientId' => $p->client_id,
            'authorityHost' => $p->authority_host, 'emailDomains' => $p->email_domains ?? [], 'status' => $p->status];
    }

    // ---- política de integrações ----

    /** @return array{allowedHosts: list<string>, axDataAreaId: string|null, ceiling: list<string>} */
    public function integration(Tenant $tenant): array
    {
        $row = app(TenantContext::class)->runAs($tenant, fn () => TenantIntegration::query()->where('tenant_id', $tenant->id)->first());

        return ['allowedHosts' => array_values((array) ($row->allowed_hosts ?? [])), 'axDataAreaId' => $row->ax_data_area_id ?? null, 'ceiling' => array_values((array) config('bpm.integrations.allowed_hosts', []))];
    }

    /**
     * @param  array{allowedHosts?: list<string>|null, axDataAreaId?: string|null}  $data
     * @return array{allowedHosts: list<string>, axDataAreaId: string|null, ceiling: list<string>}
     */
    public function saveIntegration(Tenant $tenant, array $data): array
    {
        $ceiling = array_map('strtolower', (array) config('bpm.integrations.allowed_hosts', []));
        $hosts = array_values(array_unique(array_filter(array_map(fn ($h) => rtrim(strtolower(trim((string) $h)), '.'), (array) ($data['allowedHosts'] ?? [])))));
        $above = array_values(array_diff($hosts, $ceiling));
        if ($above !== []) {
            throw ApiProblem::validation(['allowedHosts' => ['Fora do teto declarado pela plataforma (BPM_INTEGRATION_ALLOWED_HOSTS): '.implode(', ', $above).'.']]);
        }
        $area = isset($data['axDataAreaId']) && trim((string) $data['axDataAreaId']) !== '' ? strtoupper(trim((string) $data['axDataAreaId'])) : null;
        if ($area !== null && preg_match('/^[A-Z0-9]{1,4}$/', $area) !== 1) {
            throw ApiProblem::validation(['axDataAreaId' => ['A legal entity do ERP tem até 4 letras ou números (ex.: BTEC).']]);
        }

        app(TenantContext::class)->runAs($tenant, function () use ($tenant, $hosts, $area) {
            $row = TenantIntegration::query()->where('tenant_id', $tenant->id)->first() ?? new TenantIntegration;
            $row->forceFill(['tenant_id' => $tenant->id, 'allowed_hosts' => $hosts, 'ax_data_area_id' => $area])->save();
        });
        // a auditoria é do OPERADOR da plataforma (o ator pertence ao tenant da plataforma): gravada FORA do contexto do cliente, senão a chave
        // estrangeira composta (tenant_id, actor_id) recusa a linha e a operação vira erro 500
        AuditLogger::record('tenant.integration_changed', 'tenant', $tenant->id, ['allowedHosts' => $hosts, 'axDataAreaId' => $area], context: ['object_name' => $tenant->name]);

        return $this->integration($tenant);
    }

    // ---- uso do tenant (painel do console) ----

    /** @return array<string, int|string|null> contagens do tenant; leitura deliberadamente entre tenants, sem dado de negócio */
    public function usage(Tenant $tenant): array
    {
        return TenantRls::withoutRls('painel de uso do tenant no console da plataforma', function () use ($tenant) {
            $count = fn (string $table, ?callable $where = null) => (int) ($where ? $where(DB::table($table)->where('tenant_id', $tenant->id)) : DB::table($table)->where('tenant_id', $tenant->id))->count();

            return [
                'users' => $count('users'),
                'activeUsers' => $count('users', fn ($q) => $q->where('is_active', true)),
                'flows' => $count('process_catalog'),
                'instances' => $count('process_instance'),
                'runningInstances' => $count('process_instance', fn ($q) => $q->where('status', 'running')),
                'attachments' => $count('attachment'),
                'attachmentBytes' => (int) DB::table('attachment')->where('tenant_id', $tenant->id)->sum('size'),
                'reportsLast24h' => $count('report_job', fn ($q) => $q->where('created_at', '>=', now()->subDay())),
                'lastAuditAt' => DB::table('audit_event')->where('tenant_id', $tenant->id)->max('occurred_at'),
            ];
        });
    }

    // ---- primeiro administrador do cliente (sem servidor, sem e-mail configurado) ----

    /**
     * Cria o primeiro administrador do tenant como conta local inativa e devolve um LINK DE ATIVAÇÃO de uso único (24 h), mostrado só aqui, para o
     * operador entregar ao cliente: o tenant novo ainda não tem e-mail configurado, então o convite por e-mail não existe. O cliente define a senha
     * pelo link, no endereço do próprio tenant. Nunca grava senha: o token é guardado só como hash.
     *
     * @param  array{name: string, email: string, username: string}  $data
     * @return array{user: array<string, mixed>, activationUrl: string, expiresAt: string}
     */
    public function createFirstAdmin(Tenant $tenant, array $data): array
    {
        if (! in_array($tenant->status, [Tenant::STATUS_PROVISIONING, Tenant::STATUS_ACTIVE], true)) {
            throw new ApiProblem(409, 'Tenant não aceita administrador', 'Só um tenant em provisionamento ou ativo recebe o primeiro administrador.', 'tenant_invalid_state');
        }
        $base = TenantUrls::baseFor($tenant) ?? throw new ApiProblem(409, 'Falta um endereço', 'Cadastre o endereço de acesso do tenant antes de criar o administrador: o link de ativação usa esse endereço.', 'tenant_needs_domain');
        $name = $this->validName($data['name']);
        $email = mb_strtolower(trim($data['email']));
        $username = mb_strtolower(trim($data['username']));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ApiProblem::validation(['email' => ['Informe um e-mail válido.']]);
        }
        if (preg_match('/^[a-z][a-z0-9._-]{2,40}$/', $username) !== 1) {
            throw ApiProblem::validation(['username' => ['Use 3 a 41 caracteres: letras minúsculas, números, ponto, hífen ou sublinhado, começando por letra.']]);
        }
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = now()->addDay();

        $user = app(TenantContext::class)->runAs($tenant, function () use ($tenant, $name, $email, $username, $raw, $expires) {
            if (User::query()->where('tenant_id', $tenant->id)->where(fn ($q) => $q->whereRaw('LOWER(email) = ?', [$email])->orWhereRaw('LOWER(username) = ?', [$username]))->exists()) {
                throw ApiProblem::validation(['username' => ['Já existe um usuário com este e-mail ou nome de usuário neste cliente.']]);
            }

            return DB::transaction(function () use ($tenant, $name, $email, $username, $raw, $expires) {
                $roles = array_values(array_unique([...User::defaultManualRoles(), (string) config('bpm.roles.admin')]));
                $user = new User;
                $user->forceFill(['tenant_id' => $tenant->id, 'name' => $name, 'email' => $email, 'username' => $username, 'user_category' => User::CATEGORY_INTERNAL,
                    'auth_source' => User::SOURCE_LOCAL, 'is_active' => false, 'roles' => $roles, 'groups' => [], 'manual_groups' => [], 'manual_roles' => $roles,
                    'token_roles' => [], 'token_groups' => [], 'directory_roles' => [], 'directory_groups' => []])->save();
                $credential = new LocalCredential;
                $credential->forceFill(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'password_hash' => PasswordPolicy::hash(bin2hex(random_bytes(48))), 'password_changed_at' => now()])->save();
                $token = new LocalIdentityToken;
                $token->forceFill(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'purpose' => 'invitation', 'token_hash' => hash('sha256', $raw), 'expires_at' => $expires])->save();

                return $user;
            });
        });
        // a auditoria é do OPERADOR da plataforma (o ator pertence ao tenant da plataforma): gravada FORA do contexto do cliente, senão a chave
        // estrangeira composta (tenant_id, actor_id) recusa a linha e a operação vira erro 500
        AuditLogger::record('tenant.first_admin_created', 'tenant', $tenant->id, ['username' => $username, 'linkExpiresAt' => $expires->toIso8601String()], context: ['object_name' => $tenant->name]);

        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'username' => $user->username],
            'activationUrl' => $base.'/login/local/activate?token='.rawurlencode($raw),
            'expiresAt' => $expires->toIso8601String(),
        ];
    }

    // ---- exportação e exclusão definitiva ----

    /** @return list<array<string, mixed>> */
    public function exports(Tenant $tenant): array
    {
        return TenantExport::query()->where('tenant_id', $tenant->id)->orderByDesc('created_at')->limit(50)->get()->map(fn (TenantExport $e) => $this->presentExport($e))->all();
    }

    /** @return list<array<string, mixed>> */
    public function purgeRequests(Tenant $tenant): array
    {
        return TenantPurgeRequest::query()->where('tenant_id', $tenant->id)->orderByDesc('created_at')->limit(10)->get()->map(fn (TenantPurgeRequest $r) => [
            'id' => $r->id, 'status' => $r->status, 'requestedByName' => $r->requested_by_name, 'approvedByName' => $r->approved_by_name,
            'approvedAt' => $r->approved_at?->toIso8601String(), 'executedAt' => $r->executed_at?->toIso8601String(), 'rowsDeleted' => $r->rows_deleted,
            'createdAt' => $r->created_at?->toIso8601String(),
        ])->all();
    }

    public function requestExport(Tenant $tenant, User $by, string $profile): TenantExport
    {
        if (! in_array($profile, ['delivery', 'restore'], true)) {
            throw ApiProblem::validation(['profile' => ['Use delivery (para o cliente) ou restore (backup interno).']]);
        }
        if ($tenant->status === Tenant::STATUS_PROVISIONING) {
            throw new ApiProblem(409, 'Tenant sem dados', 'Um tenant em provisionamento ainda não tem dados para exportar.', 'tenant_invalid_state');
        }
        $export = TenantExport::create(['tenant_id' => $tenant->id, 'profile' => $profile, 'status' => 'queued', 'requested_by' => $by->id, 'requested_by_name' => $by->name]);
        AuditLogger::record('tenant.export_requested', 'tenant', $tenant->id, ['exportId' => $export->id, 'profile' => $profile], context: ['object_name' => $tenant->name]);
        ExportTenantJob::dispatch($export->id);

        return $export;
    }

    /** @return array<string, mixed> */
    public function presentExport(TenantExport $e): array
    {
        return ['id' => $e->id, 'profile' => $e->profile, 'status' => $e->status, 'bytes' => $e->bytes, 'rows' => $e->total_rows, 'blobs' => $e->blobs, 'sha256' => $e->sha256,
            'verifiedAt' => $e->verified_at?->toIso8601String(), 'error' => $e->error, 'requestedByName' => $e->requested_by_name, 'createdAt' => $e->created_at?->toIso8601String(), 'finishedAt' => $e->finished_at?->toIso8601String()];
    }

    public function requestPurge(Tenant $tenant, User $by): TenantPurgeRequest
    {
        if ($tenant->status !== Tenant::STATUS_ARCHIVED) {
            throw new ApiProblem(409, 'Arquive antes de excluir', 'Só os dados de um tenant arquivado podem ser excluídos definitivamente.', 'tenant_not_archived');
        }
        if ($this->isLegacy($tenant)) {
            throw new ApiProblem(409, 'Tenant protegido', 'O tenant original desta instância nunca tem os dados excluídos.', 'tenant_legacy_protected');
        }
        if (! TenantExport::query()->where('tenant_id', $tenant->id)->where('status', 'completed')->whereNotNull('verified_at')->exists()) {
            throw new ApiProblem(409, 'Exporte antes de excluir', 'Gere e valide a exportação dos dados antes de pedir a exclusão definitiva.', 'tenant_export_required');
        }
        if (TenantPurgeRequest::query()->where('tenant_id', $tenant->id)->whereIn('status', ['pending', 'approved'])->exists()) {
            throw new ApiProblem(409, 'Já há um pedido em aberto', 'Já existe um pedido de exclusão pendente para este tenant.', 'purge_open');
        }
        $request = TenantPurgeRequest::create(['tenant_id' => $tenant->id, 'status' => 'pending', 'requested_by' => $by->id, 'requested_by_name' => $by->name]);
        AuditLogger::record('tenant.purge_requested', 'tenant', $tenant->id, ['requestId' => $request->id], context: ['object_name' => $tenant->name]);

        return $request;
    }

    public function approvePurge(TenantPurgeRequest $request, User $by): TenantPurgeRequest
    {
        if ($request->status !== 'pending') {
            throw new ApiProblem(409, 'Pedido já decidido', 'Este pedido não está pendente.', 'purge_closed');
        }
        if ($by->id === $request->requested_by) {
            throw new ApiProblem(403, 'Dupla aprovação', 'Quem pede a exclusão não pode aprová-la: outro operador da plataforma precisa aprovar.', 'purge_self_approval');
        }
        $request->forceFill(['status' => 'approved', 'approved_by' => $by->id, 'approved_by_name' => $by->name, 'approved_at' => now()])->save();
        AuditLogger::record('tenant.purge_approved', 'tenant', $request->tenant_id, ['requestId' => $request->id, 'requestedBy' => $request->requested_by_name]);

        return $request->refresh();
    }

    /** @return array{rows: int, blobs: int} */
    public function executePurge(TenantPurgeRequest $request): array
    {
        if ($request->status !== 'approved') {
            throw new ApiProblem(409, 'Pedido não aprovado', 'A exclusão só roda depois da aprovação de um segundo operador.', 'purge_not_approved');
        }
        $tenant = Tenant::query()->findOrFail($request->tenant_id);
        if ($tenant->status !== Tenant::STATUS_ARCHIVED || $this->isLegacy($tenant)) {
            throw new ApiProblem(409, 'Tenant não pode ser excluído', 'O tenant precisa estar arquivado e não pode ser o original da instância.', 'tenant_invalid_state');
        }
        $result = app(TenantImporter::class)->purge($tenant);
        $request->forceFill(['status' => 'executed', 'executed_at' => now(), 'rows_deleted' => $result['rows']])->save();
        AuditLogger::record('tenant.purge_executed', 'tenant', $tenant->id, ['requestId' => $request->id, 'rows' => $result['rows'], 'blobs' => $result['blobs']], context: ['object_name' => $tenant->name]);

        return $result;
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
            throw ApiProblem::validation(['hostname' => ['Informe um nome de endereço válido (ex.: cliente.btech.net.br). Endereço IP não é aceito.']]);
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
