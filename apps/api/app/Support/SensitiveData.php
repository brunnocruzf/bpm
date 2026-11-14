<?php

namespace App\Support;

use App\Forms\FormioSchema;

final class SensitiveData
{
    /** @param array<string,mixed> $component */
    public static function isSensitive(array $component): bool
    {
        $flag = strtolower((string) ($component['properties']['tmsaSensitive'] ?? ''));
        // M06: CPF é sensível por padrão e CNPJ não; nos dois a marca do designer decide
        $type = (string) ($component['type'] ?? '');
        if ($type === 'cpf' || $type === 'cnpj') {
            return $flag === '' ? $type === 'cpf' : in_array($flag, ['true', '1', 'sim', 'yes'], true);
        }
        $tokens = array_map('strtolower', preg_split('/_|(?<=[a-z0-9])(?=[A-Z])/', (string) ($component['key'] ?? '')) ?: []);

        return in_array($flag, ['true', '1', 'sim', 'yes'], true)
            || ($component['type'] ?? '') === 'phoneNumber'
            || array_intersect($tokens, ['cpf', 'cnpj', 'rg', 'telefone', 'celular', 'phone', 'senha', 'password']) !== [];
    }

    /**
     * Removes values that the viewer is not allowed to see, including sensitive
     * columns inside datagrids.
     *
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public static function maskPayload(array $schema, array $payload, bool $allowed): array
    {
        if ($allowed) {
            return $payload;
        }

        foreach (FormioSchema::dataComponents((array) ($schema['components'] ?? [])) as $component) {
            $key = (string) ($component['key'] ?? '');
            if ($key === '') {
                continue;
            }
            if (($component['type'] ?? '') === 'datagrid' && isset($payload[$key]) && is_array($payload[$key])) {
                foreach ($payload[$key] as &$row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    foreach (FormioSchema::dataComponents((array) ($component['components'] ?? [])) as $child) {
                        if (self::isSensitive($child)) {
                            unset($row[(string) ($child['key'] ?? '')]);
                        }
                    }
                }
                unset($row);
            } elseif (self::isSensitive($component)) {
                unset($payload[$key]);
            }
        }

        return $payload;
    }
}
