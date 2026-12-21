<?php

namespace App\Ai;

use App\Docs\DocsService;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Packages\FormPackages;
use Throwable;

/**
 * Ferramentas de leitura do agente de BPMN (ADR-0030, B10). Só leitura e só definição (classe D1): nomes, chaves, rótulos e
 * estrutura. Nunca solicitações, respostas de formulário, anexos, pessoas, e-mails, segredos nem URLs de conexão.
 *
 * Cada ferramenta valida os argumentos e devolve JSON pequeno (teto de itens e de tamanho); um argumento inválido volta ao modelo
 * como erro tipado curto, sem derrubar o pedido. Nenhum argumento nem resultado vai a log ou auditoria.
 */
final class AiTools
{
    /** Chamadas de ferramenta por pedido. */
    public const MAX_CALLS = 6;

    /** Tamanho máximo (bytes) do JSON devolvido por uma chamada. */
    public const MAX_RESULT_BYTES = 8000;

    private const KEY = '/^[A-Za-z][A-Za-z0-9_]{0,62}$/';

    /** @return list<string> nomes das ferramentas de leitura */
    public static function names(): array
    {
        return array_column(self::definitions(), 'name');
    }

    /**
     * Definições para o provedor (nome, descrição curta em português e `input_schema`).
     *
     * @return list<array{name:string,description:string,input_schema:array<string,mixed>}>
     */
    public static function definitions(): array
    {
        $query = ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'maxLength' => 80, 'description' => 'Texto para filtrar (opcional).']], 'additionalProperties' => false];
        $none = ['type' => 'object', 'properties' => new \stdClass, 'additionalProperties' => false];

        return [
            ['name' => 'get_validation', 'description' => 'Resultado atual do validador do rascunho (problemas por gravidade, com a etapa).', 'input_schema' => $none],
            ['name' => 'get_stage', 'description' => 'Configuração enxuta de uma etapa e a estrutura do formulário dela (campos, opções, regras de exibição, fórmulas).', 'input_schema' => [
                'type' => 'object', 'properties' => ['key' => ['type' => 'string', 'maxLength' => 63, 'description' => 'Chave da etapa.']], 'required' => ['key'], 'additionalProperties' => false]],
            ['name' => 'list_groups', 'description' => 'Grupos que podem executar tarefas (chave e nome), até 50, filtrados por texto.', 'input_schema' => $query],
            ['name' => 'list_operations', 'description' => 'Integrações ativas que uma etapa pode chamar (chave, rótulo, entradas e saídas), filtradas por texto.', 'input_schema' => $query],
            ['name' => 'list_decision_tables', 'description' => 'Regras de decisão publicadas (id, nome, colunas e resultados possíveis).', 'input_schema' => $none],
            ['name' => 'list_form_packages', 'description' => 'Pacotes de formulário ativos na organização e o que acrescentam.', 'input_schema' => $none],
            ['name' => 'list_flows', 'description' => 'Fluxos publicados no catálogo (chave, nome, descrição e área), até 30, filtrados por texto.', 'input_schema' => $query],
            ['name' => 'search_docs', 'description' => 'Busca na base de conhecimento do produto: até 5 trechos curtos.', 'input_schema' => [
                'type' => 'object', 'properties' => ['query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 80, 'description' => 'O que procurar.']], 'required' => ['query'], 'additionalProperties' => false]],
        ];
    }

    /**
     * Confere os argumentos (formato, tamanho, propriedades desconhecidas). Devolve a mensagem de erro curta ou null.
     */
    public static function validate(string $name, mixed $args): ?string
    {
        $definition = collect(self::definitions())->firstWhere('name', $name);
        if ($definition === null) {
            return 'Ferramenta desconhecida: '.mb_substr($name, 0, 40).'.';
        }
        if ($args === null || $args === '') {
            $args = [];
        }
        if (! is_array($args) || ($args !== [] && array_is_list($args))) {
            return 'Os argumentos precisam ser um objeto.';
        }
        $allowed = array_keys((array) $definition['input_schema']['properties']);
        if (array_diff(array_keys($args), $allowed) !== []) {
            return 'Argumento desconhecido; aceitos: '.($allowed === [] ? 'nenhum' : implode(', ', $allowed)).'.';
        }
        foreach ((array) ($definition['input_schema']['required'] ?? []) as $required) {
            if (! isset($args[$required])) {
                return 'Falta o argumento "'.$required.'".';
            }
        }
        if (isset($args['key']) && (! is_string($args['key']) || ! preg_match(self::KEY, $args['key']))) {
            return 'A chave da etapa é inválida (letras, números e _, começando por letra).';
        }
        if (array_key_exists('query', $args)) {
            if (! is_string($args['query']) || mb_strlen($args['query']) > 80) {
                return 'A busca é um texto de até 80 caracteres.';
            }
            if ($name === 'search_docs' && mb_strlen(trim($args['query'])) < 2) {
                return 'A busca precisa de pelo menos 2 caracteres.';
            }
        }

        return null;
    }

    /**
     * Executa uma ferramenta de leitura. `$context` é a definição do rascunho que o provedor já recebeu (AiContextBuilder::build).
     *
     * @param  array<string,mixed>  $context
     * @return array{ok:bool,data?:mixed,error?:string}
     */
    public function execute(string $name, mixed $args, array $context): array
    {
        if (($error = self::validate($name, $args)) !== null) {
            return ['ok' => false, 'error' => $error];
        }
        $args = is_array($args) ? $args : [];
        $query = isset($args['query']) ? trim((string) $args['query']) : '';
        try {
            $data = match ($name) {
                'get_validation' => (array) ($context['validation'] ?? ['valid' => true, 'problems' => []]),
                'get_stage' => $this->stage($context, (string) $args['key']),
                'list_groups' => $this->groups($query),
                'list_operations' => $this->operations($context, $query),
                'list_decision_tables' => ['tables' => array_slice((array) ($context['decisionTables'] ?? AiContextBuilder::decisionTables()), 0, 50)],
                'list_form_packages' => $this->packages(),
                'list_flows' => $this->flows($query),
                'search_docs' => $this->docs($query),
            };
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'A consulta não pôde ser feita agora.'];
        }
        if ($data === null) {
            return ['ok' => false, 'error' => 'Não encontrei o que foi pedido.'];
        }

        return ['ok' => true, 'data' => self::clip($data)];
    }

    /** Texto JSON do resultado, o que volta ao modelo. */
    public static function render(array $result): string
    {
        return (string) json_encode($result['ok'] ? ['data' => $result['data']] : ['error' => $result['error']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Corta o resultado até caber no teto, sempre sinalizando que foi cortado.
     */
    public static function clip(mixed $data): mixed
    {
        $size = fn ($d) => strlen((string) json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($size($data) <= self::MAX_RESULT_BYTES || ! is_array($data)) {
            return $data;
        }
        $data['truncated'] = true;
        foreach (array_keys($data) as $key) {
            while (is_array($data[$key]) && array_is_list($data[$key]) && count($data[$key]) > 1 && $size($data) > self::MAX_RESULT_BYTES) {
                $data[$key] = array_slice($data[$key], 0, intdiv(count($data[$key]), 2));
            }
        }

        return $data;
    }

    // ------------------------------------------------------------------ leituras

    /**
     * @param  array<string,mixed>  $context
     * @return array<string,mixed>|null
     */
    private function stage(array $context, string $key): ?array
    {
        $stage = collect((array) ($context['stages'] ?? []))->firstWhere('key', $key);
        if ($stage === null) {
            return null;
        }

        return array_intersect_key($stage, array_flip(['key', 'name', 'description', 'type', 'group', 'assignment', 'config', 'fields', 'deletable', 'layout']));
    }

    /** @return array{groups:list<array{key:string,name:string}>} */
    private function groups(string $query): array
    {
        $rows = BpmGroup::query()->selectable()->orderBy('key')->get(['key', 'name'])->filter(fn ($g) => $query === '' || $this->matches($query, $g->key, $g->name));

        return ['groups' => $rows->take(50)->map(fn ($g) => ['key' => $g->key, 'name' => $g->name])->values()->all()];
    }

    /**
     * @param  array<string,mixed>  $context
     * @return array{operations:list<array<string,mixed>>}
     */
    private function operations(array $context, string $query): array
    {
        $ops = (array) ($context['operations'] ?? AiContextBuilder::operations());

        return ['operations' => array_values(array_slice(array_filter($ops, fn ($o) => $query === '' || $this->matches($query, (string) $o['key'], (string) $o['label'])), 0, 50))];
    }

    /** @return array{packages:list<array{key:string,name:string,description:string,ready:bool}>} */
    private function packages(): array
    {
        $defs = FormPackages::definitions();
        $blocks = FormPackages::blocks();

        return ['packages' => array_map(fn ($k) => ['key' => $k, 'name' => $defs[$k]['title'], 'description' => $defs[$k]['description'], 'ready' => isset($blocks[$k])], FormPackages::active())];
    }

    /** @return array{flows:list<array<string,mixed>>} */
    private function flows(string $query): array
    {
        $rows = ProcessCatalog::regular()->where('status', 'active')->whereHas('versions', fn ($q) => $q->where('status', 'published'))->orderBy('name')->get(['key', 'name', 'description', 'category'])
            ->filter(fn ($f) => $query === '' || $this->matches($query, $f->key, $f->name, (string) $f->description));

        return ['flows' => $rows->take(30)->map(fn ($f) => ['key' => $f->key, 'name' => $f->name, 'description' => $f->description === null ? null : mb_substr((string) $f->description, 0, 240), 'category' => $f->category])->values()->all()];
    }

    /** @return array{results:list<array{collection:string,title:string,snippet:string}>} */
    private function docs(string $query): array
    {
        // a base de conhecimento (/docs) é de leitura pública; só texto, sem imagem nem anexo
        $rows = app(DocsService::class)->search($query, null)['data'];

        return ['results' => array_values(array_map(fn ($r) => ['collection' => (string) $r['collectionName'], 'title' => (string) $r['title'], 'snippet' => mb_substr((string) $r['snippet'], 0, 600)], array_slice($rows, 0, 5)))];
    }

    private function matches(string $query, string ...$haystacks): bool
    {
        $q = mb_strtolower($query);
        foreach ($haystacks as $h) {
            if (str_contains(mb_strtolower($h), $q)) {
                return true;
            }
        }

        return false;
    }
}
