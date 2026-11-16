<?php

namespace App\Packages\Bpmpkg;

/**
 * Grupos que uma etapa referencia: a raia (lane), o grupo reserva da atribuição, os avisos ao concluir e as ações do
 * escalonamento. Serve para listar o que falta no destino e para trocar a chave quando o grupo é mapeado.
 */
final class GroupRefs
{
    /**
     * @param  array<string,mixed>  $config
     * @return list<string>
     */
    public static function collect(?string $lane, array $config): array
    {
        $refs = $lane ? [$lane] : [];
        self::walk($config, function (string $group) use (&$refs): string {
            $refs[] = $group;

            return $group;
        });

        return array_values(array_unique($refs));
    }

    /**
     * @param  array<string,mixed>  $config
     * @param  array<string,string>  $map  chave de origem → chave existente no destino
     * @return array{0:?string,1:array<string,mixed>} [lane, config]
     */
    public static function remap(?string $lane, array $config, array $map): array
    {
        $lane = $lane !== null && isset($map[$lane]) ? $map[$lane] : $lane;
        self::walk($config, fn (string $group): string => $map[$group] ?? $group);

        return [$lane, $config];
    }

    /** @param array<string,mixed> $config */
    private static function walk(array &$config, callable $visit): void
    {
        $pattern = '/^[A-Z][A-Z0-9_]{1,39}$/';
        $one = function (mixed $v) use ($pattern, $visit): mixed {
            return is_string($v) && preg_match($pattern, $v) === 1 ? $visit($v) : $v;
        };
        if (isset($config['assignment']['fallbackGroup'])) {
            $config['assignment']['fallbackGroup'] = $one($config['assignment']['fallbackGroup']);
        }
        if (isset($config['separation']['fallbackGroup'])) {
            $config['separation']['fallbackGroup'] = $one($config['separation']['fallbackGroup']);
        }
        if (isset($config['visibility']['groups']) && is_array($config['visibility']['groups'])) {
            $config['visibility']['groups'] = array_values(array_map($one, $config['visibility']['groups'])); // ADR-0029
        }
        foreach (['notifyOnComplete', 'notify'] as $key) {
            if (isset($config[$key]) && is_array($config[$key])) {
                $config[$key] = array_values(array_map($one, $config[$key]));
            }
        }
        foreach ((array) ($config['escalation'] ?? []) as $i => $level) {
            if (isset($level['action']['groupKey'])) {
                $config['escalation'][$i]['action']['groupKey'] = $one($level['action']['groupKey']);
            }
        }
    }
}
