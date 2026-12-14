<?php

namespace App\Support;

/** Redação das mensagens de consulta externa: "a API" (feminino) e "o <sistema>" para os demais (ex.: "o cadastro de usuários"). */
final class SystemLabel
{
    public const API = 'API';

    /** "a API" / "o AX2012" */
    public static function the(string $system): string
    {
        return $system === self::API ? 'a API' : 'o '.$system;
    }

    /** "na API" / "no AX2012" */
    public static function in(string $system): string
    {
        return $system === self::API ? 'na API' : 'no '.$system;
    }
}
