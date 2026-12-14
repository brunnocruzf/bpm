<?php

namespace App\Tenancy;

/**
 * Arquivos temporários por tenant (relatórios, XLSX, renderização): diretório próprio (modo 0700) por tenant pseudonimizado e nome aleatório.
 * Um tenant nunca escreve nem lê no diretório de outro. Quem cria remove ao fim, em try/finally, inclusive em falha.
 */
final class TenantTemp
{
    public static function dir(): string
    {
        $scope = TenantPseudonym::current();
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bpm-tmp'.DIRECTORY_SEPARATOR.($scope !== null ? 't-'.$scope : 'shared');
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        return $dir;
    }

    /** @return string|false caminho de um arquivo novo e vazio (nome aleatório) no diretório do tenant */
    public static function file(string $prefix = 'bpm'): string|false
    {
        return tempnam(self::dir(), $prefix);
    }
}
