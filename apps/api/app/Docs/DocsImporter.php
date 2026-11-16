<?php

namespace App\Docs;

use App\Models\DocCollection;
use App\Models\DocPage;
use App\Models\DocPageDraft;
use App\Models\DocPageVersion;
use App\Models\DocShortcut;
use Illuminate\Support\Facades\DB;

/**
 * Importa os guias do repositório (apps/api/resources/docs, cópia de docs/) para a Base de conhecimento. Idempotente:
 *  - página que não existe é criada na versão 1 ("Importada do repositório");
 *  - página que ainda está na versão 1 e veio de uma importação só é atualizada se o texto de origem mudou;
 *  - página editada pelo sistema (versão > 1, ou criada pela tela) nunca é tocada, salvo com $reset (só em ambiente local);
 *  - o H1 inicial do arquivo é removido: o título da página é o do manifesto.
 * Links relativos entre os guias viram /docs/{documentação}/{página}; imagens relativas viram /api/v1/docs/assets/{id}.
 */
class DocsImporter
{
    public function __construct(private readonly DocAssetService $assets, private readonly ?string $root = null) {}

    /**
     * @param  string|null  $reset  "documentação/página": volta essa página para a versão 1 do repositório, descartando versões e rascunhos (uso local)
     * @return array{collections:int,created:int,updated:int,kept:int,images:int,shortcuts:int,reset:int,warnings:list<string>}
     */
    public function run(?string $reset = null): array
    {
        $root = $this->root ?? resource_path('docs');
        $stats = ['collections' => 0, 'created' => 0, 'updated' => 0, 'kept' => 0, 'images' => 0, 'shortcuts' => 0, 'reset' => 0, 'warnings' => []];
        if (! is_file("$root/manifest.json")) {
            $stats['warnings'][] = 'manifest.json não encontrado em '.$root;

            return $stats;
        }
        $manifest = (array) json_decode((string) file_get_contents("$root/manifest.json"), true);

        $images = [];
        foreach ((array) ($manifest['images'] ?? []) as $folder) {
            foreach (glob("$root/$folder/*") ?: [] as $path) {
                if (! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg'], true)) {
                    continue;
                }
                $name = basename($path);
                $images[$name] = $this->assets->importFile($path, $name)->id;
                $stats['images']++;
            }
        }

        // arquivo de origem → [documentação, página]; o link relativo é resolvido primeiro dentro da mesma documentação
        $targets = [];
        foreach ((array) $manifest['collections'] as $c) {
            foreach ((array) $c['pages'] as $p) {
                $targets[basename((string) $p['file'])][] = ['collection' => $c['slug'], 'slug' => $p['slug']];
            }
        }

        foreach ((array) $manifest['collections'] as $i => $c) {
            DB::transaction(function () use ($c, $i, $root, $images, $targets, $reset, &$stats) {
                $collection = DocCollection::where('slug', $c['slug'])->first();
                if (! $collection) {
                    $collection = DocCollection::create(['slug' => $c['slug'], 'name' => $c['name'], 'description' => $c['description'] ?? '', 'icon' => $c['icon'] ?? 'pi-book', 'position' => $i + 1]);
                    $stats['collections']++;
                }
                foreach (array_values((array) $c['pages']) as $n => $p) {
                    $path = "$root/{$p['file']}";
                    if (! is_file($path)) {
                        $stats['warnings'][] = "Arquivo de origem não encontrado: {$p['file']}";

                        continue;
                    }
                    $body = $this->convert((string) file_get_contents($path), $c['slug'], $images, $targets, $stats['warnings'], (string) $p['file']);
                    $problems = MarkdownGuard::problems($body);
                    if ($problems !== []) {
                        $stats['warnings'][] = "{$p['file']}: ".implode(' ', $problems);

                        continue;
                    }
                    $this->importPage($collection, $p, $n + 1, $body, $stats, $reset === $c['slug'].'/'.$p['slug']);
                }
            });
        }

        if ($reset !== null && $stats['reset'] === 0) {
            $stats['warnings'][] = "Página \"$reset\" não encontrada no manifesto ou ainda não existe na base.";
        }
        $this->seedShortcuts($stats);

        return $stats;
    }

