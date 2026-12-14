<?php

namespace App\Flow;

use App\Models\ProcessStageVersion;

/**
 * Segregação de funções por etapa (desligada por padrão): quem abriu a solicitação não assume nem conclui a tarefa de
 * grupo da etapa. Se ele for o único membro que poderia executá-la, a tarefa vai para o grupo de contingência da etapa.
 *
 * Configuração da etapa: config.separation = { blockRequester: true, fallbackGroup: "GRUPO" }.
 */
final class RequesterSeparation
{
    private const GROUP_PATTERN = '/^[A-Z][A-Z0-9_]{1,39}$/';

    /** @return array{blockRequester:true, fallbackGroup:?string}|null */
    public static function normalize(mixed $cfg): ?array
    {
        if (! is_array($cfg) || ($cfg['blockRequester'] ?? null) !== true) {
            return null;
        }
        $fallback = (string) ($cfg['fallbackGroup'] ?? '');

        return ['blockRequester' => true, 'fallbackGroup' => preg_match(self::GROUP_PATTERN, $fallback) ? $fallback : null];
    }

    /** @return array{blockRequester:true, fallbackGroup:?string}|null null quando a etapa não usa a regra */
    public static function of(?ProcessStageVersion $stage): ?array
    {
        return $stage === null ? null : self::normalize($stage->configValue('separation'));
    }
}
