<?php

namespace App\FlowDoc;

use App\Flow\CatalogAreas;
use App\Models\ProcessCatalog;
use App\Support\ApiProblem;

/**
 * Campos da documentação do fluxo (`profile`) e de cada elemento (`element`): tipos, limites e normalização.
 * Tudo é texto simples (sem HTML), para não abrir caminho a script em tela, PDF ou e-mail.
 * Campo ausente não muda; `null`, texto vazio ou lista vazia apagam. O dado guardado só tem campos preenchidos.
 */
final class FlowDocFields
{
    public const REF_KINDS = ['document', 'knowledge', 'link'];

    public const MAPPINGS = ['as-is', 'to-be'];

    /** @var array<string,array{label:string,type:string,max?:int,items?:int,item?:int}> */
    public const PROFILE = [
        'objective' => ['label' => 'Objetivo do processo', 'type' => 'text', 'max' => 600],
        'scope' => ['label' => 'Escopo', 'type' => 'text', 'max' => 1000],
        'trigger' => ['label' => 'Gatilho e entradas', 'type' => 'text', 'max' => 1000],
        'outputs' => ['label' => 'Saídas e resultados', 'type' => 'text', 'max' => 1000],
        'rules' => ['label' => 'Regras de negócio e normas', 'type' => 'text', 'max' => 2000],
        'kpis' => ['label' => 'Indicadores e metas', 'type' => 'text', 'max' => 2000],
        'involvedAreas' => ['label' => 'Áreas envolvidas', 'type' => 'areas', 'items' => 10, 'item' => 40],
        'systems' => ['label' => 'Sistemas utilizados', 'type' => 'strings', 'items' => 30, 'item' => 80],
        'tags' => ['label' => 'Etiquetas', 'type' => 'strings', 'items' => 10, 'item' => 30],
        'risks' => ['label' => 'Riscos e controles', 'type' => 'risks', 'items' => 30],
        'glossary' => ['label' => 'Glossário', 'type' => 'glossary', 'items' => 100],
        'related' => ['label' => 'Documentos e links', 'type' => 'refs', 'items' => 30],
        'executableKey' => ['label' => 'Fluxo executável correspondente', 'type' => 'process'],
        'mapping' => ['label' => 'Situação do mapeamento', 'type' => 'mapping'],
        'code' => ['label' => 'Código do documento', 'type' => 'text', 'max' => 40],
        'nextReviewOn' => ['label' => 'Próxima revisão em', 'type' => 'date'],
    ];

    /** Detalhe da recusa de HTML (vale para vários campos, por isso não diz "este campo"). */
    public const HTML_DETAIL = 'Use só texto simples: remova os trechos entre < e > (como <b> ou <div>).';

    /** Defeito de formato que só um erro da tela provoca: sem detalhe técnico para a pessoa. */
    public const FORMAT_ERROR = 'não foi possível ler este campo. Recarregue a página e tente de novo.';

    /** @var array<string,array{label:string,type:string,max?:int,items?:int,item?:int}> */
    public const ELEMENT = [
        'description' => ['label' => 'Descrição', 'type' => 'text', 'max' => 2000],
        'responsible' => ['label' => 'Responsável', 'type' => 'text', 'max' => 200],
        'inputs' => ['label' => 'Entradas', 'type' => 'text', 'max' => 500],
        'outputs' => ['label' => 'Saídas', 'type' => 'text', 'max' => 500],
        'rules' => ['label' => 'Regras de negócio', 'type' => 'text', 'max' => 1000],
        'criterion' => ['label' => 'Critério da decisão', 'type' => 'text', 'max' => 500],
        'risks' => ['label' => 'Riscos', 'type' => 'text', 'max' => 500],
        'controls' => ['label' => 'Controles', 'type' => 'text', 'max' => 500],
        'evidence' => ['label' => 'Evidência', 'type' => 'text', 'max' => 300],
        'reference' => ['label' => 'Prazo ou frequência de referência', 'type' => 'text', 'max' => 200],
        'storage' => ['label' => 'Sistema ou local de guarda', 'type' => 'text', 'max' => 200],
        'notes' => ['label' => 'Observações', 'type' => 'text', 'max' => 1000],
        'systems' => ['label' => 'Sistemas', 'type' => 'strings', 'items' => 20, 'item' => 80],
        'docs' => ['label' => 'Documentos e links', 'type' => 'refs', 'items' => 20],
        'detailKey' => ['label' => 'Documento detalhado', 'type' => 'document'],
        'personalData' => ['label' => 'Contém dado pessoal (LGPD)', 'type' => 'bool'],
    ];

