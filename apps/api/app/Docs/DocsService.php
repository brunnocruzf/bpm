<?php

namespace App\Docs;

use App\Models\DocCollection;
use App\Models\DocPage;
use App\Models\DocPageDraft;
use App\Models\DocPageVersion;
use App\Models\DocShortcut;
use App\Models\User;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Base de conhecimento (/docs): leitura pública e escrita do administrador (Bpm.Admin). As escritas gravam auditoria
 * com o ator, a página e a versão, nunca o texto.
 */
class DocsService
{
    public const SLUG = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** Endereços que colidem com rotas da API de documentos. */
    public const RESERVED_COLLECTIONS = ['search', 'assets', 'collections', 'shortcuts'];

    public const RESERVED_PAGES = ['pages', 'draft', 'versions', 'publish'];

    public const MAX_SHORTCUTS = 12;

    // ---------------------------------------------------------------- leitura pública

    /** @return array<string,mixed> */
    public function home(): array
    {
        $collections = DocCollection::orderBy('position')->orderBy('name')->get();
        $pages = DocPage::orderBy('position')->orderBy('title')->get(['id', 'collection_id', 'slug', 'title'])->groupBy('collection_id');

        return [
            'collections' => $collections->map(fn (DocCollection $c) => $this->collectionData($c) + [
                'pageCount' => ($pages[$c->id] ?? collect())->count(),
                'featured' => ($pages[$c->id] ?? collect())->take(3)->map(fn (DocPage $p) => ['slug' => $p->slug, 'title' => $p->title])->values()->all(),
            ])->values()->all(),
            'shortcuts' => $this->shortcuts(),
        ];
    }

    /** @return list<array{id:string,label:string,collection:string,slug:string,title:string}> */
    public function shortcuts(): array
    {
        return DocShortcut::with('page.collection')->orderBy('position')->get()->map(fn (DocShortcut $s) => [
            'id' => $s->id, 'label' => $s->label, 'collection' => $s->page->collection->slug, 'slug' => $s->page->slug, 'title' => $s->page->title,
        ])->values()->all();
    }

    /** @return array<string,mixed> */
    public function collectionView(string $slug): array
    {
        $collection = $this->collection($slug);
        $groups = [];
        foreach ($this->orderedPages($collection) as $p) {
            $groups[$p->group_name][] = ['slug' => $p->slug, 'title' => $p->title, 'position' => $p->position, 'updatedAt' => $this->updatedAt($p)];
        }

        return [
            'collection' => $this->collectionData($collection),
            'groups' => array_map(fn ($name, $pages) => ['name' => (string) $name, 'pages' => $pages], array_keys($groups), array_values($groups)),
        ];
    }

    /** @return array<string,mixed> */
    public function pageView(string $collectionSlug, string $slug): array
    {
        $collection = $this->collection($collectionSlug);
        $page = $this->findPage($collection, $slug, true);
        $ordered = $this->orderedPages($collection)->values();
        $index = $ordered->search(fn (DocPage $p) => $p->id === $page->id);
        $link = fn (?DocPage $p) => $p ? ['slug' => $p->slug, 'title' => $p->title] : null;

        return $this->pageData($page, $collection) + [
            'previous' => $link($index > 0 ? $ordered[$index - 1] : null),
            'next' => $link($ordered[$index + 1] ?? null),
        ];
    }

