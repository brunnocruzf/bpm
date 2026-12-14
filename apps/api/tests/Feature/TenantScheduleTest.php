<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantSchedule;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Comandos agendados de tenant rodam uma vez por tenant ativo, com contexto (roadmap, Fase 3). */
class TenantScheduleTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string|null> */
    public static array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$seen = [];
        Artisan::command('bpm:tenant-probe', function () {
            TenantScheduleTest::$seen[] = app(TenantContext::class)->has() ? app(TenantContext::class)->id() : null;
        });
    }

    private function run_event(string $name): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === $name);
        $this->assertNotNull($event, 'evento agendado não encontrado');
        $event->run(app());
    }

    public function test_disabled_mode_registers_a_plain_command(): void
    {
        $event = TenantSchedule::command('bpm:tenant-probe');

        $this->assertStringContainsString('bpm:tenant-probe', (string) $event->command);
    }

    public function test_enabled_mode_runs_the_command_once_per_active_tenant_with_context_and_skips_suspended(): void
    {
        $a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
        Tenant::create(['slug' => 'c', 'name' => 'C', 'status' => 'suspended']);
        Tenant::query()->whereRaw("lower(slug) = 'tmsa'")->update(['status' => 'archived']);
        config(['bpm.tenancy.enabled' => 'true']);

        TenantSchedule::command('bpm:tenant-probe');
        $this->run_event('bpm:tenant-probe');

        $this->assertSame([$a->id, $b->id], self::$seen);
        $this->assertFalse(app(TenantContext::class)->has(), 'o contexto não pode sobrar depois do agendamento');
    }
}
