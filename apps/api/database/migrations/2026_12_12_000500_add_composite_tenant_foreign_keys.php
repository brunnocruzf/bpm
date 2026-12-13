<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Tabelas da plataforma (sem tenant_id). Cópia fixa: a migração não pode mudar quando App\Tenancy\TenantTables mudar. */
    private const GLOBAL = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        'tenant', 'tenant_domain', 'backup_catalog', 'backup_job', 'audit_purge_guard',
    ];

    public function up(): void
    {
        // Fase 2, parte 4a (roadmap, seção 10): FK composta (tenant_id, coluna) → (tenant_id, id) entre tabelas de tenant. Impede que uma
        // instância de A aponte para uma definição de B MESMO que o código erre. A FK simples antiga fica (ela continua com a regra
        // CASCADE/SET NULL); a composta é NO ACTION. SQLite não adiciona FK por ALTER: só o PostgreSQL recebe.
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
              and c.conname not like '%\_tenant\_fk' and c.conname not like '%\_tenant\_id\_foreign'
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
        foreach (DB::select("select conrelid::regclass::text as t, conname as n from pg_constraint where contype = 'f' and conname like '%\_tenant\_fk' and connamespace = current_schema()::regnamespace") as $row) {
            DB::statement("ALTER TABLE \"{$row->t}\" DROP CONSTRAINT \"{$row->n}\"");
        }
        foreach (DB::select("select indexname as n from pg_indexes where schemaname = current_schema() and indexname like '%\_tenant\_id\_id\_unique'") as $row) {
            DB::statement("DROP INDEX \"{$row->n}\"");
        }
    }

    private function name(string $child, string $col): string
    {
        $name = "{$child}_{$col}_tenant_fk";

        return strlen($name) <= 63 ? $name : substr($name, 0, 50).'_'.substr(md5($name), 0, 6).'_tenant_fk';
    }
};
