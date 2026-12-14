<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Plano de carga dos dados de UM tenant (exportação e restauração): ordem das tabelas de tenant por dependência de chave estrangeira (pais antes
 * dos filhos) e, onde há ciclo ou autorreferência, as colunas de FK ANULÁVEIS que entram vazias e são preenchidas depois. Calculado do esquema do
 * banco, então acompanha as migrações sem lista escrita à mão.
 */
final class TenantDataPlan
{
    /** @var array{order: list<string>, deferred: array<string, list<string>>}|null */
    private static ?array $plan = null;

    /** @return array{order: list<string>, deferred: array<string, list<string>>} */
    public static function build(): array
    {
        if (self::$plan !== null) {
            return self::$plan;
        }
        $tables = TenantTables::owned();
        $set = array_flip($tables);
        $nullable = [];
        $edges = []; // child => list of [parent, columns]
        foreach ($tables as $table) {
            $nullable[$table] = [];
            foreach (Schema::getColumns($table) as $c) {
                $nullable[$table][$c['name']] = (bool) $c['nullable'];
            }
            foreach (Schema::getForeignKeys($table) as $fk) {
                if (isset($set[$fk['foreign_table']])) {
                    // FK composta (tenant_id, coluna): o tenant é sempre o mesmo e nunca é anulável; só a coluna de negócio decide a ordem e o adiamento
                    $cols = array_values(array_filter((array) $fk['columns'], fn ($c) => $c !== 'tenant_id'));
                    if ($cols !== []) {
                        $edges[$table][] = [$fk['foreign_table'], $cols];
                    }
                }
            }
        }

        $deferred = [];
        $order = [];
        $left = array_fill_keys($tables, true);
        // por referência: $left e $edges mudam ao longo do laço (uma arrow function os congelaria)
        $pending = function (string $t) use (&$left, &$edges): array {
            return array_values(array_filter($edges[$t] ?? [], fn ($e) => isset($left[$e[0]]) && $e[0] !== $t));
        };

        // autorreferência: a coluna entra vazia (precisa ser anulável)
        foreach ($tables as $t) {
            foreach ($edges[$t] ?? [] as [$parent, $cols]) {
                if ($parent === $t) {
                    self::defer($deferred, $t, $cols, $nullable[$t]);
                }
            }
        }
        while ($left !== []) {
            $ready = array_values(array_filter(array_keys($left), fn ($t) => $pending($t) === []));
            if ($ready !== []) {
                foreach ($ready as $t) {
                    $order[] = $t;
                    unset($left[$t]);
                }

                continue;
            }
            // ciclo: escolhe, entre as tabelas que sobraram, uma dependência cuja coluna seja anulável e a adia
            $broke = false;
            foreach (array_keys($left) as $t) {
                foreach ($pending($t) as [$parent, $cols]) {
                    if (self::nullable($cols, $nullable[$t])) {
                        self::defer($deferred, $t, $cols, $nullable[$t]);
                        $edges[$t] = array_values(array_filter($edges[$t], fn ($e) => $e !== [$parent, $cols]));
                        $broke = true;
                        break 2;
                    }
                }
            }
            if (! $broke) {
                throw new RuntimeException('Ciclo de chaves estrangeiras sem coluna anulável para adiar: '.implode(', ', array_keys($left)));
            }
        }

        return self::$plan = ['order' => $order, 'deferred' => $deferred];
    }

    public static function reset(): void
    {
        self::$plan = null;
    }

    /** @param list<string> $cols @param array<string, bool> $nullable */
    private static function nullable(array $cols, array $nullable): bool
    {
        foreach ($cols as $c) {
            if (! ($nullable[$c] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, list<string>> $deferred @param list<string> $cols @param array<string, bool> $nullable */
    private static function defer(array &$deferred, string $table, array $cols, array $nullable): void
    {
        if (! self::nullable($cols, $nullable)) {
            throw new RuntimeException('A coluna '.implode(',', $cols)." de {$table} referencia a própria tabela e não é anulável: não dá para restaurar.");
        }
        /** @var list<string> $merged */
        $merged = array_values(array_unique([...($deferred[$table] ?? []), ...$cols]));
        $deferred[$table] = $merged;
    }
}
