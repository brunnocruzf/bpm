<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Chaves de NEGÓCIO que passam a ser únicas por tenant: (tenant_id, colunas). Ficam de fora, de propósito, as unicidades que já
     * dependem de um pai do mesmo tenant (ex.: catalog_id+version), de um usuário (user_id+...), de um segredo aleatório
     * (token_hash) ou do identificador do engine (a revalidar com tenantId na Fase 3). Ver ADR-0034.
     *
     * @var array<string, list<list<string>>>
     */
    private const SCOPE = [
        'app_setting' => [['key']],
        'app_setting_revision' => [['setting_key', 'version']],
        'attachment' => [['object_key']],
        'branding_asset' => [['object_key']],
        'bpm_groups' => [['key'], ['entra_group_id']],
        'decision_table' => [['name']],
        'directory_group' => [['entra_tenant_id', 'object_id']],
        'directory_sync_cursor' => [['resource']],
        'doc_asset' => [['source']],
        'doc_collection' => [['slug']],
        'engine_command_outbox' => [['idempotency_key']],
        'idempotency_record' => [['idempotency_key', 'user_id', 'scope']],
        'integration_binding' => [['operation']],
        'integration_connection' => [['key']],
        'integration_endpoint' => [['key']],
        'notification_outbox' => [['idempotency_key']],
        'process_catalog' => [['key']],
        'process_instance' => [['number']],
        'report_template' => [['key', 'version']],
        'sequence_counter' => [['sequence_key', 'year']],
        'storage_target' => [['disk']],
        'user_notification' => [['dedupe_key']],
        'users' => [['username'], ['entra_oid', 'entra_tid'], ['idp_subject', 'idp_tenant']],
    ];

    public function up(): void
    {
        // Com um único tenant (tudo no legado, via DEFAULT) a unicidade (tenant_id, chave) equivale à de antes: nada muda para o
        // comportamento atual, e dois tenants passam a poder repetir a mesma chave. Cria o índice novo ANTES de soltar o antigo.
        foreach (self::SCOPE as $table => $groups) {
            foreach ($groups as $cols) {
                $old = $this->findUnique($table, $cols);
                if ($old === null || $this->findUnique($table, ['tenant_id', ...$cols]) !== null) {
                    continue;
                }
                $new = $this->newName($old['name']);
                DB::statement($this->rewrite($old['def'], $old['name'], $new, withTenant: true));
                $this->dropIndex($table, $old['name']);
            }
        }
    }

    public function down(): void
    {
        foreach (self::SCOPE as $table => $groups) {
            foreach ($groups as $cols) {
                $scoped = $this->findUnique($table, ['tenant_id', ...$cols]);
                if ($scoped === null || $this->findUnique($table, $cols) !== null) {
                    continue;
                }
                $original = (string) preg_replace('/_tenant$/', '', $scoped['name']);
                DB::statement($this->rewrite($scoped['def'], $scoped['name'], $original, withTenant: false));
                $this->dropIndex($table, $scoped['name']);
            }
        }
    }

    private function newName(string $old): string
    {
        return strlen($old) > 56 ? substr($old, 0, 56).'_tenant' : $old.'_tenant';
    }

    /** @return list<array{name: string, def: string}> */
    private function uniqueIndexes(string $table): array
    {
        if (DB::getDriverName() === 'pgsql') {
            $rows = DB::select("select indexname as name, indexdef as def from pg_indexes where schemaname = current_schema() and tablename = ? and indexdef like 'CREATE UNIQUE INDEX%'", [$table]);
        } else {
            $rows = DB::select("select name, sql as def from sqlite_master where type = 'index' and tbl_name = ? and sql is not null and sql like 'CREATE UNIQUE INDEX%'", [$table]);
        }

        return array_map(fn ($r) => ['name' => (string) $r->name, 'def' => (string) $r->def], $rows);
    }

    /**
     * @param  list<string>  $cols
     * @return array{name: string, def: string}|null
     */
    private function findUnique(string $table, array $cols): ?array
    {
        foreach ($this->uniqueIndexes($table) as $index) {
            if ($this->columnsOf($index['def']) === $cols) {
                return $index;
            }
        }

        return null;
    }

    /** @return list<string> colunas (sem aspas) do primeiro parêntese de colunas do índice */
    private function columnsOf(string $def): array
    {
        if (! preg_match('/\((.*?)\)(?:\s+WHERE|\s*$)/is', $def, $m)) {
            return [];
        }

        return array_map(fn (string $c) => trim($c, " \t\n\"`"), explode(',', $m[1]));
    }

    private function rewrite(string $def, string $oldName, string $newName, bool $withTenant): string
    {
        $def = (string) preg_replace('/^(CREATE UNIQUE INDEX )(\S+)( on | ON )/i', '$1"'.$newName.'"$3', $def, 1);
        // primeiro parêntese de colunas: depois de "USING btree " no PostgreSQL, depois do nome da tabela no SQLite
        $pattern = '/^(.*?(?:USING \w+ |\s)\()([^()]*?)(\).*)$/is';
        if ($withTenant) {
            return (string) preg_replace($pattern, '$1tenant_id, $2$3', $def, 1);
        }

        return (string) preg_replace('/\(\s*"?tenant_id"?\s*,\s*/i', '(', $def, 1);
    }

    private function dropIndex(string $table, string $name): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $isConstraint = DB::selectOne('select 1 as x from pg_constraint where conname = ? and conrelid = ?::regclass', [$name, $table]);
            DB::statement($isConstraint ? "ALTER TABLE \"{$table}\" DROP CONSTRAINT \"{$name}\"" : "DROP INDEX \"{$name}\"");

            return;
        }
        DB::statement("DROP INDEX \"{$name}\"");
    }
};
