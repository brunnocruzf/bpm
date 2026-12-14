<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Guarda estrutural (roadmap, teste 12): relação entre tabelas de tenant sem FK composta falha. Só no PostgreSQL. */
class CompositeForeignKeysTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_relation_between_tenant_tables_has_a_composite_foreign_key(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('FK composta só existe no PostgreSQL; verifique com: php artisan bpm:tenancy verify-fks');
        }

        $this->artisan('bpm:tenancy', ['action' => 'verify-fks'])->assertSuccessful();
    }

    public function test_the_verifier_is_a_noop_outside_postgresql(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->markTestSkipped('só vale fora do PostgreSQL');
        }

        $this->artisan('bpm:tenancy', ['action' => 'verify-fks'])->expectsOutputToContain('só no PostgreSQL')->assertSuccessful();
    }
}