    /**
     * @param  array<string,mixed>  $current  dado guardado
     * @param  array<string,mixed>  $patch  o que a tela mandou
     * @return array<string,mixed> dado novo (só campos preenchidos)
     */
    public static function profile(array $current, array $patch, string $prefix = 'profile'): array
    {
        return self::merge(self::PROFILE, $current, $patch, $prefix);
    }

    /**
     * @param  array<string,mixed>  $current
     * @param  array<string,mixed>  $patch
     * @return array<string,mixed>
     */
    public static function element(array $current, array $patch, string $prefix = 'element'): array
    {
        return self::merge(self::ELEMENT, $current, $patch, $prefix);
    }

    /**
     * @param  array<string,array<string,mixed>>  $spec
     * @param  array<string,mixed>  $current
     * @param  array<string,mixed>  $patch
     * @return array<string,mixed>
     */
    private static function merge(array $spec, array $current, array $patch, string $prefix): array
    {
        $errors = [];
        $out = $current;
        $html = false;
        foreach ($patch as $field => $value) {
            if (! isset($spec[$field])) {
                $errors["$prefix.$field"][] = ucfirst(self::FORMAT_ERROR);

                continue;
            }
            try {
                $clean = self::clean($spec[$field], $value);
            } catch (\InvalidArgumentException $e) {
                $html = $html || $e instanceof FlowDocHtmlNotAllowed;
                $errors["$prefix.$field"][] = $spec[$field]['label'].': '.$e->getMessage();

                continue;
            }
            if ($clean === null) {
                unset($out[$field]);
            } else {
                $out[$field] = $clean;
            }
        }
        if ($errors) {
            throw self::problem($errors, $html);
        }
        ksort($out);

        return $out;
    }

    /** @param array<string,list<string>> $errors */
    private static function problem(array $errors, bool $html): ApiProblem
    {
        return $html ? new ApiProblem(422, 'Texto não aceito', self::HTML_DETAIL, 'html_not_allowed', $errors)
            : ApiProblem::validation($errors);
    }

