<?php

namespace App\CallFlow;

use App\Forms\FormioSchema;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;

/**
 * Etapa "Chamar fluxo" (N12): uma etapa de integração (service_task) com config.callFlow. Abre uma solicitação
 * filha de outro fluxo publicado, mapeia campos de entrada e de saída e, opcionalmente, espera ela terminar.
 */
final class CallFlowConfig
{
    public const MAX_PAIRS = 50;

    /** @return array<string,mixed> configuração inicial da etapa nova */
    public static function defaults(): array
    {
        return ['flowKey' => null, 'version' => null, 'wait' => true, 'inputs' => [], 'outputs' => []];
    }

    public static function of(ProcessStageVersion $stage): ?array
    {
        return $stage->stage_type === ProcessStageVersion::SERVICE_TASK ? self::normalize($stage->configValue('callFlow')) : null;
    }

    /**
     * @return array{flowKey:?string,version:?int,wait:bool,inputs:list<array{from:string,to:string}>,outputs:list<array{from:string,to:string}>}|null
     */
    public static function normalize(mixed $cfg): ?array
    {
        if (! is_array($cfg)) {
            return null;
        }
        $key = (string) ($cfg['flowKey'] ?? '');
        $version = isset($cfg['version']) && is_numeric($cfg['version']) && (int) $cfg['version'] > 0 ? (int) $cfg['version'] : null;

        return [
            'flowKey' => preg_match('/^[a-z][a-z0-9_]{2,63}$/', $key) === 1 ? $key : null,
            'version' => $version,
            'wait' => ! array_key_exists('wait', $cfg) || ! empty($cfg['wait']),
            'inputs' => self::pairs($cfg['inputs'] ?? []),
            'outputs' => self::pairs($cfg['outputs'] ?? []),
        ];
    }

    /**
     * A versão que a chamada abre: a fixada ou a publicada mais recente; precisa estar implantada no motor.
     *
     * @param  array<string,mixed>  $cfg
     */
    public static function targetVersion(array $cfg): ?ProcessDefinitionVersion
    {
        $catalog = $cfg['flowKey'] ? ProcessCatalog::where('key', $cfg['flowKey'])->first() : null;
        if (! $catalog) {
            return null;
        }
        $version = $cfg['version']
            ? $catalog->versions()->where('version', $cfg['version'])->whereIn('status', [ProcessDefinitionVersion::STATUS_PUBLISHED, ProcessDefinitionVersion::STATUS_SUSPENDED, ProcessDefinitionVersion::STATUS_RETIRED])->first()
            : $catalog->publishedVersion;

        return $version && $version->engine_definition_id !== null ? $version : null;
    }

    /** @return list<array{from:string,to:string}> */
    private static function pairs(mixed $list): array
    {
        $out = [];
        foreach (array_slice(array_values((array) $list), 0, self::MAX_PAIRS) as $pair) {
            $from = (string) ($pair['from'] ?? '');
            $to = (string) ($pair['to'] ?? '');
            if (preg_match(FormioSchema::KEY_PATTERN, $from) === 1 && preg_match(FormioSchema::KEY_PATTERN, $to) === 1) {
                $out[] = ['from' => $from, 'to' => $to];
            }
        }

        return $out;
    }
}
