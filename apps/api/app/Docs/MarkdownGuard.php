<?php

namespace App\Docs;

/**
 * Markdown seguro da Base de conhecimento (leitura pública). O texto é só Markdown: HTML cru é recusado (fora de código),
 * links só https, http, mailto, relativos e âncoras, e imagens só da própria Base (/api/v1/docs/assets/{id}).
 * Devolve os problemas com a linha, em português; lista vazia = pode publicar.
 */
final class MarkdownGuard
{
    public const MAX_BYTES = 200 * 1024;

    private const ASSET = '#^/(?:api/v1/)?docs/assets/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$#i';

    private const SCHEMES = ['https', 'http', 'mailto'];

    /** @return list<string> */
    public static function problems(string $markdown): array
    {
        $problems = [];
        if (strlen($markdown) > self::MAX_BYTES) {
            return ['O texto passa de 200 KB. Divida em duas páginas.'];
        }
        foreach (self::proseLines($markdown) as $number => $line) {
            if ($tag = self::rawHtml($line)) {
                $problems[] = "Linha $number: o texto tem HTML (\"$tag\"). A Base de conhecimento aceita só Markdown; remova a marcação.";
            }
            foreach (self::links($line) as [$isImage, $url]) {
                if ($isImage && ! self::isOwnAsset($url)) {
                    $problems[] = "Linha $number: a imagem \"".self::short($url).'" não é permitida. Envie a imagem pelo botão Imagem do editor.';
                } elseif (! $isImage && ! self::linkAllowed($url)) {
                    $problems[] = "Linha $number: o link \"".self::short($url).'" não é permitido. Use https, http, mailto, um endereço da Base ou uma âncora (#).';
                }
            }
        }

        return $problems;
    }

    /** Linhas do texto fora de blocos de código e sem os trechos de código em linha, numeradas a partir de 1. @return array<int,string> */
    private static function proseLines(string $markdown): array
    {
        $out = [];
        $fence = null;
        foreach (preg_split('/\R/u', $markdown) ?: [] as $i => $line) {
            if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line, $m) === 1) {
                if ($fence === null) {
                    $fence = $m[1][0];
                } elseif ($m[1][0] === $fence) {
                    $fence = null;
                }

                continue;
            }
            if ($fence !== null) {
                continue;
            }
            // código em linha (`...` ou ``...``): o HTML ali é texto
            $out[$i + 1] = (string) preg_replace('/(`+)(?:(?!\1).)+?\1/u', '', $line);
        }

        return $out;
    }

    /** Primeira marcação HTML da linha (tag, comentário ou declaração), ou null. Autolinks <https://…> e <a@b.c> não contam. */
    private static function rawHtml(string $line): ?string
    {
        if (preg_match('/<!--|<!\[|<\?/', $line, $m) === 1) {
            return $m[0];
        }
        if (preg_match_all('/<\/?([a-zA-Z][a-zA-Z0-9-]*)([^>]*)>/', $line, $all, PREG_SET_ORDER) === 0) {
            return null;
        }
        foreach ($all as $m) {
            $inner = trim($m[1].$m[2]);
            if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:\S*$/', $inner) === 1 || preg_match('/^[^\s@<>]+@[^\s@<>]+$/', $inner) === 1) {
                continue; // autolink
            }

            return mb_strlen($m[0]) > 30 ? mb_substr($m[0], 0, 30).'…' : $m[0];
        }

        return null;
    }

    /** @return list<array{0:bool,1:string}> [é imagem, endereço] de cada link da linha (inline, referência e autolink) */
    private static function links(string $line): array
    {
        $found = [];
        if (preg_match_all('/(!?)\[(?:[^\]\\\\]|\\\\.)*\]\(\s*(<[^>]*>|(?:[^\s()]|\([^\s()]*\))*)/u', $line, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $x) {
                $found[] = [$x[1] === '!', trim($x[2], '<>')];
            }
        }
        if (preg_match('/^\s{0,3}\[[^\]]+\]:\s*(\S+)/', $line, $m) === 1) {
            $found[] = [false, trim($m[1], '<>')];
        }
        if (preg_match_all('/<([a-zA-Z][a-zA-Z0-9+.-]*:[^\s>]*)>/', $line, $m) > 0) {
            foreach ($m[1] as $url) {
                $found[] = [false, $url];
            }
        }

        return $found;
    }

    private static function linkAllowed(string $url): bool
    {
        // o navegador ignora espaços e controles dentro do esquema e decodifica entidades: confere o endereço decodificado
        $clean = (string) preg_replace('/[\x00-\x20\x7F]+/u', '', rawurldecode(html_entity_decode($url, ENT_QUOTES | ENT_HTML5)));
        if ($clean === '' || str_starts_with($clean, '#') || str_starts_with($clean, '/') && ! str_starts_with($clean, '//')) {
            return true;
        }
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $clean, $m) === 1) {
            return in_array(strtolower($m[1]), self::SCHEMES, true);
        }

        return ! str_starts_with($clean, '//'); // relativo (./x, ../x, x.md); "//host" seria um endereço de outro site
    }

    private static function isOwnAsset(string $url): bool
    {
        return preg_match(self::ASSET, trim($url)) === 1;
    }

    private static function short(string $url): string
    {
        return mb_strlen($url) > 40 ? mb_substr($url, 0, 40).'…' : $url;
    }
}
