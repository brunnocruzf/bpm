<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantIdentityProvider;
use App\Models\TenantIntegration;
use App\Support\ApiProblem;
use App\Tenancy\BootGuard;
use App\Tenancy\TenancyConfig;
use App\Tenancy\TenantCache;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Roteiro T1–T13 do threat model (roadmap, seção 11.2) como testes negativos: o que NÃO pode acontecer entre dois tenants.
 * Os cenários que já têm prova em outra suíte aparecem no mapa de cobertura, que falha se a referência sumir.
 */
class TenantNegativeIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::create(['slug' => 'alfa', 'name' => 'Alfa', 'status' => Tenant::STATUS_ACTIVE]);
        $this->a->domains()->create(['hostname' => 'alfa.bpm.test', 'status' => TenantDomain::STATUS_ACTIVE, 'is_primary' => true]);
        $this->b = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'status' => Tenant::STATUS_ACTIVE]);
        $this->b->domains()->create(['hostname' => 'beta.bpm.test', 'status' => TenantDomain::STATUS_ACTIVE, 'is_primary' => true]);
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.base_domain' => 'bpm.test']);
    }

    private function inTenant(Tenant $tenant, callable $fn): mixed
    {
        return app(TenantContext::class)->runAs($tenant, $fn);
    }

    public function test_t3_trusting_any_proxy_is_refused_at_boot_because_it_would_let_the_client_forge_the_host(): void
    {
        $violations = fn (string $proxies) => (function () use ($proxies) {
            config(['bpm.tenancy.trusted_proxies' => $proxies]);

            return BootGuard::violations(TenancyConfig::fromConfig(), true, true, 2, true);
        })();

        $this->assertNotEmpty(array_filter($violations('*'), fn ($v) => str_starts_with($v, 'G7')), 'proxy "*" com multiempresa ligada precisa ser recusado');
        $this->assertEmpty(array_filter($violations('10.0.0.0/8'), fn ($v) => str_starts_with($v, 'G7')), 'faixa explícita do ingress é aceita');
    }

    public function test_t4_a_token_from_another_identity_provider_is_refused_for_this_tenant(): void
    {
        $this->inTenant($this->a, fn () => TenantIdentityProvider::create(['tenant_id' => $this->a->id, 'kind' => 'entra', 'external_tenant_id' => '11111111-1111-1111-1111-111111111111', 'issuer' => 'https://login.microsoftonline.com/11111111-1111-1111-1111-111111111111/v2.0', 'authority_host' => 'login.microsoftonline.com', 'status' => 'active']));

        $this->inTenant($this->a, fn () => TenantIdentityProvider::assertAllowed('11111111-1111-1111-1111-111111111111'));
        $this->expectException(RuntimeException::class);
        $this->inTenant($this->b, fn () => TenantIdentityProvider::assertAllowed('11111111-1111-1111-1111-111111111111'));
    }

    public function test_t5_cache_keys_never_collide_between_tenants(): void
    {
        $keyA = $this->inTenant($this->a, fn () => TenantCache::prefix().'setting:branding');
        $keyB = $this->inTenant($this->b, fn () => TenantCache::prefix().'setting:branding');

        $this->assertNotSame($keyA, $keyB);
        $this->assertStringContainsString($this->a->id, $keyA);
        $this->assertStringNotContainsString($this->a->id, $keyB);
    }

    public function test_t8_a_blob_key_of_another_tenant_answers_as_missing(): void
    {
        $key = $this->inTenant($this->a, fn () => TenantStorage::prefix().'anexos/segredo.pdf');

        $this->assertSame($key, $this->inTenant($this->a, fn () => TenantStorage::guard($key)));
        $this->expectException(ApiProblem::class);
        $this->inTenant($this->b, fn () => TenantStorage::guard($key));
    }

    public function test_t8_a_pre_tenant_blob_key_is_visible_only_to_the_legacy_tenant(): void
    {
        $this->expectException(ApiProblem::class);
        $this->inTenant($this->b, fn () => TenantStorage::guard('anexos/antigo.pdf'));
    }

    public function test_t11_an_integration_host_needs_the_tenant_own_allowlist(): void
    {
        $this->inTenant($this->a, fn () => TenantIntegration::create(['tenant_id' => $this->a->id, 'allowed_hosts' => ['ax.alfa.test'], 'ax_data_area_id' => 'ALFA']));

        $this->assertTrue($this->inTenant($this->a, fn () => TenantIntegration::hostAllowed('ax.alfa.test')));
        $this->assertFalse($this->inTenant($this->b, fn () => TenantIntegration::hostAllowed('ax.alfa.test')), 'o host liberado para A não vale para B');
        $this->assertNull($this->inTenant($this->b, fn () => TenantIntegration::dataAreaId()), 'a legal entity de A não aparece para B');
    }

    public function test_t12_unknown_host_and_suspended_tenant_answer_identically(): void
    {
        $this->b->forceFill(['status' => Tenant::STATUS_SUSPENDED])->save();
        $unknown = $this->getJson('http://nao-existe.bpm.test/api/v1/health');
        $suspended = $this->getJson('http://beta.bpm.test/api/v1/health');

        $unknown->assertNotFound();
        $suspended->assertNotFound();
        $strip = fn (array $body) => array_diff_key($body, ['correlationId' => 1]);
        $this->assertSame($strip($unknown->json()), $strip($suspended->json()));
    }

    /** @return array<string, array{0: string, 1: string}> cenário → [classe de teste, método] */
    public static function coverage(): array
    {
        return [
            'T1 consulta sem escopo (escopo global + RLS)' => [TenantScopeTest::class, 'test_enabled_shows_only_the_tenant_rows_and_hides_the_other_tenant_ids'],
            'T1 consulta crua revisada' => [TenantScopeTest::class, 'test_application_code_never_bypasses_the_scope_or_reads_tenant_tables_raw_without_review'],
            'T2 id de outro tenant (rotas)' => [TenantRouteIsolationTest::class, 'test_a_user_of_another_tenant_never_reaches_the_original_tenant_data_by_id'],
            'T2 FK composta e unicidade por tenant' => [TenantUniqueKeysTest::class, 'test_two_tenants_can_use_the_same_business_key_but_one_tenant_cannot_repeat_it'],
            'T6 fila com contexto limpo entre jobs' => [TenantQueueTest::class, 'test_two_consecutive_jobs_of_different_tenants_in_the_same_worker_do_not_share_context'],
            'T7 Flowable por tenant' => [FlowableTenantTest::class, 'test_enabled_mode_carries_the_tenant_in_deploy_and_every_lookup'],
            'T9 chaves de arquivo e temporários por tenant' => [TenantStorageAndEntraTest::class, 'test_every_object_key_is_built_with_the_tenant_prefix'],
            'T10 operador só entra por break-glass (console só do SuperAdmin)' => [PlatformTenantApiTest::class, 'test_only_the_superadmin_account_reaches_the_console'],
            'T13 sessão do pool (RLS, SET LOCAL)' => [TenantRlsTest::class, 'test_an_aborted_transaction_never_leaves_the_tenant_behind'],
        ];
    }

    public function test_the_coverage_map_points_at_tests_that_still_exist(): void
    {
        $missing = [];
        foreach (self::coverage() as $scenario => [$class, $method]) {
            if (! class_exists($class) || ! method_exists($class, $method)) {
                $missing[] = "$scenario → $class::$method";
            }
        }

        $this->assertSame([], $missing, "Cenários do threat model cuja prova sumiu ou foi renomeada:\n".implode("\n", $missing));
    }
}