    /** @param array<string,mixed> $def */
    private static function clean(array $def, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($def['type']) {
            'text' => self::text($value, (int) $def['max']),
            'bool' => $value === true || $value === 1 || $value === '1' || $value === 'true' ? true : null,
            'strings' => self::strings($value, (int) $def['items'], (int) $def['item']),
            'areas' => self::areas($value, (int) $def['items']),
            'risks' => self::rows($value, (int) $def['items'], ['risk' => 300, 'control' => 300], 'risk'),
            'glossary' => self::rows($value, (int) $def['items'], ['term' => 80, 'definition' => 400], 'term'),
            'refs' => self::refs($value, (int) $def['items']),
            'mapping' => self::mapping($value),
            'date' => self::date($value),
            'process' => self::process($value),
            'document' => self::document($value),
            default => throw new \InvalidArgumentException(self::FORMAT_ERROR),
        };
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            throw new \InvalidArgumentException(self::FORMAT_ERROR);
        }
        $value = trim(str_replace("\r\n", "\n", $value));
        if ($value === '') {
            return null;
        }
        if (preg_match('/<[a-zA-Z\/!?]/', $value)) {
            throw new FlowDocHtmlNotAllowed('aceita só texto simples. Remova os trechos entre < e > (como <b> ou <div>).');
        }
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException("use no máximo $max caracteres.");
        }

        return $value;
    }

    /** @return list<string>|null */
    private static function strings(mixed $value, int $items, int $item): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new \InvalidArgumentException(self::FORMAT_ERROR);
        }
        $out = [];
        foreach ($value as $v) {
            $t = self::text($v, $item);
            if ($t !== null && ! in_array($t, $out, true)) {
                $out[] = $t;
            }
        }
        if (count($out) > $items) {
            throw new \InvalidArgumentException("use no máximo $items itens.");
        }

        return $out ?: null;
    }

    /** @return list<string>|null */
    private static function areas(mixed $value, int $items): ?array
    {
        $list = self::strings($value, $items, 40);
        if ($list === null) {
            return null;
        }
        $known = app(CatalogAreas::class)->names();
        foreach ($list as $name) {
            if (! in_array($name, $known, true)) {
                throw new \InvalidArgumentException("a área \"$name\" não existe no catálogo. Escolha uma das áreas da lista.");
            }
        }

        return $list;
    }

    /**
     * @param  array<string,int>  $fields  campo => limite
     * @return list<array<string,string>>|null
     */
    private static function rows(mixed $value, int $items, array $fields, string $required): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new \InvalidArgumentException(self::FORMAT_ERROR);
        }
        $out = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                throw new \InvalidArgumentException(self::FORMAT_ERROR);
            }
            $clean = [];
            foreach ($fields as $f => $max) {
                $t = self::text($row[$f] ?? null, $max);
                if ($t !== null) {
                    $clean[$f] = $t;
                }
            }
            if ($clean !== []) {
                $out[] = $clean;
            }
        }
        if (count($out) > $items) {
            throw new \InvalidArgumentException("use no máximo $items itens.");
        }

        return $out ?: null;
    }

    /** @return list<array{title:string,kind:string,ref?:string}>|null */
    private static function refs(mixed $value, int $items): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new \InvalidArgumentException(self::FORMAT_ERROR);
        }
        $out = [];
        foreach ($value as $row) {
            if (! is_array($row)) {
                throw new \InvalidArgumentException(self::FORMAT_ERROR);
            }
            $title = self::text($row['title'] ?? null, 120);
            if ($title === null) {
                continue;
            }
            $kind = $row['kind'] ?? 'link';
            if (! in_array($kind, self::REF_KINDS, true)) {
                throw new \InvalidArgumentException('o tipo do item deve ser documento, base de conhecimento ou link.');
            }
            $ref = self::text($row['ref'] ?? null, 300);
            $out[] = ['title' => $title, 'kind' => $kind] + ($ref !== null ? ['ref' => $ref] : []);
        }
        if (count($out) > $items) {
            throw new \InvalidArgumentException("use no máximo $items itens.");
        }

        return $out ?: null;
    }

    private static function mapping(mixed $value): ?string
    {
        if ($value === '' || $value === null) {
            return null;
        }
        if (! in_array($value, self::MAPPINGS, true)) {
            throw new \InvalidArgumentException('escolha "como é hoje" (as-is) ou "como deve ser" (to-be).');
        }

        return $value;
    }

    private static function date(mixed $value): ?string
    {
        if ($value === '' || $value === null) {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            throw new \InvalidArgumentException('informe uma data válida.');
        }

        return $value;
    }

    private static function process(mixed $value): ?string
    {
        $key = self::text($value, 64);
        if ($key !== null && ! ProcessCatalog::regular()->where('key', $key)->exists()) {
            throw new \InvalidArgumentException('o fluxo executável informado não existe no catálogo.');
        }

        return $key;
    }

    private static function document(mixed $value): ?string
    {
        $key = self::text($value, 64);
        if ($key !== null && ! ProcessCatalog::documents()->where('key', $key)->exists()) {
            throw new \InvalidArgumentException('o documento informado não existe no catálogo.');
        }

        return $key;
    }
}
