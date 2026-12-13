<?php

namespace Tests\Feature;

use App\Auth\EntraAuthConfig;
use App\Models\AppSetting;
use App\Models\Tenant;
use App\Support\ApiProblem;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Prefixo de objeto por tenant e Entra por tenant (roadmap, Fase 3, parte 2). */
class TenantStorageAndEntraTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $legacy;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $this->a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $this->b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
    }

    private function enable(): void
    {
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.legacy_key' => $this->legacy->slug]);
    }

    private function inTenant(Tenant $tenant, callable $fn): mixed
    {
        return app(TenantContext::class)->runAs($tenant, $fn);
    }

    public function test_disabled_mode_keeps_the_object_keys_untouched(): void
    {
        $this->assertSame('', TenantStorage::prefix());
        $this->assertSame('attachments/2026/12/x', TenantStorage::guard('attachments/2026/12/x'));
    }

    public function test_new_objects_get_the_tenant_prefix_and_other_tenants_keys_answer_as_missing(): void
    {
        $this->enable();
        $keyA = $this->inTenant($this->a, fn () => TenantStorage::prefix().'attachments/2026/12/uuid');

        $this->assertSame('tenants/'.$this->a->id.'/attachments/2026/12/uuid', $keyA);
        $this->assertSame($keyA, $this->inTenant($this->a, fn () => TenantStorage::guard($keyA)));
        $this->expectException(ApiProblem::class);
        $this->inTenant($this->b, fn () => TenantStorage::guard($keyA));
    }

    public function test_objects_from_before_multi_tenancy_belong_to_the_legacy_tenant_only(): void
    {
        $this->enable();

        $this->assertSame('attachments/2026/11/old', $this->inTenant($this->legacy, fn () => TenantStorage::guard('attachments/2026/11/old')));
        $this->expectException(ApiProblem::class);
        $this->inTenant($this->a, fn () => TenantStorage::guard('attachments/2026/11/old'));
    }

    public function test_every_object_key_is_built_with_the_tenant_prefix(): void
    {
        foreach (['Branding/BrandingAssetService.php', 'Docs/DocAssetService.php', 'Identity/UserPhotoService.php', 'Reports/ReportService.php', 'Runtime/AttachmentService.php'] as $file) {
            $code = (string) file_get_contents(app_path($file));
            $this->assertMatchesRegularExpression('/\$(key|objectKey) = .*TenantStorage::prefix\(\)/', $code, "{$file} monta a chave sem TenantStorage::prefix()");
        }
    }

    public function test_each_tenant_has_its_own_entra_config_and_a_new_tenant_never_falls_back_to_the_platform_one(): void
    {
        $this->enable();
        config(['bpm.auth.entra.tenant_id' => 'tid-da-plataforma', 'bpm.auth.entra.audiences' => ['api://plataforma']]);
        $this->inTenant($this->a, function () {
            DB::table('app_setting')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->a->id, 'key' => 'entra.auth',
                'value' => json_encode(['tenantId' => 'tid-do-cliente-a', 'apiAudience' => 'api://cliente-a', 'apiScope' => 'access_as_user']),
                'version' => 1, 'status' => AppSetting::CONFIGURED, 'activated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $forA = $this->inTenant($this->a, fn () => app(EntraAuthConfig::class)->effective());
        $forB = $this->inTenant($this->b, fn () => app(EntraAuthConfig::class)->effective());
        $forLegacy = $this->inTenant($this->legacy, fn () => app(EntraAuthConfig::class)->effective());

        $this->assertSame('tid-do-cliente-a', $forA['tenant_id']);
        $this->assertSame(['api://cliente-a'], array_values($forA['audiences']));
        $this->assertNull($forB['tenant_id'], 'tenant novo sem Entra próprio não herda o da plataforma');
        $this->assertSame([], $forB['audiences']);
        $this->assertSame('tid-da-plataforma', $forLegacy['tenant_id'], 'o tenant legado segue usando o ambiente');
    }
}
