<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Guarda G4 de verdade: toda tabela de negócio tem tenant_id NOT NULL e sem DEFAULT (ADR-0045, Fase 2 parte 4b).
 * Substitui a constante que valia "falso" enquanto a fundação de dados não existia. Falha fechada: se não conseguir
 * olhar o esquema, considera que NÃO está pronta.
 */
final class DataFoundation
{
    /** @var list<string>|null */
    private static ?array $problems = null;

    /** @return list<string> o que falta; vazio = pronta */
    public static function problems(): array
    {
        if (self::$problems !== null) {
            return self::$problems;
        }
        try {
            return self::$problems = DB::getDriverName() === 'pgsql' ? self::viaCatalog() : self::viaSchema();
        } catch (Throwable $e) {
            return self::$problems = ['não foi possível ler o esquema do banco ('.$e::class.')'];
        }
    }

    public static function ready(): bool
    {
        return self::problems() === [];
    }

    public static function reset(): void
    {
        self::$problems = null;
    }

    /** @return list<string> */
    private static function viaCatalog(): array
    {
        $global = TenantTables::GLOBAL;
        $rows = DB::select(
            "select t.table_name, c.is_nullable, c.column_default
               from information_schema.tables t
          left join information_schema.columns c on c.table_schema = t.table_schema and c.table_name = t.table_name and c.column_name = 'tenant_id'
              where t.table_schema = current_schema() and t.table_type = 'BASE TABLE'",
        );
        $problems = [];
        foreach ($rows as $row) {
            $table = (string) $row->table_name;
            if (in_array($table, $global, true)) {
                continue;
            }
            if ($row->is_nullable === null) {
                $problems[] = "$table: sem a coluna tenant_id";
            } elseif ($row->is_nullable !== 'NO') {
                $problems[] = "$table: tenant_id aceita nulo";
            } elseif ($row->column_default !== null) {
                $problems[] = "$table: tenant_id tem DEFAULT (a linha poderia nascer no tenant errado)";
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function viaSchema(): array
    {
        $problems = [];
        foreach (TenantTables::owned() as $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'tenant_id');
            if ($column === null) {
                $problems[] = "$table: sem a coluna tenant_id";
            } elseif ($column['nullable']) {
                $problems[] = "$table: tenant_id aceita nulo";
            }
            // O SQLite não remove DEFAULT de coluna (só recriando a tabela): fora do PostgreSQL o DEFAULT é tolerado, porque o SQLite
            // só existe aqui para a suíte de testes. Em produção (PostgreSQL) o DEFAULT é conferido em viaCatalog().
        }

        return $problems;
    }
}
