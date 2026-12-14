<?php

namespace Tests\Feature;

use App\Integrations\Rest\HostResolver;
use App\Jobs\ExportTenantJob;
use App\Models\Tenant;
use App\Models\TenantExport;
use App\Models\TenantPurgeRequest;
use App\Models\TenantSupportAccess;
use App\Tenancy\DataFoundation;
use App\Tenancy\SupportAccessService;
use App\Tenancy\TenancyStatus;
use App\Tenancy\TenantAdmin;
use App\Tenancy\TenantExporter;
use App\Tenancy\TenantImporter;
use App\Tenancy\TenantRls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeDns;
use Tests\TestCase;

/** Console de tenants, parte operacional (MT-11 a MT-14, MT-16): identidade, integração, uso, suporte, exportação, restauração, exclusão. */
class PlatformTenantOperationsTest extends TestCase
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
        $this->app->instance(HostResolver::class, new FakeDns(['cliente.bpm.test' => ['10.0.0.5']]));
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

    /** @return array<string, mixed> um tenant ativo com um endereço ativo */
    private function activeTenant(): array
    {
        $tenant = $this->superadmin()->postJson('/api/v1/platform/tenants', ['name' => 'Cliente', 'slug' => 'cliente', 'hostname' => 'cliente.bpm.test'])->assertCreated()->json('data');
        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$tenant['id']}/domains/{$tenant['domains'][0]['id']}", ['action' => 'activate'])->assertOk();
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$tenant['id']}/status", ['status' => 'active'])->assertOk();

        return $tenant;
    }

    private function moveTo(string $id, string $to, int $expect = 200): void
    {
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$id}/status", ['status' => $to])->assertStatus($expect);
    }

    public function test_it_manages_identity_providers_and_the_integration_policy(): void
    {
        $t = $this->activeTenant();
        $guid = '22222222-2222-2222-2222-222222222222';

        $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/identity-providers", ['externalTenantId' => 'nao-e-guid'])->assertStatus(422);
        $created = $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/identity-providers", ['externalTenantId' => strtoupper($guid), 'emailDomains' => ['Cliente.com.br']])->assertCreated()->json('data');
        $this->assertSame($guid, $created['externalTenantId']);
        $this->assertSame(['cliente.com.br'], $created['emailDomains']);
        $this->assertCount(1, $this->superadmin()->getJson("/api/v1/platform/tenants/{$t['id']}/identity-providers")->assertOk()->json('data'));
        $this->superadmin()->deleteJson("/api/v1/platform/tenants/{$t['id']}/identity-providers/{$created['id']}")->assertNoContent();
        $this->assertCount(0, $this->superadmin()->getJson("/api/v1/platform/tenants/{$t['id']}/identity-providers")->json('data'));

        config(['bpm.integrations.allowed_hosts' => ['ax.exemplo.test']]);
        $this->superadmin()->putJson("/api/v1/platform/tenants/{$t['id']}/integration", ['allowedHosts' => ['evil.test']])->assertStatus(422);
        $this->superadmin()->putJson("/api/v1/platform/tenants/{$t['id']}/integration", ['allowedHosts' => ['AX.exemplo.test'], 'axDataAreaId' => 'ims'])->assertOk()->assertJsonPath('data.axDataAreaId', 'IMS');
        $this->superadmin()->getJson("/api/v1/platform/tenants/{$t['id']}/integration")->assertOk()->assertJsonPath('data.allowedHosts.0', 'ax.exemplo.test');
    }

    public function test_the_first_admin_gets_a_one_time_activation_link_and_the_usage_panel_counts_the_tenant(): void
    {
        $t = $this->activeTenant();
        $res = $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/first-admin", ['name' => 'Ana Admin', 'email' => 'ana@cliente.com.br', 'username' => 'ana.admin'])->assertCreated();
        $res->assertHeader('Cache-Control');
        $this->assertStringContainsString('cliente.bpm.test', $res->json('data.activationUrl'));
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/first-admin", ['name' => 'Ana Admin', 'email' => 'ana@cliente.com.br', 'username' => 'ana.admin'])->assertStatus(422);
        $this->superadmin()->getJson("/api/v1/platform/tenants/{$t['id']}/usage")->assertOk()->assertJsonPath('data.users', 1)->assertJsonPath('data.activeUsers', 0);
    }

    public function test_support_access_needs_a_second_operator_and_expires(): void
    {
        $t = $this->activeTenant();
        $short = $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/support-access", ['justification' => 'curto']);
        $short->assertStatus(422);
        $req = $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/support-access", ['justification' => 'Chamado 123: conferir a configuração do fluxo de compras', 'minutes' => 30])->assertCreated()->json('data');

        $this->superadmin()->postJson("/api/v1/platform/support-access/{$req['id']}/approve")->assertForbidden()->assertJsonPath('code', 'support_self_approval');
        $this->assertSame('pending', $this->superadmin()->getJson('/api/v1/platform/support-access')->assertOk()->json('data.0.status'));

        // aprovado por outro operador, o acesso vale pelo prazo e depois expira
        $approved = app(SupportAccessService::class)->approve(TenantSupportAccess::query()->findOrFail($req['id']), $this->dev('admin'));
        $this->assertTrue($approved->isActive());
        $this->travel(31)->minutes();
        $this->assertFalse($approved->refresh()->isActive());
        $this->assertSame('expired', $this->superadmin()->getJson('/api/v1/platform/support-access')->json('data.0.status'));
    }

    public function test_archiving_needs_a_verified_export_and_the_purge_needs_two_operators(): void
    {
        Queue::fake();
        $t = $this->activeTenant();
        $this->moveTo($t['id'], 'suspended');
        $this->moveTo($t['id'], 'decommissioning');

        // sem exportação verificada não arquiva
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/status", ['status' => 'archived'])->assertStatus(409)->assertJsonPath('code', 'tenant_export_required');

        $export = $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/exports", ['profile' => 'delivery'])->assertStatus(202)->json('data');
        Queue::assertPushed(ExportTenantJob::class);
        (new ExportTenantJob($export['id']))->handle(app(TenantExporter::class), app(TenantImporter::class));
        $done = TenantExport::query()->findOrFail($export['id']);
        $this->assertSame('completed', $done->status, (string) $done->error);
        $this->assertNotNull($done->verified_at);
        $this->assertFileExists($done->path);
        $this->superadmin()->get("/api/v1/platform/exports/{$export['id']}/download")->assertOk();

        $this->moveTo($t['id'], 'archived');

        // exclusão: quem pede não aprova
        $req = $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/purge")->assertCreated()->json('data');
        $this->superadmin()->postJson("/api/v1/platform/purge/{$req['id']}/execute")->assertStatus(409)->assertJsonPath('code', 'purge_not_approved');
        $this->superadmin()->postJson("/api/v1/platform/purge/{$req['id']}/approve")->assertForbidden()->assertJsonPath('code', 'purge_self_approval');
        app(TenantAdmin::class)->approvePurge(TenantPurgeRequest::query()->findOrFail($req['id']), $this->dev('admin'));
        $result = $this->superadmin()->postJson("/api/v1/platform/purge/{$req['id']}/execute")->assertOk()->json('data');
        $this->assertArrayHasKey('rows', $result);
        $this->assertSame('executed', TenantPurgeRequest::query()->findOrFail($req['id'])->status);

        @unlink($done->path);
    }

    public function test_the_legacy_tenant_can_never_be_purged(): void
    {
        $legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $legacy->forceFill(['status' => Tenant::STATUS_ARCHIVED])->save();

        $this->superadmin()->postJson("/api/v1/platform/tenants/{$legacy->id}/purge")->assertStatus(409);
    }

    public function test_export_then_import_restores_the_tenant_rows_and_leaves_the_others_alone(): void
    {
        $legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $users = TenantRls::withoutRls('teste', fn () => DB::table('users')->where('tenant_id', $legacy->id)->count());
        $this->assertGreaterThan(0, $users);

        $dir = sys_get_temp_dir().'/bpm-export-'.uniqid();
        $manifest = app(TenantExporter::class)->export($legacy, $dir, true);
        $this->assertGreaterThanOrEqual($users, $manifest['totalRows']);
        app(TenantImporter::class)->verify($dir, app(TenantImporter::class)->readManifest($dir));

        // adulterar um arquivo do pacote precisa ser detectado
        $file = collect(glob($dir.'/*.jsonl') ?: [])->first();
        if ($file !== null) {
            file_put_contents($file, "\n".'{"adulterado":true}', FILE_APPEND);
            $this->expectException(\Throwable::class);
            app(TenantImporter::class)->verify($dir, app(TenantImporter::class)->readManifest($dir));
        }
    }

    public function test_the_boot_guard_g4_reads_the_real_schema(): void
    {
        DataFoundation::reset();
        $this->assertTrue(DataFoundation::ready(), implode('; ', DataFoundation::problems()));

        $summary = TenancyStatus::summary();
        $this->assertSame('disabled', $summary['mode']);
        $this->assertTrue($summary['dataFoundation']);
        $this->assertFalse($summary['divergence']);
        $this->assertArrayNotHasKey('tenants', $summary, 'o health não lista tenants');

        $meta = $this->superadmin()->getJson('/api/v1/platform/tenants')->assertOk()->json('meta.readiness');
        $this->assertTrue($meta['dataFoundation']);
    }

    public function test_a_purged_tenant_comes_back_from_its_restore_export_and_the_other_tenant_is_untouched(): void
    {
        $t = $this->activeTenant();
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/first-admin", ['name' => 'Ana Admin', 'email' => 'ana@cliente.com.br', 'username' => 'ana.admin'])->assertCreated();
        $legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $count = fn (string $tenantId, string $table = 'users') => TenantRls::withoutRls('teste de restauração', fn () => DB::table($table)->where('tenant_id', $tenantId)->count());
        $legacyUsers = $count($legacy->id);
        $this->assertSame(1, $count($t['id']));

        $dir = sys_get_temp_dir().'/bpm-restore-'.uniqid();
        $manifest = app(TenantExporter::class)->export(Tenant::query()->findOrFail($t['id']), $dir, true);
        $this->assertGreaterThanOrEqual(1, $manifest['totalRows']);

        app(TenantImporter::class)->purge(Tenant::query()->findOrFail($t['id']));
        $this->assertSame(0, $count($t['id']), 'a exclusão apaga os dados do tenant');
        $this->assertSame($legacyUsers, $count($legacy->id), 'a exclusão não toca em outro tenant');

        $report = TenantRls::withoutRls('teste de restauração', fn () => app(TenantImporter::class)->import($dir, false, true));
        $this->assertSame([], $report['problems']);
        $this->assertSame(1, $count($t['id']), 'a restauração devolve os dados do tenant');
        $this->assertSame($legacyUsers, $count($legacy->id));
        File::deleteDirectory($dir);
    }

    public function test_the_audit_of_an_operation_on_a_client_belongs_to_the_operator_tenant_not_to_the_client(): void
    {
        $t = $this->activeTenant();
        $legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $legacy->domains()->create(['hostname' => 'plataforma.bpm.test', 'status' => 'active', 'is_primary' => true]);
        $headers = $this->superadmin();
        // multiempresa ligada, requisição pelo host da plataforma: o ator (SuperAdmin) é do tenant da plataforma
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.base_domain' => 'bpm.test']);
        $base = "http://plataforma.bpm.test/api/v1/platform/tenants/{$t['id']}";
        $operator = TenantRls::withoutRls('teste', fn () => DB::table('users')->where('auth_source', 'superadmin')->value('id'));

        $idp = $headers->postJson("$base/identity-providers", ['externalTenantId' => '33333333-3333-3333-3333-333333333333'])->assertCreated()->json('data');
        $headers->putJson("$base/integration", ['allowedHosts' => [], 'axDataAreaId' => 'ABC'])->assertOk();
        $headers->postJson("$base/first-admin", ['name' => 'Ana Admin', 'email' => 'ana@cliente.com.br', 'username' => 'ana.admin'])->assertCreated();
        $headers->deleteJson("$base/identity-providers/{$idp['id']}")->assertNoContent();

        $events = TenantRls::withoutRls('teste', fn () => DB::table('audit_event')->whereIn('action', ['tenant.idp_added', 'tenant.integration_changed', 'tenant.first_admin_created', 'tenant.idp_removed'])->get());
        $this->assertCount(4, $events);
        foreach ($events as $event) {
            $this->assertSame($legacy->id, $event->tenant_id, "{$event->action}: a auditoria do operador não pode nascer no tenant do cliente");
            $this->assertSame($operator, $event->actor_id);
        }
    }
}