    /** @return array<string,mixed> */
    public function search(string $q, ?string $collectionSlug): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            throw ApiProblem::validation(['q' => ['Digite pelo menos 2 caracteres para buscar.']]);
        }
        $query = DocPage::with('collection');
        if ($collectionSlug !== null && $collectionSlug !== '') {
            $query->where('collection_id', $this->collection($collectionSlug)->id);
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($q)).'%';
        $query->where(fn ($w) => $w->whereRaw("lower(title) like ? escape '\\'", [$like])->orWhereRaw("lower(body) like ? escape '\\'", [$like]));
        $rows = $query->get()->sortBy(fn (DocPage $p) => (str_contains(mb_strtolower($p->title), mb_strtolower($q)) ? '0' : '1').sprintf('%05d', $p->position).$p->title)->take(20);

        return ['data' => $rows->map(fn (DocPage $p) => [
            'collection' => $p->collection->slug, 'collectionName' => $p->collection->name, 'slug' => $p->slug, 'title' => $p->title,
            'group' => $p->group_name, 'snippet' => self::snippet($p->body, $q),
        ])->values()->all()];
    }

    /** Trecho de texto simples (sem Markdown nem HTML) em torno da primeira ocorrência, centrado no termo buscado. */
    public static function snippet(string $markdown, string $q): string
    {
        // 1. código em bloco: some
        $text = (string) preg_replace('/```[\s\S]*?```/u', '', $markdown);
        // 2. imagens: fica o texto alternativo
        $text = (string) preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', '$1', $text);
        // 3. links: fica o texto
        $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $text);
        // 4. H1 do início (o título da página): some, para o trecho não repetir o título
        $text = (string) preg_replace('/^\s*#\s*[^\n]*\R/u', '', $text);
        // 5. marcadores (negrito, itálico, código em linha, headings, tabela): sem deixar espaço
        $text = (string) preg_replace('/[`*_>#|~]+/u', '', $text);
        // 6. HTML: some
        $text = (string) preg_replace('/<[^>]*>/u', '', $text);
        // 7. espaços em branco colapsam
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        // 8. espaço antes de pontuação (vim de um marcador removido): some
        $text = (string) preg_replace('/\s+([.,;:!?])/u', '$1', $text);
        $text = trim($text);
        $pos = mb_stripos($text, $q);
        if ($pos === false) {
            return mb_substr($text, 0, 160).(mb_strlen($text) > 160 ? '…' : '');
        }
        $start = max(0, $pos - 80);
        $piece = mb_substr($text, $start, 160);

        return ($start > 0 ? '…' : '').$piece.($start + 160 < mb_strlen($text) ? '…' : '');
    }

    // ---------------------------------------------------------------- documentações

    /** @param array<string,mixed> $in */
    public function createCollection(array $in, User $by): DocCollection
    {
        $data = $this->collectionFields($in, null);
        $collection = DocCollection::create($data + ['position' => (int) DocCollection::max('position') + 1]);
        AuditLogger::record('docs.collection_changed', 'doc_collection', $collection->id, ['change' => 'created', 'slug' => $collection->slug], null, $by, context: ['object_name' => $collection->name]);

        return $collection;
    }

    /**
     * @param  array<string,mixed>  $in
     * @return array{0:DocCollection,1:list<string>}
     */
    public function updateCollection(string $slug, array $in, User $by): array
    {
        $collection = $this->collection($slug);
        $warnings = [];
        $data = $this->collectionFields($in + ['slug' => $collection->slug, 'name' => $collection->name], $collection);
        if (array_key_exists('position', $in)) {
            $data['position'] = max(0, (int) $in['position']);
        }
        if ($data['slug'] !== $collection->slug) {
            $warnings[] = "Links antigos para \"/docs/{$collection->slug}\" deixam de funcionar.";
        }
        $collection->update($data);
        AuditLogger::record('docs.collection_changed', 'doc_collection', $collection->id, ['change' => 'updated', 'slug' => $collection->slug], null, $by, context: ['object_name' => $collection->name]);

        return [$collection->fresh() ?? $collection, $warnings];
    }

    public function deleteCollection(string $slug, User $by): void
    {
        $collection = $this->collection($slug);
        if ($collection->pages()->exists()) {
            throw ApiProblem::conflict('Só dá para apagar uma documentação sem páginas. Mova ou apague as páginas antes.', 'docs_collection_not_empty');
        }
        $collection->delete();
        AuditLogger::record('docs.collection_changed', 'doc_collection', $collection->id, ['change' => 'deleted', 'slug' => $collection->slug], null, $by, context: ['object_name' => $collection->name]);
    }

    // ---------------------------------------------------------------- páginas

    /** @param array<string,mixed> $in */
    public function createPage(string $collectionSlug, array $in, User $by): DocPage
    {
        $collection = $this->collection($collectionSlug);
        $errors = [];
        $slug = $this->validSlug($in['slug'] ?? null, $collection, null, $errors);
        $title = $this->validTitle($in['title'] ?? null, $errors);
        $group = $this->validGroup($in['group'] ?? '', $errors);
        $body = $this->validBody((string) ($in['markdown'] ?? ''), $errors);
        $this->failIf($errors);

        $page = DB::transaction(function () use ($collection, $slug, $title, $group, $body, $in, $by) {
            $position = isset($in['position']) ? max(0, (int) $in['position']) : (int) DocPage::where('collection_id', $collection->id)->max('position') + 1;
            $page = DocPage::create([
                'collection_id' => $collection->id, 'slug' => $slug, 'title' => $title, 'group_name' => $group, 'position' => $position,
                'body' => $body, 'version' => 1, 'edited_by' => $by->id, 'edited_by_name' => $by->name, 'edited_at' => now('UTC'),
            ]);
            DocPageVersion::create(['page_id' => $page->id, 'version' => 1, 'title' => $title, 'body' => $body, 'note' => null, 'imported' => false,
                'author_id' => $by->id, 'author_name' => $by->name, 'created_at' => now('UTC')]);

            return $page;
        });
        AuditLogger::record('docs.page_created', 'doc_page', $page->id, ['collection' => $collection->slug, 'slug' => $slug, 'version' => 1], null, $by, context: ['object_name' => $title]);

        return $page;
    }

    /**
     * Move a página (grupo, posição) e/ou muda o endereço, sem criar versão.
     *
     * @param  array<string,mixed>  $in
     * @return array{0:DocPage,1:list<string>}
     */
    public function movePage(string $collectionSlug, string $slug, array $in, User $by): array
    {
        $collection = $this->collection($collectionSlug);
        $page = $this->findPage($collection, $slug);

        return DB::transaction(fn () => [$page, $this->applyProperties($page, $collection, $in, $by)]);
    }

    /** @return list<string> avisos */
    public function deletePage(string $collectionSlug, string $slug, User $by): array
    {
        $collection = $this->collection($collectionSlug);
        $page = $this->findPage($collection, $slug);
        $warnings = [];
        DB::transaction(function () use ($page, &$warnings) {
            $labels = DocShortcut::where('page_id', $page->id)->pluck('label')->all();
            if ($labels !== []) {
                $warnings[] = 'O atalho "'.implode('", "', $labels).'" da página inicial foi removido junto.';
            }
            $page->delete();
        });
        AuditLogger::record('docs.page_deleted', 'doc_page', $page->id, ['collection' => $collection->slug, 'slug' => $page->slug, 'version' => $page->version], null, $by, context: ['object_name' => $page->title]);

        return $warnings;
    }

    // ---------------------------------------------------------------- rascunho e publicação

    /** @return array<string,mixed> */
    public function draft(string $collectionSlug, string $slug, User $user): array
    {
        $page = $this->findPage($this->collection($collectionSlug), $slug);
        $draft = DocPageDraft::where('page_id', $page->id)->where('user_id', $user->id)->first();

        return [
            'draft' => $draft ? ['baseVersion' => $draft->base_version, 'title' => $draft->title, 'markdown' => $draft->body, 'updatedAt' => $draft->updated_at?->toIso8601String()] : null,
            'currentVersion' => $page->version,
        ];
    }

    /** @param array<string,mixed> $in */
    public function saveDraft(string $collectionSlug, string $slug, array $in, User $user): string
    {
        $page = $this->findPage($this->collection($collectionSlug), $slug);
        $errors = [];
        $base = $this->baseVersion($in, $errors);
        $title = $this->validTitle($in['title'] ?? null, $errors);
        $body = (string) ($in['markdown'] ?? '');
        if (strlen($body) > MarkdownGuard::MAX_BYTES) {
            $errors['markdown'][] = 'O texto passa de 200 KB. Divida em duas páginas.';
        }
        $this->failIf($errors);
        $draft = DocPageDraft::updateOrCreate(['page_id' => $page->id, 'user_id' => $user->id], ['base_version' => $base, 'title' => $title, 'body' => $body]);
        $draft->touch();

        return $draft->updated_at?->toIso8601String() ?? now('UTC')->toIso8601String();
    }

    public function discardDraft(string $collectionSlug, string $slug, User $user): void
    {
        $page = $this->findPage($this->collection($collectionSlug), $slug);
        DocPageDraft::where('page_id', $page->id)->where('user_id', $user->id)->delete();
    }

    /**
     * Publica o texto (e, se vierem, o grupo, a posição e o endereço) em uma versão nova: tudo ou nada.
     *
     * @param  array<string,mixed>  $in
     * @return array{0:DocPage,1:list<string>}
     */
    public function publish(string $collectionSlug, string $slug, array $in, User $by): array
    {
        $collection = $this->collection($collectionSlug);
        $errors = [];
        $base = $this->baseVersion($in, $errors);
        $title = $this->validTitle($in['title'] ?? null, $errors);
        $body = $this->validBody((string) ($in['markdown'] ?? ''), $errors);
        $note = $this->validNote($in['note'] ?? null, $errors);
        $this->failIf($errors);

        $warnings = [];
        $page = DB::transaction(function () use ($collection, $slug, $in, $base, $title, $body, $note, $by, &$warnings) {
            $page = DocPage::where('collection_id', $collection->id)->where('slug', $slug)->lockForUpdate()->first() ?? $this->findPage($collection, $slug);
            $this->assertBase($page, $base);
            $warnings = $this->applyProperties($page, $collection, $in, $by, record: false);

            return $this->newVersion($page, $title, $body, $note, $by, false);
        });
        AuditLogger::record('docs.page_published', 'doc_page', $page->id, ['collection' => $collection->slug, 'slug' => $page->slug, 'version' => $page->version], null, $by, context: ['object_name' => $page->title]);

        return [$page, $warnings];
    }

    /** @return array<string,mixed> */
    public function versions(string $collectionSlug, string $slug, int $limit, ?int $before): array
    {
        $page = $this->findPage($this->collection($collectionSlug), $slug);
        $query = DocPageVersion::where('page_id', $page->id)->orderByDesc('version');
        if ($before !== null) {
            $query->where('version', '<', $before);
        }

        return [
            'currentVersion' => $page->version,
            'data' => $query->limit(max(1, min(200, $limit)))->get()->map(fn (DocPageVersion $v) => $this->versionData($v, false))->values()->all(),
        ];
    }

    /** @return array<string,mixed> */
    public function version(string $collectionSlug, string $slug, int $n): array
    {
        $page = $this->findPage($this->collection($collectionSlug), $slug);

        return $this->versionData($this->versionOf($page, $n), true);
    }

    /**
     * @param  array<string,mixed>  $in
     * @return array{0:DocPage,1:list<string>}
     */
    public function restore(string $collectionSlug, string $slug, int $n, array $in, User $by): array
    {
        $collection = $this->collection($collectionSlug);
        $errors = [];
        $base = $this->baseVersion($in, $errors);
        $note = $this->validNote($in['note'] ?? null, $errors);
        $this->failIf($errors);

        $page = DB::transaction(function () use ($collection, $slug, $n, $base, $note, $by) {
            $page = DocPage::where('collection_id', $collection->id)->where('slug', $slug)->lockForUpdate()->first() ?? $this->findPage($collection, $slug);
            $old = $this->versionOf($page, $n);
            $this->assertBase($page, $base);

            return $this->newVersion($page, $old->title, LeadingHeading::strip($old->body), $note ?? "Restaurada da versão $n.", $by, false);
        });
        AuditLogger::record('docs.page_restored', 'doc_page', $page->id, ['collection' => $collection->slug, 'slug' => $page->slug, 'version' => $page->version, 'from' => $n], null, $by, context: ['object_name' => $page->title]);

        return [$page, []];
    }

    // ---------------------------------------------------------------- atalhos

    /**
     * @param  array<string,mixed>  $in
     * @return list<array{id:string,label:string,collection:string,slug:string,title:string}>
     */
    public function saveShortcuts(array $in, User $by): array
    {
        $items = array_values((array) ($in['items'] ?? []));
        if (count($items) > self::MAX_SHORTCUTS) {
            throw ApiProblem::validation(['items' => ['Use no máximo '.self::MAX_SHORTCUTS.' atalhos.']]);
        }
        $rows = [];
        foreach ($items as $i => $item) {
            $label = trim((string) ($item['label'] ?? ''));
            $collection = DocCollection::where('slug', (string) ($item['collection'] ?? ''))->first();
            $page = $collection ? DocPage::where('collection_id', $collection->id)->where('slug', (string) ($item['slug'] ?? ''))->first() : null;
            if ($label === '' || mb_strlen($label) > 80 || ! $page) {
                throw ApiProblem::validation(["items.$i" => ['Cada atalho precisa de um texto (até 80 caracteres) e de uma página que exista.']]);
            }
            $rows[] = ['label' => $label, 'page_id' => $page->id];
        }
        DB::transaction(function () use ($rows) {
            DocShortcut::query()->delete();
            foreach ($rows as $i => $row) {
                DocShortcut::create($row + ['position' => $i]);
            }
        });
        AuditLogger::record('docs.shortcuts_changed', 'doc_shortcut', null, ['count' => count($rows)], null, $by);

        return $this->shortcuts();
    }

    // ---------------------------------------------------------------- internos

    public function collection(string $slug): DocCollection
    {
        return DocCollection::where('slug', $slug)->first() ?? throw new ApiProblem(404, 'Não encontrado', 'Documentação não encontrada.', 'docs_not_found');
    }

    /** Página pelo endereço; com $movedHint, o endereço antigo de uma página renomeada responde 404 com o novo. */
    public function findPage(DocCollection $collection, string $slug, bool $movedHint = false): DocPage
    {
        $page = DocPage::where('collection_id', $collection->id)->where('slug', $slug)->first();
        if ($page) {
            return $page;
        }
        $moved = $movedHint ? DocPage::where('collection_id', $collection->id)->where('previous_slug', $slug)->first() : null;

        throw new ApiProblem(404, 'Não encontrado', 'Página não encontrada.', 'docs_not_found', [], $moved ? ['movedTo' => ['slug' => $moved->slug]] : []);
    }

    /** @return Collection<int,DocPage> */
    private function orderedPages(DocCollection $collection): Collection
    {
        $pages = DocPage::where('collection_id', $collection->id)->orderBy('position')->orderBy('title')->get();
        // os grupos aparecem na ordem da primeira página de cada um; dentro do grupo, pela posição
        $order = [];
        foreach ($pages as $p) {
            $order[$p->group_name] ??= count($order);
        }

        return $pages->sortBy(fn (DocPage $p) => sprintf('%05d%08d', $order[$p->group_name], $p->position))->values();
    }

    private function versionOf(DocPage $page, int $n): DocPageVersion
    {
        return DocPageVersion::where('page_id', $page->id)->where('version', $n)->first()
            ?? throw ApiProblem::validation(['version' => ["A versão $n não existe."]]);
    }

    private function newVersion(DocPage $page, string $title, string $body, ?string $note, User $by, bool $imported): DocPage
    {
        $version = $page->version + 1;
        DocPageVersion::create(['page_id' => $page->id, 'version' => $version, 'title' => $title, 'body' => $body, 'note' => $note, 'imported' => $imported,
            'author_id' => $by->id, 'author_name' => $by->name, 'created_at' => now('UTC')]);
        $page->update(['title' => $title, 'body' => $body, 'version' => $version, 'source_hash' => null, 'edited_by' => $by->id, 'edited_by_name' => $by->name, 'edited_at' => now('UTC')]);
        DocPageDraft::where('page_id', $page->id)->where('user_id', $by->id)->delete();

        return $page;
    }

    /** @param  array<string,list<string>>  $errors */
    private function baseVersion(array $in, array &$errors): int
    {
        $base = filter_var($in['baseVersion'] ?? null, FILTER_VALIDATE_INT);
        if ($base === false || $base < 1) {
            $errors['baseVersion'][] = 'Informe a versão em que você começou a editar.';

            return 0;
        }

        return $base;
    }

    private function assertBase(DocPage $page, int $base): void
    {
        if ($base > $page->version) {
            throw ApiProblem::validation(['baseVersion' => ["A versão $base não existe."]]);
        }
        if ($base < $page->version) {
            throw new ApiProblem(409, 'Conflito', 'Outra pessoa publicou esta página depois que você começou a editar. Veja a diferença e escolha o que fazer.', 'docs_conflict', [], [
                'current' => ['version' => $page->version, 'title' => $page->title, 'markdown' => $page->body, 'updatedAt' => $this->updatedAt($page),
                    'updatedBy' => $page->edited_by_name ? ['name' => $page->edited_by_name] : null],
            ]);
        }
    }

    /**
     * Grupo, posição e endereço da página (mesma validação no PATCH e no publish). Devolve os avisos.
     *
     * @param  array<string,mixed>  $in
     * @return list<string>
     */
    private function applyProperties(DocPage $page, DocCollection $collection, array $in, User $by, bool $record = true): array
    {
        $errors = [];
        $changes = [];
        if (array_key_exists('group', $in)) {
            $changes['group_name'] = $this->validGroup($in['group'], $errors);
        }
        if (array_key_exists('position', $in)) {
            $position = filter_var($in['position'], FILTER_VALIDATE_INT);
            if ($position === false || $position < 0) {
                $errors['position'][] = 'A posição é um número a partir de 0.';
            } else {
                $changes['position'] = $position;
            }
        }
        $warnings = [];
        if (array_key_exists('slug', $in) && (string) $in['slug'] !== $page->slug) {
            $new = $this->validSlug($in['slug'], $collection, $page, $errors);
            $changes['previous_slug'] = $page->slug;
            $changes['slug'] = $new;
            $warnings[] = "Links antigos para \"/docs/{$collection->slug}/{$page->slug}\" deixam de funcionar.";
        }
        $this->failIf($errors);
        if ($changes !== []) {
            $page->update($changes);
            if ($record) {
                AuditLogger::record('docs.page_moved', 'doc_page', $page->id, ['collection' => $collection->slug, 'slug' => $page->slug, 'version' => $page->version], null, $by, context: ['object_name' => $page->title]);
            }
        }

        return $warnings;
    }

    /** @param  array<string,list<string>>  $errors */
    private function validSlug(mixed $slug, DocCollection $collection, ?DocPage $self, array &$errors): string
    {
        $slug = is_string($slug) ? trim($slug) : '';
        if ($slug === '' || strlen($slug) > 60 || preg_match(self::SLUG, $slug) !== 1) {
            $errors['slug'][] = 'O endereço usa só letras minúsculas, números e hífen, com até 60 caracteres.';
        } elseif (in_array($slug, self::RESERVED_PAGES, true)) {
            $errors['slug'][] = 'Este endereço é reservado (por exemplo, "pages" e "draft"). Escolha outro.';
        } elseif (DocPage::where('collection_id', $collection->id)->where('slug', $slug)->when($self, fn ($q) => $q->where('id', '!=', $self?->id))->exists()) {
            $errors['slug'][] = 'Já existe uma página com este endereço nesta documentação.';
        }

        return $slug;
    }

    /** @param  array<string,list<string>>  $errors */
    private function validTitle(mixed $title, array &$errors): string
    {
        $title = trim(strip_tags(is_string($title) ? $title : ''));
        if ($title === '' || mb_strlen($title) > 120) {
            $errors['title'][] = 'Dê um título à página, com até 120 caracteres.';
        }

        return $title;
    }

    /** @param  array<string,list<string>>  $errors */
    private function validGroup(mixed $group, array &$errors): string
    {
        $group = trim(strip_tags(is_string($group) ? $group : ''));
        if (mb_strlen($group) > 60) {
            $errors['group'][] = 'O grupo tem no máximo 60 caracteres.';
        }

        return $group;
    }

    /** @param  array<string,list<string>>  $errors */
    private function validBody(string $body, array &$errors): string
    {
        foreach (MarkdownGuard::problems($body) as $problem) {
            $errors['markdown'][] = $problem;
        }

        return LeadingHeading::strip($body); // o título da página é o campo título, não um H1 do texto
    }

    /** @param  array<string,list<string>>  $errors */
    private function validNote(mixed $note, array &$errors): ?string
    {
        $note = trim(strip_tags(is_string($note) ? $note : ''));
        if (mb_strlen($note) > 300) {
            $errors['note'][] = 'A nota tem no máximo 300 caracteres.';
        }

        return $note === '' ? null : $note;
    }

    /**
     * @param  array<string,mixed>  $in
     * @return array{slug:string,name:string,description:string,icon:string}
     */
    private function collectionFields(array $in, ?DocCollection $self): array
    {
        $errors = [];
        $slug = is_string($in['slug'] ?? null) ? trim($in['slug']) : '';
        if ($slug === '' || strlen($slug) > 60 || preg_match(self::SLUG, $slug) !== 1) {
            $errors['slug'][] = 'O endereço usa só letras minúsculas, números e hífen, com até 60 caracteres.';
        } elseif (in_array($slug, self::RESERVED_COLLECTIONS, true)) {
            $errors['slug'][] = 'Este endereço é reservado (por exemplo, "search" e "assets"). Escolha outro.';
        } elseif (DocCollection::where('slug', $slug)->when($self, fn ($q) => $q->where('id', '!=', $self?->id))->exists()) {
            $errors['slug'][] = 'Já existe uma documentação com este endereço.';
        }
        $name = trim(strip_tags((string) ($in['name'] ?? '')));
        if ($name === '' || mb_strlen($name) > 80) {
            $errors['name'][] = 'Dê um nome à documentação, com até 80 caracteres.';
        }
        $description = trim(strip_tags((string) ($in['description'] ?? $self->description ?? '')));
        if (mb_strlen($description) > 200) {
            $errors['description'][] = 'A descrição tem no máximo 200 caracteres.';
        }
        $icon = trim((string) ($in['icon'] ?? $self->icon ?? 'pi-book'));
        if (preg_match('/^pi-[a-z0-9-]{1,36}$/', $icon) !== 1) {
            $errors['icon'][] = 'Escolha um ícone da lista.';
        }
        $this->failIf($errors);

        return ['slug' => $slug, 'name' => $name, 'description' => $description, 'icon' => $icon];
    }

    /** @param  array<string,list<string>>  $errors */
    private function failIf(array $errors): void
    {
        if ($errors !== []) {
            throw ApiProblem::validation($errors);
        }
    }

    /** @return array<string,mixed> */
    private function collectionData(DocCollection $c): array
    {
        return ['slug' => $c->slug, 'name' => $c->name, 'description' => $c->description, 'icon' => $c->icon, 'position' => $c->position];
    }

    private function updatedAt(DocPage $p): string
    {
        return ($p->edited_at ?? $p->updated_at ?? $p->created_at)?->toIso8601String() ?? '';
    }

    /** @return array<string,mixed> */
    public function pageData(DocPage $page, ?DocCollection $collection = null): array
    {
        $collection ??= $page->collection;

        return [
            'collection' => ['slug' => $collection->slug, 'name' => $collection->name],
            'slug' => $page->slug, 'title' => $page->title, 'group' => $page->group_name, 'position' => $page->position,
            'markdown' => $page->body, 'version' => $page->version, 'updatedAt' => $this->updatedAt($page),
            'updatedBy' => $page->edited_by_name ? ['name' => $page->edited_by_name] : null,
        ];
    }

    /** @return array<string,mixed> */
    private function versionData(DocPageVersion $v, bool $withText): array
    {
        return array_filter([
            'version' => $v->version, 'title' => $v->title, 'note' => $v->note, 'imported' => $v->imported,
            'author' => $v->author_name ? ['name' => $v->author_name] : null, 'createdAt' => $v->created_at->toIso8601String(),
            'markdown' => $withText ? $v->body : null,
        ], fn ($x, $k) => $k !== 'markdown' || $withText, ARRAY_FILTER_USE_BOTH);
    }
}
