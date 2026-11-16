<?php

namespace App\Docs;

/**
 * O título da página é só o campo título: o texto não carrega o H1 do arquivo de origem. Remove o título de nível 1
 * que abre o texto (`# Título` ou `Título` sublinhado com `===`) e as linhas em branco que vêm depois; títulos
 * de nível 2 ou mais, e um H1 no meio do texto, ficam como estão.
 */
final class LeadingHeading
{
    public static function strip(string $markdown): string
    {
        $stripped = preg_replace('/\A(?:[ \t]*\R)*(?: {0,3}#[ \t]+[^\r\n]*|[^\r\n#>`~|*+\-][^\r\n]*\R {0,3}=+[ \t]*)(?:\R|\z)(?:[ \t]*\R)*/u', '', $markdown);

        return $stripped === null ? $markdown : $stripped;
    }
}
