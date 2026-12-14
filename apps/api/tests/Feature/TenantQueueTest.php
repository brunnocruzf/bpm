<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Tenancy\TenancyQueue;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\RecordTenantJob;
use Tests\TestCase;

/** Teste do worker (roadmap, teste 11): o contexto de tenant não vaza de um job para o seguinte no mesmo processo. */
class TenantQueueTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $this->b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
        RecordTenantJob::$seen = [];
        config(['queue.default' => 'database', 'queue.connections.database.queue' => 'default']);
    }

    private function enable(): void
    {
        config(['bpm.tenancy.enabled' => 'true']);
    }

    private function dispatchAs(Tenant $tenant): void
    {
        app(TenantContext::class)->runAs($tenant, fn () => app(Dispatcher::class)->dispatch(new RecordTenantJob));
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096])->assertSuccessful();
    }

    public function test_two_consecutive_jobs_of_different_tenants_in_the_same_worker_do_not_share_context(): void
    {
        $this->enable();
        $this->dispatchAs($this->a);
        $this->dispatchAs($this->b);
        $this->dispatchAs($this->a);
        $this->assertSame(3, DB::table('jobs')->count());
        $this->assertFalse(app(TenantContext::class)->has(), 'o dispatch não pode deixar contexto ligado');

        $this->work();

        $this->assertSame([$this->a->id, $this->b->id, $this->a->id], RecordTenantJob::$seen);
        $this->assertFalse(app(TenantContext::class)->has(), 'o worker não pode deixar o contexto do último job ligado');
    }

    public function test_dispatching_without_tenant_context_fails_closed(): void
    {
        $this->enable();

        $this->expectException(LogicException::class);
        RecordTenantJob::dispatch();
    }

    public function test_worker_refuses_a_job_without_tenant_in_the_payload(): void
    {
        $this->dispatchAs($this->a); // desligado: payload sem tenant
        $this->assertArrayNotHasKey(TenancyQueue::PAYLOAD_KEY, json_decode((string) DB::table('jobs')->value('payload'), true));

        $this->enable();
        $this->work();

        $this->assertSame([], RecordTenantJob::$seen);
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_worker_refuses_a_job_of_a_suspended_tenant(): void
    {
        $this->enable();
        $this->dispatchAs($this->b);
        $this->b->update(['status' => Tenant::STATUS_SUSPENDED]);

        $this->work();

        $this->assertSame([], RecordTenantJob::$seen);
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_disabled_mode_keeps_the_job_flow_untouched(): void
    {
        RecordTenantJob::dispatch();

        $this->work();

        $this->assertSame([null], RecordTenantJob::$seen);
    }
}
