<?php

namespace Tests\Feature;

use App\Models\BpmGroup;
use App\Models\Tenant;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantDB;
use App\Tenancy\TenantTables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use Tests\TestCase;

/** Escopo global de tenant nos models e no query builder (Fase 2, parte 3). */
class TenantScopeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $this->b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
        foreach ([[$this->a, 'compras'], [$this->b, 'compras'], [$this->b, 'rh']] as [$tenant, $key]) {
            DB::table('bpm_groups')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'key' => $key, 'name' => $key, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function enable(?Tenant $as = null): void
    {
        config(['bpm.tenancy.enabled' => 'true']);
        if ($as !== null) {
            app(TenantContext::class)->bind($as);
        }
    }

    public function test_disabled_mode_does_not_filter_anything(): void
    {
        // modo legado: um único tenant na prática; o escopo é inerte e não exige contexto
        $this->assertSame(3, BpmGroup::query()->where('key', '!=', 'nenhum')->count());
    }

    public function test_enabled_without_context_fails_closed_instead_of_returning_everything(): void
    {
        $this->enable();

        $this->expectException(LogicException::class);
        BpmGroup::query()->get();
    }

    public function test_enabled_shows_only_the_tenant_rows_and_hides_the_other_tenant_ids(): void
    {
        $this->enable($this->a);
        $otherId = DB::table('bpm_groups')->where('tenant_id', $this->b->id)->where('key', 'rh')->value('id');

        $this->assertSame(['compras'], BpmGroup::query()->pluck('key')->all());
        $this->assertNull(BpmGroup::find($otherId));
        $this->assertSame(1, TenantDB::table('bpm_groups')->count());
    }

    public function test_enabled_create_stamps_the_context_tenant_and_refuses_another_tenant(): void
    {
        $this->enable($this->a);

        $group = BpmGroup::create(['key' => 'ti', 'name' => 'TI']);
        $this->assertSame($this->a->id, DB::table('bpm_groups')->where('id', $group->id)->value('tenant_id'));

        $this->expectException(LogicException::class);
        $forged = new BpmGroup(['key' => 'x', 'name' => 'X']);
        $forged->setAttribute('tenant_id', $this->b->id);
        $forged->save();
    }

    public function test_stamp_always_writes_the_tenant_and_never_accepts_another_one_when_enabled(): void
    {
        // desligada: o tenant legado da instância (o código não depende mais do DEFAULT do banco)
        $legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $this->assertSame(['k' => 1, 'tenant_id' => $legacy->id], TenantDB::stamp(['k' => 1]));
        $this->assertSame(['k' => 1, 'tenant_id' => 'ja-definido'], TenantDB::stamp(['k' => 1, 'tenant_id' => 'ja-definido']));

        $this->enable($this->a);
        $this->assertSame(['k' => 1, 'tenant_id' => $this->a->id], TenantDB::stamp(['k' => 1]));
        $this->expectException(LogicException::class);
        TenantDB::stamp(['k' => 1, 'tenant_id' => $this->b->id]);
    }

    public function test_every_model_of_a_tenant_table_uses_the_trait_and_platform_models_do_not(): void
    {
        $wrong = [];
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App'.chr(92).'Models'.chr(92).basename($file, '.php');
            $ref = new ReflectionClass($class);
            if ($ref->isAbstract() || ! $ref->isSubclassOf(Model::class)) {
                continue;
            }
            $global = in_array((new $class)->getTable(), TenantTables::GLOBAL, true);
            $uses = in_array(BelongsToTenant::class, class_uses_recursive($class), true);
            if ($global === $uses) {
                $wrong[] = $class;
            }
        }

        $this->assertSame([], $wrong, 'Model de tabela de tenant sem BelongsToTenant (ou model de tabela global com ele).');
    }

    public function test_application_code_never_bypasses_the_scope_or_reads_tenant_tables_raw_without_review(): void
    {
        // DB::table('<tabela de tenant>') só nos arquivos revisados: operações deliberadamente entre tenants (expurgo de auditoria
        // por instância e estimativa de espaço do backup) ou o comando de reconciliação. O resto usa Eloquent ou TenantDB::table.
        $reviewed = ['Audit/AuditRetentionService.php', 'Backup/BackupRunner.php', 'Console/Commands/TenancyCommand.php', 'Tenancy/TenantAdmin.php'];
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace(chr(92), '/', substr($file->getPathname(), strlen(app_path()) + 1));
            $code = (string) file_get_contents($file->getPathname());
            if (str_contains($code, 'withoutGlobalScope')) {
                $offenders[] = "{$relative}: withoutGlobalScope";
            }
            if (in_array($relative, $reviewed, true)) {
                continue;
            }
            if (preg_match_all("/(?<![A-Za-z])DB::table\('([a-z_]+)'\)/", $code, $m)) {
                foreach ($m[1] as $table) {
                    if (! in_array($table, TenantTables::GLOBAL, true)) {
                        $offenders[] = "{$relative}: DB::table('{$table}')";
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'Use Eloquent ou TenantDB::table; DB::table de tabela de tenant exige revisão e entrada na lista do teste.');
    }
}
