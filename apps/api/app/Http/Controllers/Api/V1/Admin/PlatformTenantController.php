<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Authorization\Permissions;
use App\Http\Controllers\Api\V1\ApiController;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Support\ApiProblem;
use App\Tenancy\TenantAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Console da plataforma: cadastro de tenants e domínios pela interface, só para a conta SuperAdmin (Gate platform.tenants.manage).
 * Nada aqui ativa a multiempresa: só cadastra e prepara. As regras ficam em App\Tenancy\TenantAdmin.
 */
class PlatformTenantController extends ApiController
{
    public function __construct(private readonly TenantAdmin $admin) {}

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
        $data = $request->validate(['status' => ['required', 'string', 'in:active,suspended,archived']]);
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

    private function domain(Tenant $tenant, string $domainId): TenantDomain
    {
        return TenantDomain::query()->where('tenant_id', $tenant->id)->findOrFail($domainId);
    }
}
