<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;

/**
 * Row-Level Security do PostgreSQL como segunda camada de isolamento (roadmap, seção 6). Complementa o escopo do Eloquent e o TenantDB:
 * se alguma consulta esquecer o filtro de tenant, o banco responde "nenhuma linha" em vez de devolver o dado de outro cliente.
 *
 * Como funciona: cada tabela de tenant tem a política tenant_isolation, que só enxerga/grava linhas com tenant_id = current_setting('app.tenant_id'),
 * ou tudo quando app.rls_bypass = 'on' (operações deliberadamente entre tenants, com motivo, via withoutRls()). Sem app.tenant_id a consulta não
 * devolve nada (falha fechada). A política só vale para quem está sujeito a ela: o dono da tabela a ignora, a menos que a tabela tenha
 * FORCE ROW LEVEL SECURITY (bpm:tenancy rls-enforce). Superusuário e BYPASSRLS ignoram sempre: a guarda G6 recusa o boot nesses casos.
 *
 * Contexto da sessão: set_config(..., false) na conexão, trocado a cada mudança do TenantContext e zerado ao fim da requisição ou do job.
 * (Em vez de SET LOCAL por transação: uma transação por requisição seguraria bloqueios durante as chamadas ao Flowable e ao Graph.) Um SET
 * feito dentro de uma transação que dá ROLLBACK é desfeito pelo PostgreSQL, e sem contexto as consultas ficam vazias: erra para o lado seguro.
 */
final class TenantRls
{
    public const POLICY = 'tenant_isolation';

    /** Só no PostgreSQL, com a multiempresa ligada e a estratégia shared+rls. Desligada (hoje) nada é executado. */
    public static function active(): bool
    {
        $config = TenancyConfig::fromConfig();

        return $config->enabled && $config->strategy === 'shared+rls' && DB::getDriverName() === 'pgsql';
    }

    /** Liga (ou zera, com null) o tenant da sessão do banco. */
    public static function setTenant(?string $tenantId): void
    {
        if (! self::active()) {
            return;
        }
        DB::select("select set_config('app.tenant_id', ?, false)", [$tenantId ?? '']);
    }

    /**
     * Executa $callback sem o filtro de tenant (operação deliberadamente entre tenants: expurgo por instância, manutenção, relatórios
     * da plataforma). O motivo é obrigatório e fica no código revisado; o contexto anterior é restaurado mesmo com exceção.
     */
    public static function withoutRls(string $reason, callable $callback): mixed
    {
        if ($reason === '') {
            throw new \InvalidArgumentException('Informe o motivo da operação entre tenants.');
        }
        if (! self::active()) {
            return $callback();
        }
        DB::select("select set_config('app.rls_bypass', 'on', false)");
        try {
            return $callback();
        } finally {
            DB::select("select set_config('app.rls_bypass', '', false)");
        }
    }

    /**
     * Estado do RLS e do papel do banco (PostgreSQL). Não revela dados.
     *
     * @return array{supported: bool, role: string, superuser: bool, bypassrls: bool, tables: int, withPolicy: int, forced: int, ownerOfTables: int, missing: list<string>}
     */
    public static function status(): array
    {
        if (DB::getDriverName() !== 'pgsql') {
            return ['supported' => false, 'role' => '', 'superuser' => false, 'bypassrls' => false, 'tables' => 0, 'withPolicy' => 0, 'forced' => 0, 'ownerOfTables' => 0, 'missing' => []];
        }
        $role = DB::selectOne('select r.rolname, r.rolsuper, r.rolbypassrls from pg_roles r where r.rolname = current_user');
        $global = "'".implode("','", TenantTables::GLOBAL)."'";
        $rows = DB::select("
            select c.relname as t, c.relrowsecurity as rls, c.relforcerowsecurity as forced, (c.relowner = r.oid) as owner,
                   exists (select 1 from pg_policy p where p.polrelid = c.oid and p.polname = ?) as has_policy
            from pg_class c join pg_roles r on r.rolname = current_user
            where c.relkind = 'r' and c.relnamespace = current_schema()::regnamespace and c.relname not in ({$global})
              and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'tenant_id' and not a.attisdropped)
        ", [self::POLICY]);

        $missing = [];
        foreach ($rows as $row) {
            if (! $row->has_policy || ! $row->rls) {
                $missing[] = (string) $row->t;
            }
        }

        return [
            'supported' => true,
            'role' => (string) $role->rolname,
            'superuser' => (bool) $role->rolsuper,
            'bypassrls' => (bool) $role->rolbypassrls,
            'tables' => count($rows),
            'withPolicy' => count(array_filter($rows, fn ($r) => $r->has_policy && $r->rls)),
            'forced' => count(array_filter($rows, fn ($r) => $r->forced)),
            'ownerOfTables' => count(array_filter($rows, fn ($r) => $r->owner)),
            'missing' => $missing,
        ];
    }

    /**
     * RLS vale de fato para o papel atual (guarda G6): todas as tabelas de tenant têm a política e o papel está sujeito a ela, isto é, não é
     * superusuário nem BYPASSRLS e, onde é dono da tabela, ela tem FORCE ROW LEVEL SECURITY.
     */
    public static function enforced(): bool
    {
        $s = self::status();
        if (! $s['supported'] || $s['superuser'] || $s['bypassrls'] || $s['tables'] === 0 || $s['missing'] !== []) {
            return false;
        }
        $global = "'".implode("','", TenantTables::GLOBAL)."'";
        $owned = DB::selectOne("
            select count(*) as c from pg_class c join pg_roles r on r.rolname = current_user
            where c.relkind = 'r' and c.relowner = r.oid and c.relnamespace = current_schema()::regnamespace and c.relname not in ({$global})
              and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'tenant_id' and not a.attisdropped)
              and not c.relforcerowsecurity
        ")->c;

        return (int) $owned === 0;
    }
}
