<?php

namespace Tests\Feature;

use App\Integrations\Rest\HostResolver;
use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\TenantDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FakeDns;
use Tests\TestCase;

/** Console de tenants e domínios pela interface, só para a conta SuperAdmin (ADR-0046). */
class PlatformTenantApiTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Emergencia-TMSA-2026!x';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        config(['bpm.auth.superadmin.enabled' => true, 'bpm.auth.superadmin.allowed_ips' => [], 'bpm.auth.entra.tenant_id' => null, 'bpm.auth.entra.audiences' => []]);
        $file = tempnam(sys_get_temp_dir(), 'sa');
        file_put_contents($file, self::PASSWORD."\n");
        Artisan::call('bpm:superadmin', ['action' => 'set-password', '--username' => 'superadmin', '--password-file' => $file]);
        @unlink($file);
        $this->dns([]);
    }

    /** @param array<string, list<string>> $hosts */
    private function dns(array $hosts): void
    {
        $this->app->instance(HostResolver::class, new FakeDns($hosts));
    }

    private function superadmin(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $token = $this->postJson('/api/v1/auth/superadmin/login', ['username' => 'superadmin', 'password' => self::PASSWORD])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /** @return array<string, mixed> */
    private function create(string $name = 'Cliente Exemplo', string $slug = 'exemplo', ?string $hostname = 'exemplo.bpm.test'): array
    {
        return $this->superadmin()->postJson('/api/v1/platform/tenants', array_filter(['name' => $name, 'slug' => $slug, 'hostname' => $hostname]))->assertCreated()->json('data');
    }

    public function test_only_the_superadmin_account_reaches_the_console(): void
    {
        $this->as('admin')->getJson('/api/v1/platform/tenants')->assertForbidden();
        $this->as('admin')->postJson('/api/v1/platform/tenants', ['name' => 'X', 'slug' => 'xx'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson('/api/v1/platform/tenants')->assertUnauthorized();

        $this->superadmin()->getJson('/api/v1/platform/tenants')->assertOk()->assertJsonPath('meta.multiTenantEnabled', false);
        $this->assertTrue($this->superadmin()->getJson('/api/v1/me')->json('permissions.platformTenantsManage'));
        $this->assertFalse($this->as('admin')->getJson('/api/v1/me')->json('permissions.platformTenantsManage'));
    }

    public function test_it_lists_the_legacy_tenant_with_its_users(): void
    {
        $list = $this->superadmin()->getJson('/api/v1/platform/tenants')->assertOk()->json('data');

        $legacy = collect($list)->firstWhere('isLegacy', true);
        $this->assertNotNull($legacy);
        $this->assertSame(strtolower((string) config('bpm.organization.key')), $legacy['slug']);
        $this->assertGreaterThan(0, $legacy['users']);
    }

    public function test_it_creates_a_tenant_in_provisioning_with_a_pending_primary_domain_and_audits_it(): void
    {
        $tenant = $this->create();

        $this->assertSame('provisioning', $tenant['status']);
        $this->assertFalse($tenant['isLegacy']);
        $this->assertSame(0, $tenant['users']);
        $this->assertSame('exemplo.bpm.test', $tenant['domains'][0]['hostname']);
        $this->assertSame('pending', $tenant['domains'][0]['status']);
        $this->assertTrue($tenant['domains'][0]['isPrimary']);
        $this->assertSame(1, AuditEvent::where('action', 'tenant.created')->where('entity_id', $tenant['id'])->count());
        $this->assertSame(1, AuditEvent::where('action', 'tenant.domain_added')->count());
    }

    public function test_slug_rules_reserved_names_and_duplicates_are_refused(): void
    {
        $this->create();
        foreach ([['Outro', 'Exemplo'], ['Outro', 'admin'], ['Outro', 'a_b'], ['Outro', '-a'], ['Outro', 'API']] as [$name, $slug]) {
            $this->superadmin()->postJson('/api/v1/platform/tenants', ['name' => $name, 'slug' => $slug])->assertStatus(422)->assertJsonValidationErrors(['slug']);
        }
        $this->superadmin()->postJson('/api/v1/platform/tenants', ['name' => 'X', 'slug' => 'novo'])->assertStatus(422)->assertJsonValidationErrors(['name']);
    }

    public function test_hostname_rules(): void
    {
        $this->create();
        foreach (['exemplo.bpm.test', 'EXEMPLO.BPM.TEST:8443', 'sem-ponto', '10.1.2.3', 'a b.com', 'x/y.com'] as $bad) {
            $this->superadmin()->postJson('/api/v1/platform/tenants', ['name' => 'Outro', 'slug' => 'outro', 'hostname' => $bad])->assertStatus(422)->assertJsonValidationErrors(['hostname']);
        }
        $this->assertSame(1, Tenant::where('slug', 'exemplo')->count());
        $this->assertNull(Tenant::where('slug', 'outro')->first(), 'nada é criado quando o endereço é recusado');
    }

    public function test_with_a_base_domain_only_one_direct_label_under_it_is_allowed_and_reserved_labels_are_not(): void
    {
        config(['bpm.tenancy.base_domain' => 'tmsa.ind.br']);

        foreach (['cliente.outro.com', 'a.b.tmsa.ind.br', 'tmsa.ind.br', 'www.tmsa.ind.br', 'api.tmsa.ind.br'] as $bad) {
            $this->superadmin()->postJson('/api/v1/platform/tenants', ['name' => 'Cliente', 'slug' => 'cliente', 'hostname' => $bad])->assertStatus(422)->assertJsonValidationErrors(['hostname']);
        }
        $this->superadmin()->postJson('/api/v1/platform/tenants', ['name' => 'Cliente', 'slug' => 'cliente', 'hostname' => 'cliente.tmsa.ind.br'])->assertCreated();
    }

    public function test_a_tenant_can_be_renamed_and_the_change_is_audited(): void
    {
        $tenant = $this->create();

        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$tenant['id']}", ['name' => 'Cliente Novo Nome'])->assertOk()->assertJsonPath('data.name', 'Cliente Novo Nome');

        $this->assertSame(1, AuditEvent::where('action', 'tenant.updated')->count());
    }

    public function test_activating_the_tenant_needs_an_active_domain_and_the_domain_needs_dns_unless_forced(): void
    {
        $tenant = $this->create();
        $id = $tenant['id'];
        $domain = $tenant['domains'][0]['id'];

        // sem endereço ativo
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$id}/status", ['status' => 'active'])->assertStatus(409)->assertJsonPath('code', 'tenant_needs_active_domain');
        // DNS não resolve
        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$id}/domains/{$domain}", ['action' => 'activate'])->assertStatus(422)->assertJsonPath('code', 'dns_not_resolving');
        $this->superadmin()->getJson("/api/v1/platform/tenants/{$id}/domains/{$domain}/dns")->assertOk()->assertJsonPath('data.resolves', false);

        // DNS passa a resolver
        $this->dns(['exemplo.bpm.test' => ['203.0.113.10']]);
        $this->superadmin()->getJson("/api/v1/platform/tenants/{$id}/domains/{$domain}/dns")->assertOk()->assertJsonPath('data.resolves', true)->assertJsonPath('data.records.0', '203.0.113.10');
        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$id}/domains/{$domain}", ['action' => 'activate'])->assertOk()->assertJsonPath('data.domains.0.status', 'active');
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$id}/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame(['tenant.status_changed', 'tenant.domain_changed'], AuditEvent::whereIn('action', ['tenant.status_changed', 'tenant.domain_changed'])->orderBy('occurred_at')->pluck('action')->sortDesc()->values()->all());
    }

    public function test_the_domain_can_be_activated_without_dns_only_when_forced_and_it_is_recorded(): void
    {
        $tenant = $this->create();

        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$tenant['id']}/domains/{$tenant['domains'][0]['id']}", ['action' => 'activate', 'force' => true])->assertOk();

        $event = AuditEvent::where('action', 'tenant.domain_changed')->firstOrFail();
        $this->assertTrue($event->data['forced']);
    }

    public function test_status_transitions_are_restricted_and_the_legacy_tenant_is_protected(): void
    {
        $tenant = $this->create();
        $legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();

        // provisioning não suspende
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$tenant['id']}/status", ['status' => 'suspended'])->assertStatus(409)->assertJsonPath('code', 'tenant_invalid_transition');
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$tenant['id']}/status", ['status' => 'decommissioning'])->assertStatus(409)->assertJsonPath('code', 'tenant_invalid_transition');
        // o tenant legado não suspende nem arquiva
        $legacy->update(['status' => 'active']);
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$legacy->id}/status", ['status' => 'suspended'])->assertStatus(409)->assertJsonPath('code', 'tenant_legacy_protected');

        // cancelar um provisionamento arquiva e libera os endereços (a linha não é apagada)
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$tenant['id']}/status", ['status' => 'archived'])->assertOk()->assertJsonPath('data.status', 'archived')->assertJsonPath('data.domains.0.status', 'released');
        $this->assertSame(1, TenantDomain::where('hostname', 'exemplo.bpm.test')->count());
    }

    public function test_domains_can_be_added_made_primary_suspended_and_released_and_the_last_active_one_is_protected(): void
    {
        $this->dns(['a.bpm.test' => ['203.0.113.1'], 'b.bpm.test' => ['203.0.113.1']]);
        $tenant = $this->create('Cliente', 'cliente', 'a.bpm.test');
        $id = $tenant['id'];
        $a = $tenant['domains'][0]['id'];
        $b = $this->superadmin()->postJson("/api/v1/platform/tenants/{$id}/domains", ['hostname' => 'B.bpm.test'])->assertCreated()->json('data.domains.1.id');
        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$id}/domains/{$a}", ['action' => 'activate'])->assertOk();
        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$id}/domains/{$b}", ['action' => 'activate'])->assertOk();
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$id}/status", ['status' => 'active'])->assertOk();

        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$id}/domains/{$b}", ['action' => 'make_primary'])->assertOk()->assertJsonPath('data.domains.0.hostname', 'b.bpm.test')->assertJsonPath('data.domains.0.isPrimary', true);
        $this->assertSame(1, TenantDomain::where('tenant_id', $id)->where('is_primary', true)->count());

        // liberar um endereço ativo enquanto há outro ativo: ok; o último ativo de um tenant ativo é protegido
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$id}/domains/{$a}/release")->assertOk();
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$id}/domains/{$b}/release")->assertStatus(409)->assertJsonPath('code', 'domain_last_active');
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$id}/domains/{$a}/release")->assertStatus(409)->assertJsonPath('code', 'domain_invalid_transition');
    }

    public function test_a_released_domain_is_in_quarantine_for_other_tenants_and_returns_to_the_same_tenant(): void
    {
        $tenant = $this->create('Cliente', 'cliente', 'a.bpm.test');
        $domain = $tenant['domains'][0]['id'];
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$tenant['id']}/domains/{$domain}/release")->assertOk();
        $other = $this->superadmin()->postJson('/api/v1/platform/tenants', ['name' => 'Outro', 'slug' => 'outro'])->assertCreated()->json('data.id');

        $this->superadmin()->postJson("/api/v1/platform/tenants/{$other}/domains", ['hostname' => 'a.bpm.test'])->assertStatus(409)->assertJsonPath('code', 'domain_in_quarantine');
        // o mesmo tenant pode recadastrar; depois da quarentena outro tenant também pode, e a linha é reaproveitada, nunca duplicada
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$tenant['id']}/domains", ['hostname' => 'a.bpm.test'])->assertCreated();
        $this->assertSame(1, TenantDomain::where('hostname', 'a.bpm.test')->count());
    }

    public function test_a_domain_in_use_cannot_be_registered_again_and_a_domain_of_another_tenant_cannot_be_managed_by_the_wrong_tenant_id(): void
    {
        $a = $this->create('Cliente A', 'aa', 'a.bpm.test');
        $b = $this->create('Cliente B', 'bb', 'b.bpm.test');

        $this->superadmin()->postJson("/api/v1/platform/tenants/{$b['id']}/domains", ['hostname' => 'a.bpm.test'])->assertStatus(422)->assertJsonValidationErrors(['hostname']);
        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$b['id']}/domains/{$a['domains'][0]['id']}", ['action' => 'suspend'])->assertNotFound();
    }

    public function test_the_console_is_audited_with_the_superadmin_as_actor(): void
    {
        $this->create();

        $event = AuditEvent::where('action', 'tenant.created')->firstOrFail();
        $this->assertSame('superadmin', $event->actor_upn);
    }
}
