<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Authorization\Permissions;
use App\Http\Controllers\Api\V1\ApiController;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantExport;
use App\Models\TenantPurgeRequest;
use App\Models\TenantSupportAccess;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Tenancy\SupportAccessService;
use App\Tenancy\TenantAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Console da plataforma: cadastro de tenants e domínios pela interface, só para a conta SuperAdmin (Gate platform.tenants.manage).
 * Nada aqui ativa a multiempresa: só cadastra e prepara. As regras ficam em App\Tenancy\TenantAdmin.
 */
class PlatformTenantController extends ApiController
{
    public function __construct(private readonly TenantAdmin $admin, private readonly SupportAccessService $support) {}

    public function index(): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->admin->list(), 'meta' => $this->admin->meta()]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->admin->show(Tenant::query()->findOrFail($id))]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'slug' => ['required', 'string', 'max:63'],
            'hostname' => ['nullable', 'string', 'max:253'],
        ]);
        $tenant = $this->admin->create($data);

        return response()->json(['data' => $this->admin->show($tenant)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate(['name' => ['required', 'string', 'max:200']]);
        $tenant = $this->admin->rename(Tenant::query()->findOrFail($id), $data['name']);

        return response()->json(['data' => $this->admin->show($tenant)]);
    }

    public function status(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate(['status' => ['required', 'string', 'in:active,suspended,decommissioning,archived']]);
        $tenant = $this->admin->changeStatus(Tenant::query()->findOrFail($id), $data['status']);

        return response()->json(['data' => $this->admin->show($tenant)]);
    }

    public function storeDomain(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate(['hostname' => ['required', 'string', 'max:253']]);
        $tenant = Tenant::query()->findOrFail($id);
        $this->admin->addDomain($tenant, $data['hostname']);

        return response()->json(['data' => $this->admin->show($tenant->refresh())], 201);
    }

    public function updateDomain(Request $request, string $id, string $domainId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate(['action' => ['required', 'string', 'in:activate,suspend,make_primary'], 'force' => ['sometimes', 'boolean']]);
        $tenant = Tenant::query()->findOrFail($id);
        $domain = $this->domain($tenant, $domainId);
        match ($data['action']) {
            'activate' => $this->admin->activateDomain($domain, (bool) ($data['force'] ?? false)),
            'suspend' => $this->admin->suspendDomain($domain),
            'make_primary' => $this->admin->makePrimary($domain),
            default => throw ApiProblem::validation(['action' => ['Ação inválida.']]),
        };

        return response()->json(['data' => $this->admin->show($tenant->refresh())]);
    }

    public function releaseDomain(string $id, string $domainId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $tenant = Tenant::query()->findOrFail($id);
        $this->admin->releaseDomain($this->domain($tenant, $domainId));

        return response()->json(['data' => $this->admin->show($tenant->refresh())]);
    }

    public function dns(string $id, string $domainId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $tenant = Tenant::query()->findOrFail($id);

        return response()->json(['data' => $this->admin->dnsCheck($this->domain($tenant, $domainId))]);
    }

    public function ingress(string $id, string $domainId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $tenant = Tenant::query()->findOrFail($id);

        return response()->json(['data' => $this->admin->provisionIngress($this->domain($tenant, $domainId))], 202);
    }

    public function identityProviders(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->admin->identityProviders(Tenant::query()->findOrFail($id))]);
    }

    public function storeIdentityProvider(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate([
            'externalTenantId' => ['required', 'string', 'max:64'], 'audience' => ['nullable', 'string', 'max:255'], 'clientId' => ['nullable', 'string', 'max:64'],
            'authorityHost' => ['nullable', 'string', 'max:120'], 'emailDomains' => ['nullable', 'array', 'max:20'], 'emailDomains.*' => ['string', 'max:120'],
        ]);

        return response()->json(['data' => $this->admin->addIdentityProvider(Tenant::query()->findOrFail($id), $data)], 201);
    }

    public function destroyIdentityProvider(string $id, string $providerId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $this->admin->removeIdentityProvider(Tenant::query()->findOrFail($id), $providerId);

        return response()->json(null, 204);
    }

    public function integration(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->admin->integration(Tenant::query()->findOrFail($id))]);
    }

    public function saveIntegration(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate(['allowedHosts' => ['nullable', 'array', 'max:50'], 'allowedHosts.*' => ['string', 'max:253'], 'axDataAreaId' => ['nullable', 'string', 'max:20']]);

        return response()->json(['data' => $this->admin->saveIntegration(Tenant::query()->findOrFail($id), $data)]);
    }

    public function usage(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->admin->usage(Tenant::query()->findOrFail($id))]);
    }

    public function storeFirstAdmin(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate(['name' => ['required', 'string', 'max:200'], 'email' => ['required', 'string', 'max:200'], 'username' => ['required', 'string', 'max:41']]);

        return response()->json(['data' => $this->admin->createFirstAdmin(Tenant::query()->findOrFail($id), $data)], 201)->header('Cache-Control', 'no-store, private');
    }

    // ---- acesso de suporte (break-glass) ----

    public function supportIndex(): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->support->list(), 'meta' => ['selfApproval' => (bool) config('bpm.support_access.self_approval', false), 'maxMinutes' => (int) config('bpm.support_access.max_minutes', 480), 'minJustification' => SupportAccessService::MIN_JUSTIFICATION]]);
    }

    public function supportRequest(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate(['justification' => ['required', 'string', 'max:2000'], 'minutes' => ['nullable', 'integer', 'min:1', 'max:100000']]);
        $access = $this->support->request(Tenant::query()->findOrFail($id), $this->user(), $data['justification'], isset($data['minutes']) ? (int) $data['minutes'] : null);

        return response()->json(['data' => $this->support->present($access->load('tenant:id,slug,name'))], 201);
    }

    public function supportApprove(string $accessId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->support->present($this->support->approve(TenantSupportAccess::query()->findOrFail($accessId), $this->user())->load('tenant:id,slug,name'))]);
    }

    public function supportReject(string $accessId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->support->present($this->support->reject(TenantSupportAccess::query()->findOrFail($accessId), $this->user())->load('tenant:id,slug,name'))]);
    }

    public function supportRevoke(string $accessId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->support->present($this->support->revoke(TenantSupportAccess::query()->findOrFail($accessId), $this->user())->load('tenant:id,slug,name'))]);
    }

    // ---- exportação e exclusão definitiva ----

    public function exports(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->admin->exports(Tenant::query()->findOrFail($id))]);
    }

    public function storeExport(Request $request, string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $data = $request->validate(['profile' => ['nullable', 'string', 'in:delivery,restore']]);
        $export = $this->admin->requestExport(Tenant::query()->findOrFail($id), $this->user(), (string) ($data['profile'] ?? 'delivery'));

        return response()->json(['data' => $this->admin->presentExport($export)], 202);
    }

    public function downloadExport(string $exportId): BinaryFileResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $export = TenantExport::query()->findOrFail($exportId);
        if ($export->status !== 'completed' || ! $export->path || ! is_file($export->path)) {
            throw ApiProblem::notFound('O pacote ainda não está pronto ou foi removido.');
        }
        AuditLogger::record('tenant.export_downloaded', 'tenant', $export->tenant_id, ['exportId' => $export->id, 'profile' => $export->profile]);

        return response()->download($export->path, 'tenant-'.$export->tenant_id.'-'.$export->profile.'.zip', ['Cache-Control' => 'no-store, private', 'Content-Type' => 'application/zip']);
    }

    public function purgeRequests(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->admin->purgeRequests(Tenant::query()->findOrFail($id))]);
    }

    public function requestPurge(string $id): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $r = $this->admin->requestPurge(Tenant::query()->findOrFail($id), $this->user());

        return response()->json(['data' => ['id' => $r->id, 'status' => $r->status]], 201);
    }

    public function approvePurge(string $purgeId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);
        $r = $this->admin->approvePurge(TenantPurgeRequest::query()->findOrFail($purgeId), $this->user());

        return response()->json(['data' => ['id' => $r->id, 'status' => $r->status]]);
    }

    public function executePurge(string $purgeId): JsonResponse
    {
        Gate::authorize(Permissions::PLATFORM_TENANTS_MANAGE);

        return response()->json(['data' => $this->admin->executePurge(TenantPurgeRequest::query()->findOrFail($purgeId))]);
    }

    private function domain(Tenant $tenant, string $domainId): TenantDomain
    {
        return TenantDomain::query()->where('tenant_id', $tenant->id)->findOrFail($domainId);
    }
}
