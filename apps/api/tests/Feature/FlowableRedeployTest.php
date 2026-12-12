<?php

namespace Tests\Feature;

use App\Engine\FlowableRestClient;
use App\Models\AuditEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** D6: reimplantação das definições ativas do tenant legado com o tenantId (o engine não reescreve o tenant de um deployment). */
class FlowableRedeployTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $legacy;

    private ProcessDefinitionVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $catalog = ProcessCatalog::create(['key' => 'compras', 'name' => 'Compras', 'category' => 'Suprimentos', 'status' => 'active', 'instance_prefix' => 'CP']);
        $this->version = ProcessDefinitionVersion::create(['catalog_id' => $catalog->id, 'version' => 2, 'status' => 'published']);
        $this->version->forceFill(['bpmn_xml' => '<definitions/>', 'hash' => str_repeat('ab', 32), 'engine_deployment_id' => 'dep-old', 'engine_definition_id' => 'def-old:1:x'])->save();
        $catalog->update(['current_published_version_id' => $this->version->id]);
    }

    /** @param  list<array<string,mixed>>  $existing */
    private function fakeEngine(array $existing = []): void
    {
        Http::fake([
            '*repository/process-definitions*' => Http::response(['data' => [['id' => 'def-new:1:y']]]),
            '*repository/deployments*' => fn (Request $r) => $r->method() === 'POST'
                ? Http::response(['id' => 'dep-new', 'tenantId' => $this->legacy->id])
                : Http::response(['data' => $existing]),
            '*' => Http::response([]),
        ]);
    }

    public function test_dry_run_only_shows_the_plan_and_changes_nothing(): void
    {
        $this->fakeEngine();

        $this->artisan('bpm:tenancy', ['action' => 'flowable-redeploy'])->expectsOutputToContain('compras')->expectsOutputToContain('nada foi alterado')->assertSuccessful();

        $this->assertSame('dep-old', $this->version->fresh()->engine_deployment_id);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    }

    public function test_apply_redeploys_with_the_tenant_points_the_version_and_audits_the_previous_ids(): void
    {
        $this->fakeEngine();

        $this->artisan('bpm:tenancy', ['action' => 'flowable-redeploy', '--apply' => true])->assertSuccessful();

        $fresh = $this->version->fresh();
        $this->assertSame('dep-new', $fresh->engine_deployment_id);
        $this->assertSame('def-new:1:y', $fresh->engine_definition_id);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'tenantId='.$this->legacy->id) && str_contains($r->url(), 'deploymentName=compras'));
        $event = AuditEvent::where('action', 'engine.tenant_redeployed')->firstOrFail();
        $this->assertSame('dep-old', $event->data['previousDeploymentId']);
        $this->assertSame('dep-new', $event->data['deploymentId']);
    }

    public function test_it_is_idempotent_and_reuses_a_tenant_deployment_that_already_exists(): void
    {
        $this->fakeEngine(existing: [['id' => 'dep-new']]);

        $this->artisan('bpm:tenancy', ['action' => 'flowable-redeploy', '--apply' => true])->assertSuccessful();

        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), 'repository/deployments'));
        $this->assertSame('dep-new', $this->version->fresh()->engine_deployment_id);
    }

    public function test_untenanted_engine_data_belongs_to_the_legacy_tenant_only(): void
    {
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.legacy_key' => $this->legacy->slug]);
        $other = Tenant::create(['slug' => 'outro', 'name' => 'Outro', 'status' => 'active']);
        Http::fake(['*runtime/tasks/old' => Http::response(['id' => 'old'])]);
        $context = app(TenantContext::class);

        $this->assertSame('old', $context->runAs($this->legacy, fn () => app(FlowableRestClient::class)->getTask('old'))['id']);
        $this->assertNull($context->runAs($other, fn () => app(FlowableRestClient::class)->getTask('old')));
    }
}
