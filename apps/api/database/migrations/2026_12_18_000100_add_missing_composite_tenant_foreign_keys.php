<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Tabelas da plataforma (sem tenant_id). Cópia fixa de App\Tenancy\TenantTables::GLOBAL neste ponto. */
    private const GLOBAL = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'tenant', 'tenant_domain', 'tenant_support_access', 'tenant_export', 'tenant_purge_request',
        'backup_catalog', 'backup_job', 'audit_purge_guard',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $global = "'".implode("','", self::GLOBAL)."'";
        $fks = DB::select("
            select c.conrelid::regclass::text as child, ca.attname as col, c.confrelid::regclass::text as parent
            from pg_constraint c
            join pg_attribute ca on ca.attrelid = c.conrelid and ca.attnum = c.conkey[1]
            join pg_attribute pa on pa.attrelid = c.confrelid and pa.attnum = c.confkey[1]
            where c.contype = 'f' and array_length(c.conkey, 1) = 1 and pa.attname = 'id'
              and c.connamespace = current_schema()::regnamespace
              and c.conrelid::regclass::text not in ({$global}) and c.confrelid::regclass::text not in ({$global})
              and not exists (
                select 1 from pg_constraint t where t.contype = 'f' and t.conrelid = c.conrelid and t.confrelid = c.confrelid
                  and array_length(t.conkey, 1) = 2 and t.conkey[2] = c.conkey[1]
              )
            order by 1, 2
        ");
        $parents = [];
        foreach ($fks as $fk) {
            if (! isset($parents[$fk->parent])) {
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS \"{$fk->parent}_tenant_id_id_unique\" ON \"{$fk->parent}\" (tenant_id, id)");
                $parents[$fk->parent] = true;
            }
            $name = $this->name($fk->child, $fk->col);
            DB::statement("ALTER TABLE \"{$fk->child}\" ADD CONSTRAINT \"{$name}\" FOREIGN KEY (tenant_id, \"{$fk->col}\") REFERENCES \"{$fk->parent}\" (tenant_id, id) NOT VALID");
            DB::statement("ALTER TABLE \"{$fk->child}\" VALIDATE CONSTRAINT \"{$name}\"");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $targets = [
            ['service_account', 'user_id'],
            ['public_api_request', 'account_id'],
            ['webhook_delivery', 'subscription_id'],
            ['draft_edit_watch', 'definition_version_id'],
            ['draft_edit_watch', 'user_id'],
            ['user_notification', 'definition_version_id'],
        ];
        foreach ($targets as [$table, $col]) {
            $name = $this->name($table, $col);
            DB::statement("ALTER TABLE IF EXISTS \"{$table}\" DROP CONSTRAINT IF EXISTS \"{$name}\"");
        }
    }

    private function name(string $child, string $col): string
    {
        $name = "{$child}_{$col}_tenant_fk";

        return strlen($name) <= 63 ? $name : substr($name, 0, 50).'_'.substr(md5($name), 0, 6).'_tenant_fk';
    }
};
