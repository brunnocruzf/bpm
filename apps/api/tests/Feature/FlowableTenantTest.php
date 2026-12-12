<?php

namespace Tests\Feature;

use App\Engine\FlowableRestClient;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\TestCase;

/** tenantId em todas as chamadas ao Flowable (roadmap, Fase 3): o engine não impõe fronteira, quem não filtra vê tudo. */
class FlowableTenantTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
    }

    private function enable(): void
    {
        config(['bpm.tenancy.enabled' => 'true']);
        app(TenantContext::class)->bind($this->a);
    }

    /** @return list<Request> */
    private function sent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])->values()->all();
    }

    public function test_disabled_mode_sends_no_tenant(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);

        app(FlowableRestClient::class)->findProcessByBusinessKey('2026/0001');

        foreach ($this->sent() as $request) {
            $this->assertStringNotContainsString('tenantId', $request->url());
        }
    }

    public function test_enabled_mode_carries_the_tenant_in_deploy_and_every_lookup(): void
    {
        $this->enable();
        Http::fake([
            '*repository/deployments*' => Http::response(['id' => 'd1', 'data' => [['id' => 'd1']]]),
            '*repository/process-definitions*' => Http::response(['data' => [['id' => 'def1']]]),
            '*' => Http::response(['data' => []]),
        ]);
        $client = app(FlowableRestClient::class);

        $client->deploy('compras:v1:abc', 'compras.bpmn20.xml', '<xml/>');
        $client->findDeploymentByName('compras:v1:abc');
        $client->findProcessByBusinessKey('2026/0001');
        $client->activeTasks('pi-1');
        $client->acquireJobs('tmsa-integration', 5, 'PT1M', 'w1');
        $client->externalJobs('tmsa-integration');

        $requests = array_values(array_filter($this->sent(), fn (Request $r) => ! str_contains($r->url(), 'process-definitions') && ! str_contains($r->url(), 'actuator')));
        $this->assertNotEmpty($requests);
        foreach ($requests as $request) {
            $carriesTenant = str_contains($request->url(), 'tenantId='.$this->a->id) || ($request->data()['tenantId'] ?? null) === $this->a->id;
            $this->assertTrue($carriesTenant, 'Sem tenantId: '.$request->method().' '.$request->url());
        }
    }

    public function test_a_task_of_another_tenant_or_without_tenant_is_treated_as_missing(): void
    {
        $this->enable();
        Http::fake([
            '*runtime/tasks/own' => Http::response(['id' => 'own', 'tenantId' => $this->a->id]),
            '*runtime/tasks/other' => Http::response(['id' => 'other', 'tenantId' => 'outro-tenant']),
            '*runtime/tasks/legacy' => Http::response(['id' => 'legacy']),
        ]);
        $client = app(FlowableRestClient::class);

        $this->assertSame('own', $client->getTask('own')['id']);
        $this->assertNull($client->getTask('other'));
        $this->assertNull($client->getTask('legacy'));
    }

    public function test_enabled_without_context_makes_no_call_to_the_engine(): void
    {
        config(['bpm.tenancy.enabled' => 'true']);
        Http::fake();

        try {
            app(FlowableRestClient::class)->findProcessByBusinessKey('2026/0001');
            $this->fail('devia recusar sem tenant');
        } catch (LogicException) {
        }

        Http::assertNothingSent();
    }
}