    /**
     * Atalhos da home ("Comece pelo que você faz") padrão da importação: só criados quando a lista está vazia,
     * nunca sobrescrevendo atalhos já editados pela tela.
     *
     * @param  array<string,mixed>  $stats
     */
    private function seedShortcuts(array &$stats): void
    {
        if (DocShortcut::query()->exists()) {
            return;
        }

        $defaults = [
            ['label' => 'Configuro integrações', 'collection' => 'integracoes', 'slug' => 'criar-integracao'],
            ['label' => 'Monto formulários', 'collection' => 'integracoes', 'slug' => 'consumir-formulario'],
            ['label' => 'Desenho fluxos', 'collection' => 'regras-de-decisao', 'slug' => 'usar-no-fluxo'],
            ['label' => 'Mantenho as regras do negócio', 'collection' => 'regras-de-decisao', 'slug' => 'criar-regra'],
            ['label' => 'Dou suporte', 'collection' => 'integracoes', 'slug' => 'operacao-e-suporte'],
            ['label' => 'Quero ver um caso pronto', 'collection' => 'regras-de-decisao', 'slug' => 'exemplo-alcada-de-aprovacao'],
        ];
        DB::transaction(function () use ($defaults, $stats) {
            foreach ($defaults as $i => $item) {
                $page = DocPage::where('collection_id', DocCollection::where('slug', $item['collection'])->value('id'))
                    ->where('slug', $item['slug'])->first();
                if (! $page) {
                    $stats['warnings'][] = "Atalho \"{$item['label']}\" não criado: página {$item['collection']}/{$item['slug']} não encontrada.";

                    continue;
                }
                DocShortcut::create(['page_id' => $page->id, 'label' => $item['label'], 'position' => $i]);
            }
            $stats['shortcuts'] = DocShortcut::count();
        });
    }

    /** @param  array<string,mixed>  $p @param  array<string,int>  $stats */
    private function importPage(DocCollection $collection, array $p, int $position, string $body, array &$stats, bool $reset = false): void
    {
        $hash = hash('sha256', $p['title']."\n".$p['group']."\n".$position."\n".$body);
        $page = DocPage::where('collection_id', $collection->id)->where('slug', $p['slug'])->first();
        if (! $page) {
            $page = DocPage::create(['collection_id' => $collection->id, 'slug' => $p['slug'], 'title' => $p['title'], 'group_name' => $p['group'], 'position' => $position,
                'body' => $body, 'version' => 1, 'source_hash' => $hash]);
            DocPageVersion::create(['page_id' => $page->id, 'version' => 1, 'title' => $p['title'], 'body' => $body, 'note' => 'Importada do repositório.', 'imported' => true, 'created_at' => now('UTC')]);
            $stats['created']++;

            return;
        }
        if ($reset) {
            DocPageVersion::where('page_id', $page->id)->delete();
            DocPageDraft::where('page_id', $page->id)->delete();
            $page->update(['title' => $p['title'], 'group_name' => $p['group'], 'position' => $position, 'body' => $body, 'version' => 1, 'source_hash' => $hash,
                'edited_by' => null, 'edited_by_name' => null, 'edited_at' => null]);
            DocPageVersion::create(['page_id' => $page->id, 'version' => 1, 'title' => $p['title'], 'body' => $body, 'note' => 'Importada do repositório.', 'imported' => true, 'created_at' => now('UTC')]);
            $stats['reset']++;

            return;
        }
        if ($page->version !== 1 || $page->source_hash === null) {
            $stats['kept']++; // editada pelo sistema: a versão do sistema vale

            return;
        }
        if ($page->source_hash === $hash) {
            return;
        }
        $page->update(['title' => $p['title'], 'group_name' => $p['group'], 'position' => $position, 'body' => $body, 'source_hash' => $hash]);
        DocPageVersion::where('page_id', $page->id)->where('version', 1)->update(['title' => $p['title'], 'body' => $body]);
        $stats['updated']++;
    }

    /**
     * @param  array<string,string>  $images  nome do arquivo → id da imagem
     * @param  array<string,list<array{collection:string,slug:string}>>  $targets
     * @param  list<string>  $warnings
     */
    private function convert(string $markdown, string $collection, array $images, array $targets, array &$warnings, string $file): string
    {
        $markdown = LeadingHeading::strip($markdown); // o título da página vem do manifesto, não do H1 do arquivo
        $markdown = (string) preg_replace_callback('/(!\[[^\]]*\]\()([^)\s]+)(\))/u', function (array $m) use ($images, &$warnings, $file) {
            $name = basename($m[2]);
            if (str_starts_with($m[2], 'http') || str_starts_with($m[2], '/')) {
                return $m[0];
            }
            if (! isset($images[$name])) {
                $warnings[] = "$file: imagem \"{$m[2]}\" não encontrada.";

                return $m[0];
            }

            return $m[1].'/api/v1/docs/assets/'.$images[$name].$m[3];
        }, $markdown);

        return (string) preg_replace_callback('/(?<!!)(\[[^\]]*\]\()([^)\s#]+\.md)(#[^)\s]*)?(\))/u', function (array $m) use ($collection, $targets, &$warnings, $file) {
            $options = $targets[basename($m[2])] ?? [];
            $pick = collect($options)->firstWhere('collection', $collection) ?? ($options[0] ?? null);
            if (! $pick) {
                $warnings[] = "$file: link \"{$m[2]}\" não leva a nenhuma página importada.";

                return $m[0];
            }

            return $m[1].'/docs/'.$pick['collection'].'/'.$pick['slug'].$m[3].$m[4];
        }, $markdown);
    }
}
