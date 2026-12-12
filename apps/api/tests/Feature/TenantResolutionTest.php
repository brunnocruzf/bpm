<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

/** Resolução de tenant por Host (roadmap multi-tenant, Fase 1): inerte desligada, falha fechada ligada. */
class TenantResolutionTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(string $slug, string $status = Tenant::STATUS_ACTIVE): Tenant
    {
        return Tenant::create(['slug' => $slug, 'name' => strtoupper($slug), 'status' => $status]);
    }

    private function domain(Tenant $tenant, string $host, string $status = TenantDomain::STATUS_ACTIVE, bool $primary = true): TenantDomain
    {
        return $tenant->domains()->create(['hostname' => $host, 'status' => $status, 'is_primary' => $primary]);
    }

    private function enable(): void
    {
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.base_domain' => 'bpm.test']);
    }

    public function test_disabled_mode_ignores_the_host_completely(): void
    {
        $this->getJson('http://qualquer.host.test/api/v1/health')->assertOk()->assertJsonPath('status', 'UP');
    }

    public function test_resolves_by_exact_normalized_host(): void
    {
        $a = $this->tenant('a');
        $this->domain($a, 'a.bpm.test');

        $this->assertSame($a->id, app(TenantResolver::class)->resolve('A.BPM.TEST:8443')?->id);
        $this->assertNull(app(TenantResolver::class)->resolve('a.bpm.test.atacante.com'));
        $this->assertNull(app(TenantResolver::class)->resolve('b.bpm.test'));
        $this->assertNull(app(TenantResolver::class)->resolve(null));
    }

    public function test_enabled_serves_each_tenant_on_its_own_host_and_fails_closed_on_the_rest(): void
    {
        $this->enable();
        $a = $this->tenant('a');
        $this->domain($a, 'a.bpm.test');
        $b = $this->tenant('b', Tenant::STATUS_SUSPENDED);
        $this->domain($b, 'b.bpm.test');
        $c = $this->tenant('c');
        $this->domain($c, 'c.bpm.test', TenantDomain::STATUS_PENDING);

        $this->getJson('http://a.bpm.test/api/v1/health')->assertOk();

        // host inexistente, tenant suspenso e domínio pendente respondem exatamente igual (sem revelar se o host existe)
        $unknown = $this->getJson('http://x.bpm.test/api/v1/health');
        $unknown->assertNotFound()->assertJsonPath('code', 'not_found');
        foreach (['b.bpm.test', 'c.bpm.test'] as $host) {
            $response = $this->getJson("http://{$host}/api/v1/health");
            $response->assertNotFound();
            $this->assertSame($unknown->json('detail'), $response->json('detail'));
            $this->assertSame($unknown->json('code'), $response->json('code'));
        }
    }

    public function test_enabled_never_takes_the_tenant_from_a_client_header_or_query(): void
    {
        $this->enable();
        $a = $this->tenant('a');
        $this->domain($a, 'a.bpm.test');

        $this->getJson('http://x.bpm.test/api/v1/health?tenant_id='.$a->id.'&tenant=a', ['X-Tenant-Id' => $a->id, 'X-Tenant' => 'a'])->assertNotFound();
        // X-Forwarded-Host só vale quando o proxy é confiável; com multiempresa ligada o boot recusa "*" (guarda G7),
        // então em produção o cliente não consegue forjar o Host por esse cabeçalho.
    }

    public function test_up_is_tenant_agnostic(): void
    {
        $this->enable();

        $this->get('http://desconhecido.bpm.test/up')->assertOk();
    }

    public function test_context_is_immutable_and_has_no_implicit_current_tenant(): void
    {
        $a = $this->tenant('a');
        $b = $this->tenant('b');
        $context = new TenantContext;

        $this->assertFalse($context->has());
        try {
            $context->tenant();
            $this->fail('sem contexto deveria falhar, e não devolver null');
        } catch (LogicException) {
        }

        $context->bind($a);
        $context->bind($a);
        $this->assertSame($a->id, $context->id());
        $this->expectException(LogicException::class);
        $context->bind($b);
    }

    public function test_hostname_is_unique_case_insensitively_and_one_primary_per_tenant(): void
    {
        $a = $this->tenant('a');
        $b = $this->tenant('b');
        $this->domain($a, 'a.bpm.test');

        $this->expectException(QueryException::class);
        $b->domains()->create(['hostname' => 'A.BPM.TEST', 'status' => 'active', 'is_primary' => true]);
    }

    public function test_a_tenant_cannot_have_two_primary_domains(): void
    {
        $a = $this->tenant('a');
        $this->domain($a, 'a.bpm.test');

        $this->expectException(QueryException::class);
        $this->domain($a, 'a2.bpm.test');
    }

    public function test_slug_is_unique_case_insensitively_and_reserved_names_are_known(): void
    {
        $this->tenant('acme');

        $this->assertTrue(Tenant::isReservedSlug('ADMIN'));
        $this->assertFalse(Tenant::isReservedSlug('acme'));
        $this->expectException(QueryException::class);
        $this->tenant('ACME');
    }

    public function test_bootstrap_command_creates_the_legacy_tenant_idempotently_with_audit(): void
    {
        config(['bpm.organization.key' => 'tmsa', 'bpm.organization.name' => 'TMSA']);

        $this->artisan('bpm:tenancy', ['action' => 'bootstrap', '--host' => 'BPM.TMSA.IND.BR:443'])->assertSuccessful();
        $this->artisan('bpm:tenancy', ['action' => 'bootstrap', '--host' => 'bpm.tmsa.ind.br'])->assertSuccessful();

        $this->assertSame(1, Tenant::count());
        $this->assertSame(['bpm.tmsa.ind.br'], TenantDomain::pluck('hostname')->all());
        // a migração tenant_id já criou o tenant legado da organização: o bootstrap só acrescenta o domínio
        $this->assertSame(0, AuditEvent::where('action', 'tenant.created')->count());
        $this->assertSame(1, AuditEvent::where('action', 'tenant.domain_added')->count());
    }

    public function test_status_command_flags_a_forbidden_configuration(): void
    {
        config(['bpm.tenancy.enabled' => 'true']);

        $this->artisan('bpm:tenancy', ['action' => 'status'])->assertFailed();
    }
}
