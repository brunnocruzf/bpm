<?php

namespace Tests\Feature;

use App\Tenancy\TenancyBoot;
use RuntimeException;
use Tests\TestCase;

/** O migrate.sh roda `artisan migrate` como dono do banco: G4 e G6 (estado do banco) não podem impedir a própria migration. */
class TenancyMigrationRunTest extends TestCase
{
    private mixed $argv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->argv = $_SERVER['argv'] ?? null;
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.strategy' => 'shared+rls', 'bpm.tenancy.base_domain' => 'bpm.test',
            'bpm.tenancy.trusted_proxies' => '10.0.0.0/8', 'session.domain' => '']);
        TenancyBoot::reset();
    }

    protected function tearDown(): void
    {
        putenv('BPM_TENANCY_MIGRATING');
        $_SERVER['argv'] = $this->argv;
        TenancyBoot::reset();
        parent::tearDown();
    }

    public function test_without_the_marker_the_boot_still_refuses_rls_that_does_not_hold(): void
    {
        // SQLite não tem RLS: a guarda G6 recusa, como em produção sem o papel certo
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('G6');
        TenancyBoot::run();
    }

    public function test_the_migrate_run_marked_by_the_script_skips_only_the_database_state_guards(): void
    {
        putenv('BPM_TENANCY_MIGRATING=1');
        $_SERVER['argv'] = ['artisan', 'migrate', '--force'];

        $this->assertTrue(TenancyBoot::migrationRun());
        TenancyBoot::run();
        $this->addToAssertionCount(1);
    }

    public function test_the_marker_is_ignored_for_any_other_command_and_never_waives_the_config_guards(): void
    {
        putenv('BPM_TENANCY_MIGRATING=1');
        $_SERVER['argv'] = ['artisan', 'queue:work'];
        $this->assertFalse(TenancyBoot::migrationRun());

        $_SERVER['argv'] = ['artisan', 'migrate'];
        config(['bpm.tenancy.trusted_proxies' => '*']); // G7 continua valendo
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('G7');
        TenancyBoot::run();
    }
}
