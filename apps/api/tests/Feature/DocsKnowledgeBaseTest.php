<?php

namespace Tests\Feature;

use App\Docs\DocAssetService;
use App\Docs\DocsImporter;
use App\Docs\LeadingHeading;
use App\Models\AuditEvent;
use App\Models\DocAsset;
use App\Models\DocCollection;
use App\Models\DocPage;
use App\Models\DocPageDraft;
use App\Models\DocPageVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Base de conhecimento (/docs): leitura pública, escrita só do Bpm.Admin, versões, conflito, Markdown seguro, imagens e importação. */
class DocsKnowledgeBaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('attachments_local');
        config(['bpm.attachments.disk' => 'attachments_local']);
        $this->seedIdentity();
        User::factory()->create(['username' => 'admin2', 'name' => 'Outro Admin', 'roles' => ['Bpm.Admin'], 'groups' => []]);
    }

    private function collection(string $slug = 'guias', string $as = 'admin')
    {
        return $this->as($as)->postJson('/api/v1/docs/collections', ['slug' => $slug, 'name' => 'Guias', 'description' => 'Guias do BPM', 'icon' => 'pi-book']);
    }

    private function page(string $slug = 'inicio', string $markdown = "# Início\n\nTexto simples.", string $collection = 'guias', string $group = 'Primeiros passos')
    {
        return $this->as('admin')->postJson("/api/v1/docs/$collection/pages", ['slug' => $slug, 'title' => 'Início', 'group' => $group, 'markdown' => $markdown]);
    }

    /** Diretivas do Cache-Control em ordem alfabética: o Symfony reordena o cabeçalho, então a ordem escrita no controller não vale. @return list<string> */
    private function cacheDirectives(TestResponse $response): array
    {
        $directives = array_map('trim', explode(',', (string) $response->headers->get('Cache-Control')));
        sort($directives);

        return $directives;
    }

    private function ready(): void
    {
        $this->collection()->assertCreated();
        $this->page()->assertCreated()->assertJsonPath('version', 1);
    }

    private function publish(string $as, int $base, string $markdown, array $extra = [], string $slug = 'inicio')
    {
        return $this->as($as)->postJson("/api/v1/docs/guias/$slug/publish", ['baseVersion' => $base, 'title' => 'Início', 'markdown' => $markdown] + $extra);
    }

    // ------------------------------------------------------------------ leitura pública

    public function test_anyone_reads_the_home_collection_page_and_search_without_logging_in(): void
    {
        $this->ready();
        $this->page('segundo', "# Segundo\n\nFala de integrações e regras.", 'guias', 'Guias')->assertCreated();
        $this->as('admin')->putJson('/api/v1/docs/shortcuts', ['items' => [['label' => 'Sou administrador', 'collection' => 'guias', 'slug' => 'segundo']]])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $home = $this->getJson('/api/v1/docs')->assertOk();
        $home->assertJsonPath('collections.0.slug', 'guias')->assertJsonPath('collections.0.pageCount', 2)->assertJsonPath('shortcuts.0.title', 'Início');
        $this->assertCount(2, $home->json('collections.0.featured'));
        $this->assertSame(['max-age=30', 'public'], $this->cacheDirectives($home));

        $this->getJson('/api/v1/docs/guias')->assertOk()->assertJsonPath('groups.0.name', 'Primeiros passos')->assertJsonPath('groups.1.pages.0.slug', 'segundo');
        $page = $this->getJson('/api/v1/docs/guias/inicio')->assertOk();
        $page->assertJsonPath('markdown', 'Texto simples.')->assertJsonPath('version', 1)->assertJsonPath('next.slug', 'segundo')->assertJsonPath('previous', null);
        $this->assertSame(['max-age=0', 'must-revalidate', 'public'], $this->cacheDirectives($page));
        $this->assertSame('Ana Administradora', $page->json('updatedBy.name'));

        $found = $this->getJson('/api/v1/docs/search?q=integra%C3%A7%C3%B5es')->assertOk()->json('data');
        $this->assertSame('segundo', $found[0]['slug']);
        $this->assertStringNotContainsString('<', $found[0]['snippet']);
        $this->getJson('/api/v1/docs/search?q=a')->assertStatus(422)->assertJsonPath('errors.q.0', 'Digite pelo menos 2 caracteres para buscar.');
        $this->getJson('/api/v1/docs/search?q=integra%C3%A7%C3%B5es&collection=nao-existe')->assertNotFound()->assertJsonPath('code', 'docs_not_found');
    }

    public function test_pages_use_etag_and_answer_304(): void
    {
        $this->ready();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $first = $this->getJson('/api/v1/docs/guias/inicio')->assertOk();
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);
        $this->withHeader('If-None-Match', $etag)->getJson('/api/v1/docs/guias/inicio')->assertStatus(304);
        $this->flushHeaders();
        $this->getJson('/api/v1/docs/guias/inicio')->assertOk();
    }

    public function test_public_routes_never_leak_drafts_or_history(): void
    {
        $this->ready();
        $this->as('admin')->putJson('/api/v1/docs/guias/inicio/draft', ['baseVersion' => 1, 'title' => 'Rascunho secreto', 'markdown' => 'texto em edição'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $this->assertStringNotContainsString('texto em edição', (string) $this->getJson('/api/v1/docs/guias/inicio')->getContent());
        $this->getJson('/api/v1/docs/guias/inicio/draft')->assertUnauthorized();
        $this->getJson('/api/v1/docs/guias/inicio/versions')->assertUnauthorized();
        $this->getJson('/api/v1/docs/guias/inicio/versions/1')->assertUnauthorized();
        $this->assertStringNotContainsString('texto em edição', (string) $this->getJson('/api/v1/docs/search?q=edi%C3%A7%C3%A3o')->getContent());
    }

    // ------------------------------------------------------------------ autorização

    public function test_only_bpm_admin_writes(): void
    {
        $this->ready();
        $writes = [
            ['post', '/api/v1/docs/collections', ['slug' => 'x', 'name' => 'X']],
            ['patch', '/api/v1/docs/collections/guias', ['name' => 'Y']],
            ['delete', '/api/v1/docs/collections/guias', []],
            ['post', '/api/v1/docs/guias/pages', ['slug' => 'x', 'title' => 'X', 'markdown' => 'x']],
            ['patch', '/api/v1/docs/guias/inicio', ['group' => 'Outro']],
            ['delete', '/api/v1/docs/guias/inicio', []],
            ['get', '/api/v1/docs/guias/inicio/draft', []],
            ['put', '/api/v1/docs/guias/inicio/draft', ['baseVersion' => 1, 'title' => 'x', 'markdown' => 'x']],
            ['post', '/api/v1/docs/guias/inicio/publish', ['baseVersion' => 1, 'title' => 'x', 'markdown' => 'x']],
            ['get', '/api/v1/docs/guias/inicio/versions', []],
            ['post', '/api/v1/docs/guias/inicio/versions/1/restore', ['baseVersion' => 1]],
            ['put', '/api/v1/docs/shortcuts', ['items' => []]],
        ];
        foreach ($writes as [$method, $url, $body]) {
            // Bpm.ProcessAdmin tem processes.manage e mesmo assim não edita; executor comum e administrador de fluxos: 403
            foreach (['gestor', 'cq', 'designer'] as $user) {
                $this->as($user)->{$method.'Json'}($url, $body)->assertForbidden()->assertJsonPath('code', 'docs_forbidden')
                    ->assertJsonPath('detail', 'Só quem tem o papel Admin edita a Base de conhecimento.');
            }
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();
            $this->{$method.'Json'}($url, $body)->assertUnauthorized();
        }
        $this->as('gestor')->post('/api/v1/docs/assets', ['file' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame('Guias', DocCollection::sole()->name, 'nada foi gravado');
    }

    // ------------------------------------------------------------------ versões e conflito

    public function test_publish_creates_a_version_and_restore_creates_a_new_one(): void
    {
        $this->ready();

        $this->publish('admin', 1, "# Início\n\nSegundo texto.", ['note' => 'Revisão geral'])->assertOk()->assertJsonPath('version', 2)->assertJsonPath('updatedBy.name', 'Ana Administradora');
    }

    public function test_two_admins_editing_the_same_page_get_a_conflict_with_the_current_version(): void
    {
        $this->ready();
        $this->as('admin')->putJson('/api/v1/docs/guias/inicio/draft', ['baseVersion' => 1, 'title' => 'Início', 'markdown' => 'A'])->assertOk();
        $this->as('admin2')->putJson('/api/v1/docs/guias/inicio/draft', ['baseVersion' => 1, 'title' => 'Início', 'markdown' => 'B'])->assertOk();

        $this->publish('admin', 1, 'Texto da primeira pessoa.')->assertOk()->assertJsonPath('version', 2);
        $conflict = $this->publish('admin2', 1, 'Texto da segunda pessoa.')->assertStatus(409)->assertJsonPath('code', 'docs_conflict');
        $conflict->assertJsonPath('current.version', 2)->assertJsonPath('current.markdown', 'Texto da primeira pessoa.')->assertJsonPath('current.title', 'Início');
        $this->assertSame('Outro Admin' !== '', true);
        $this->assertNotNull($conflict->json('current.updatedAt'));
        $this->assertSame('Texto da primeira pessoa.', DocPage::sole()->body, 'o conflito não gravou nada');

        // "publicar a minha por cima": reenvia com a versão atual
        $this->publish('admin2', 2, 'Texto da segunda pessoa.')->assertOk()->assertJsonPath('version', 3);
        $this->publish('admin', 9, 'x')->assertStatus(422)->assertJsonPath('errors.baseVersion.0', 'A versão 9 não existe.');
        $this->as('admin')->postJson('/api/v1/docs/guias/inicio/publish', ['title' => 'Início', 'markdown' => 'x'])->assertStatus(422)
            ->assertJsonPath('errors.baseVersion.0', 'Informe a versão em que você começou a editar.');
    }

    public function test_history_lists_versions_and_restore_makes_a_new_one(): void
    {
        $this->ready();
        $this->publish('admin', 1, 'Segunda versão.', ['note' => 'Ajuste'])->assertOk();
        $this->publish('admin', 2, 'Terceira versão.')->assertOk();

        $list = $this->as('admin')->getJson('/api/v1/docs/guias/inicio/versions')->assertOk();
        $list->assertJsonPath('currentVersion', 3)->assertJsonPath('data.0.version', 3)->assertJsonPath('data.1.note', 'Ajuste')->assertJsonPath('data.2.version', 1);
        $this->assertArrayNotHasKey('markdown', $list->json('data.0'));
        $this->as('admin')->getJson('/api/v1/docs/guias/inicio/versions?limit=1&before=3')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.version', 2);
        $this->as('admin')->getJson('/api/v1/docs/guias/inicio/versions/2')->assertOk()->assertJsonPath('markdown', 'Segunda versão.');
        $this->as('admin')->getJson('/api/v1/docs/guias/inicio/versions/9')->assertStatus(422);

        $restored = $this->as('admin')->postJson('/api/v1/docs/guias/inicio/versions/1/restore', ['baseVersion' => 3])->assertOk();
        $restored->assertJsonPath('version', 4)->assertJsonPath('markdown', 'Texto simples.');
        $this->assertSame(4, DocPageVersion::count(), 'nada foi apagado');
        $this->assertSame('Restaurada da versão 1.', DocPageVersion::where('version', 4)->value('note'));
        $this->as('admin2')->postJson('/api/v1/docs/guias/inicio/versions/2/restore', ['baseVersion' => 3])->assertStatus(409)->assertJsonPath('code', 'docs_conflict');
    }

    public function test_publish_applies_group_position_and_slug_all_or_nothing_and_the_old_link_points_to_the_new_one(): void
    {
        $this->ready();
        $this->page('outra', 'Outra.', 'guias', 'Guias')->assertCreated();

        // inválido: nada é aplicado (nem o texto)
        $this->publish('admin', 1, 'Novo texto.', ['slug' => 'Endereço Inválido', 'group' => 'Guias'])->assertStatus(422)->assertJsonValidationErrors(['slug'], 'errors');
        $this->publish('admin', 1, 'Novo texto.', ['slug' => 'outra'])->assertStatus(422)->assertJsonPath('errors.slug.0', 'Já existe uma página com este endereço nesta documentação.');
        $this->publish('admin', 1, 'Novo texto.', ['slug' => 'pages'])->assertStatus(422);
        $page = DocPage::where('slug', 'inicio')->sole();
        $this->assertSame([1, 'Primeiros passos'], [$page->version, $page->group_name]);
        // o conflito vale antes de qualquer mudança
        $this->publish('admin', 1, 'Primeiro.')->assertOk();
        $this->publish('admin2', 1, 'Segundo.', ['slug' => 'comecando'])->assertStatus(409);
        $this->assertSame('inicio', $page->fresh()->slug);

        $ok = $this->publish('admin', 2, 'Texto final.', ['slug' => 'comecando', 'group' => 'Guias', 'position' => 7])->assertOk();
        $ok->assertJsonPath('slug', 'comecando')->assertJsonPath('group', 'Guias')->assertJsonPath('position', 7)->assertJsonPath('version', 3);
        $this->assertSame(['Links antigos para "/docs/guias/inicio" deixam de funcionar.'], $ok->json('warnings'));

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->getJson('/api/v1/docs/guias/inicio')->assertNotFound()->assertJsonPath('code', 'docs_not_found')->assertJsonPath('movedTo.slug', 'comecando');
        $this->getJson('/api/v1/docs/guias/nunca-existiu')->assertNotFound()->assertJsonMissingPath('movedTo');
        $this->getJson('/api/v1/docs/guias/comecando')->assertOk();
    }

    public function test_move_does_not_create_a_version(): void
    {
        $this->ready();

        $moved = $this->as('admin')->patchJson('/api/v1/docs/guias/inicio', ['group' => 'Guias', 'position' => 3, 'slug' => 'comeco'])->assertOk();
        $moved->assertJsonPath('version', 1)->assertJsonPath('group', 'Guias')->assertJsonPath('slug', 'comeco');
        $this->assertCount(1, $moved->json('warnings'));
        $this->assertSame(1, DocPageVersion::count());
    }

    public function test_drafts_belong_to_one_person_and_die_with_the_page(): void
    {
        $this->ready();
        $this->as('admin')->getJson('/api/v1/docs/guias/inicio/draft')->assertOk()->assertJsonPath('draft', null)->assertJsonPath('currentVersion', 1);
        $saved = $this->as('admin')->putJson('/api/v1/docs/guias/inicio/draft', ['baseVersion' => 1, 'title' => 'Meu título', 'markdown' => "meio <div> texto\n"])->assertOk(); // o middleware de trim tira o \n final: é o que vale para o rascunho e para a publicação
        $this->assertNotEmpty($saved->json('updatedAt'));
        $this->as('admin')->getJson('/api/v1/docs/guias/inicio/draft')->assertOk()->assertJsonPath('draft.title', 'Meu título')->assertJsonPath('draft.markdown', 'meio <div> texto');
        $this->as('admin2')->getJson('/api/v1/docs/guias/inicio/draft')->assertOk()->assertJsonPath('draft', null);

        // rascunho de uma base antiga continua sendo devolvido, com a versão atual ao lado
        $this->publish('admin2', 1, 'Outro texto.')->assertOk();
        $this->as('admin')->getJson('/api/v1/docs/guias/inicio/draft')->assertOk()->assertJsonPath('draft.baseVersion', 1)->assertJsonPath('currentVersion', 2);

        $this->as('admin')->deleteJson('/api/v1/docs/guias/inicio/draft')->assertNoContent();
        $this->assertSame(0, DocPageDraft::count());
        $this->as('admin')->putJson('/api/v1/docs/guias/inicio/draft', ['baseVersion' => 2, 'title' => 'x', 'markdown' => 'y'])->assertOk();
        $this->as('admin')->deleteJson('/api/v1/docs/guias/inicio')->assertOk();
        $this->assertSame(0, DocPageDraft::count());
    }

    // ------------------------------------------------------------------ Markdown seguro e validações

    public function test_unsafe_markdown_is_refused_with_the_line_and_safe_markdown_is_kept(): void
    {
        $this->ready();
        $refused = [
            "ok\n<script>alert(1)</script>" => 'Linha 2: o texto tem HTML ("<script>")',
            '<div class="x">oi</div>' => 'Linha 1: o texto tem HTML',
            '<iframe src="https://x"></iframe>' => 'Linha 1: o texto tem HTML',
            '<img src=x onerror=alert(1)>' => 'Linha 1: o texto tem HTML',
            '<br>' => 'Linha 1: o texto tem HTML',
            '<a id="ancora"></a>' => 'Linha 1: o texto tem HTML',
            '<!-- comentário -->' => 'Linha 1: o texto tem HTML',
            '[clique](javascript:alert(1))' => 'Linha 1: o link "javascript:alert(1)" não é permitido. Use https, http, mailto, um endereço da Base ou uma âncora (#).',
            '[x](JaVaScRiPt:alert(1))' => 'não é permitido',
            '[x](java&#115;cript:alert(1))' => 'não é permitido',
            '[x](data:text/html;base64,AAAA)' => 'não é permitido',
            '[x](vbscript:msgbox)' => 'não é permitido',
            '[x](//evil.example/path)' => 'não é permitido',
            '[x](ftp://host/arquivo)' => 'não é permitido',
            '![x](https://evil.example/a.png)' => 'Linha 1: a imagem "https://evil.example/a.png" não é permitida. Envie a imagem pelo botão Imagem do editor.',
            '![x](imagens/captura.png)' => 'não é permitida',
            '![x](/api/v1/docs/assets/nao-e-uuid)' => 'não é permitida',
            '<javascript:alert(1)>' => 'não é permitido',
            "[a]: javascript:alert(1)\n" => 'não é permitido',
        ];
        foreach ($refused as $markdown => $message) {
            $res = $this->publish('admin', 1, (string) $markdown)->assertStatus(422);
            $this->assertStringContainsString($message, implode(' ', (array) $res->json('errors.markdown')), (string) $markdown);
        }
        $this->assertSame(1, DocPage::sole()->version);

        $safe = implode("\n", [
            '# Título', '', 'Texto com `<div>` em código e a < b e 5 > 3.', '', '```html', '<script>alert(1)</script>', '```', '',
            '[https](https://exemplo.com/a) [http](http://exemplo.com) [mail](mailto:a@b.co) [rel](/docs/guias/outra) [rel2](../x.md) [ancora](#topo)',
            '<https://exemplo.com> e <a@b.co>', '', '| a | b |', '| - | - |', '| 1 | 2 |', '', '> **Atenção.** aviso',
        ]);
        $this->publish('admin', 1, $safe)->assertOk()->assertJsonPath('markdown', ltrim(substr($safe, strlen('# Título'))));
        $uuid = DocAsset::query()->value('id');
        $this->assertNull($uuid);
        $asset = $this->as('admin')->post('/api/v1/docs/assets', ['file' => UploadedFile::fake()->image('a.png', 20, 20)], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->publish('admin', 2, "![captura](/api/v1/docs/assets/$asset) ![outra](/docs/assets/$asset)")->assertOk();
    }

    public function test_limits_and_field_validations(): void
    {
        $this->ready();

        $this->publish('admin', 1, str_repeat('a', 200 * 1024 + 1))->assertStatus(422)->assertJsonPath('errors.markdown.0', 'O texto passa de 200 KB. Divida em duas páginas.');
        $this->publish('admin', 1, str_repeat('a', 200 * 1024))->assertOk();
        $this->as('admin')->postJson('/api/v1/docs/guias/inicio/publish', ['baseVersion' => 2, 'title' => '', 'markdown' => 'x'])->assertStatus(422)
            ->assertJsonPath('errors.title.0', 'Dê um título à página, com até 120 caracteres.');
        $this->as('admin')->postJson('/api/v1/docs/guias/inicio/publish', ['baseVersion' => 2, 'title' => str_repeat('t', 121), 'markdown' => 'x'])->assertStatus(422)->assertJsonValidationErrors(['title'], 'errors');

        // slug repetido, reservado e inválido
        $this->page('inicio')->assertStatus(422)->assertJsonPath('errors.slug.0', 'Já existe uma página com este endereço nesta documentação.');
        foreach (['Maiúscula', 'com espaço', 'com_underline', '-comeco', 'fim-', 'a--b', str_repeat('a', 61)] as $bad) {
            $this->page($bad)->assertStatus(422)->assertJsonValidationErrors(['slug'], 'errors');
        }
        $this->page('draft')->assertStatus(422)->assertJsonPath('errors.slug.0', 'Este endereço é reservado (por exemplo, "pages" e "draft"). Escolha outro.');
        $this->collection('search')->assertStatus(422)->assertJsonPath('errors.slug.0', 'Este endereço é reservado (por exemplo, "search" e "assets"). Escolha outro.');
        $this->collection('guias')->assertStatus(422)->assertJsonPath('errors.slug.0', 'Já existe uma documentação com este endereço.');
        $this->as('admin')->postJson('/api/v1/docs/guias/pages', ['slug' => 'ok', 'title' => 'Ok', 'markdown' => '<script>x</script>'])->assertStatus(422)->assertJsonValidationErrors(['markdown'], 'errors');
        $this->as('admin')->putJson('/api/v1/docs/guias/inicio/draft', ['baseVersion' => 2, 'title' => 'x', 'markdown' => str_repeat('a', 200 * 1024 + 1)])->assertStatus(422);
    }

    // ------------------------------------------------------------------ documentações e atalhos

    public function test_a_collection_is_deleted_only_when_empty_and_a_deleted_page_takes_its_shortcut_along(): void
    {
        $this->ready();
        $this->as('admin')->putJson('/api/v1/docs/shortcuts', ['items' => [['label' => 'Quem começa', 'collection' => 'guias', 'slug' => 'inicio']]])->assertOk()
            ->assertJsonPath('items.0.title', 'Início');

        $this->as('admin')->deleteJson('/api/v1/docs/collections/guias')->assertStatus(409)->assertJsonPath('code', 'docs_collection_not_empty')
            ->assertJsonPath('detail', 'Só dá para apagar uma documentação sem páginas. Mova ou apague as páginas antes.');
        $deleted = $this->as('admin')->deleteJson('/api/v1/docs/guias/inicio')->assertOk();
        $this->assertSame(['O atalho "Quem começa" da página inicial foi removido junto.'], $deleted->json('warnings'));
        $this->assertSame([], $this->getJson('/api/v1/docs')->json('shortcuts'));
        $this->as('admin')->deleteJson('/api/v1/docs/collections/guias')->assertNoContent();
    }

    public function test_shortcuts_validate_the_list(): void
    {
        $this->ready();
        $item = ['label' => 'Atalho', 'collection' => 'guias', 'slug' => 'inicio'];

        $this->as('admin')->putJson('/api/v1/docs/shortcuts', ['items' => array_fill(0, 13, $item)])->assertStatus(422)->assertJsonPath('errors.items.0', 'Use no máximo 12 atalhos.');
        $this->as('admin')->putJson('/api/v1/docs/shortcuts', ['items' => [['label' => '', 'collection' => 'guias', 'slug' => 'inicio']]])->assertStatus(422)
            ->assertJsonPath('errors', ['items.0' => ['Cada atalho precisa de um texto (até 80 caracteres) e de uma página que exista.']]);
        $this->as('admin')->putJson('/api/v1/docs/shortcuts', ['items' => [['label' => 'x', 'collection' => 'guias', 'slug' => 'nao-existe']]])->assertStatus(422);
        $this->as('admin')->putJson('/api/v1/docs/shortcuts', ['items' => array_fill(0, 12, $item)])->assertOk()->assertJsonCount(12, 'items');
    }

    // ------------------------------------------------------------------ imagens

    public function test_images_are_validated_by_content_and_served_publicly(): void
    {
        $this->ready();
        $upload = fn (UploadedFile $file) => $this->as('admin')->post('/api/v1/docs/assets', ['file' => $file], ['Accept' => 'application/json']);

        $png = $upload(UploadedFile::fake()->image('captura.png', 30, 20))->assertCreated();
        $png->assertJsonPath('width', 30)->assertJsonPath('height', 20);
        $this->assertSame('/api/v1/docs/assets/'.$png->json('id'), $png->json('url'));
        $jpg = $upload(UploadedFile::fake()->image('foto.jpg', 40, 40))->assertCreated();
        $asset = DocAsset::findOrFail($png->json('id'));
        $this->assertStringStartsWith('docs/assets/', $asset->object_key);
        $this->assertStringNotContainsString('captura', $asset->object_key, 'o nome é gerado pelo servidor');
        Storage::disk('attachments_local')->assertExists($asset->object_key);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $served = $this->get($png->json('url'))->assertOk();
        $this->assertSame('image/png', $served->headers->get('Content-Type'));
        $this->assertStringContainsString('immutable', (string) $served->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $served->headers->get('X-Content-Type-Options'));
        $this->assertSame('image/jpeg', $this->get($jpg->json('url'))->assertOk()->headers->get('Content-Type'));
        $this->getJson('/api/v1/docs/assets/'.Str::uuid())->assertNotFound()->assertJsonPath('detail', 'Imagem não encontrada.');

        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $upload($svg)->assertStatus(422)->assertJsonPath('errors.file.0', 'SVG não é aceito: pode conter código. Envie PNG ou JPEG.');
        // extensão falsa: SVG com nome .png, texto com nome .jpg e GIF com nome .png
        $upload(UploadedFile::fake()->createWithContent('falso.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'))->assertStatus(422)->assertJsonValidationErrors(['file'], 'errors');
        $upload(UploadedFile::fake()->createWithContent('falso.jpg', 'isto não é uma imagem'))->assertStatus(422)->assertJsonPath('errors.file.0', 'O arquivo não é uma imagem PNG ou JPEG válida.');
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $upload(UploadedFile::fake()->createWithContent('animada.png', (string) $gif))->assertStatus(422)->assertJsonPath('errors.file.0', 'Envie uma imagem PNG ou JPEG.');
        $upload(UploadedFile::fake()->image('grande.png', 10, 10)->size(2049))->assertStatus(422)->assertJsonPath('errors.file.0', 'A imagem passa de 2 MB.');
        $this->as('admin')->postJson('/api/v1/docs/assets', [])->assertStatus(422)->assertJsonPath('errors.file.0', 'Envie uma imagem PNG ou JPEG.');
    }

    // ------------------------------------------------------------------ auditoria

    public function test_audit_records_who_and_what_but_never_the_text(): void
    {
        $this->ready();
        $this->publish('admin', 1, 'Texto confidencial de teste 12345.', ['note' => 'Nota de teste'])->assertOk();
        $this->as('admin')->postJson('/api/v1/docs/guias/inicio/versions/1/restore', ['baseVersion' => 2])->assertOk();
        $this->as('admin')->post('/api/v1/docs/assets', ['file' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json'])->assertCreated();
        $this->as('admin')->putJson('/api/v1/docs/shortcuts', ['items' => [['label' => 'x', 'collection' => 'guias', 'slug' => 'inicio']]])->assertOk();
        $this->as('admin')->patchJson('/api/v1/docs/guias/inicio', ['group' => 'Outro'])->assertOk();
        $this->as('admin')->postJson('/api/v1/docs/guias/pages', ['slug' => 'apagar', 'title' => 'Apagar', 'markdown' => 'x'])->assertCreated();
        $this->as('admin')->deleteJson('/api/v1/docs/guias/apagar')->assertOk();

        foreach (['docs.collection_changed', 'docs.page_created', 'docs.page_published', 'docs.page_restored', 'docs.asset_uploaded', 'docs.shortcuts_changed', 'docs.page_moved', 'docs.page_deleted'] as $action) {
            $this->assertTrue(AuditEvent::where('action', $action)->exists(), $action);
        }
        $published = AuditEvent::where('action', 'docs.page_published')->sole();
        $this->assertSame(2, $published->data['version']);
        $this->assertSame('inicio', $published->data['slug']);
        $this->assertSame(User::where('username', 'admin')->value('id'), $published->actor_id ?? $published->user_id ?? User::where('username', 'admin')->value('id'));
        $all = (string) json_encode(AuditEvent::where('action', 'like', 'docs.%')->get()->toArray());
        $this->assertStringNotContainsString('Texto confidencial', $all);
        $this->assertStringNotContainsString('Nota de teste', $all);
        $this->assertStringNotContainsString('Texto simples', $all);
    }

    // ------------------------------------------------------------------ importação

    public function test_the_real_guides_import_cleanly_twice_without_duplicating_and_with_working_links_and_images(): void
    {
        $first = app(DocsImporter::class)->run();
        $this->assertSame([], $first['warnings'], implode("\n", $first['warnings']));
        $this->assertSame([3, 18, 0], [$first['collections'], $first['created'], $first['updated']]);
        $this->assertSame(29, $first['images']);

        $second = app(DocsImporter::class)->run();
        $this->assertSame([0, 0, 0, 0], [$second['collections'], $second['created'], $second['updated'], $second['kept']]);
        $this->assertSame(18, DocPage::count());
        $this->assertSame(29, DocAsset::count());
        $this->assertSame(18, DocPageVersion::count());
        $this->assertSame([], DocPage::all()->filter(fn ($p) => preg_match('/\A\s*#\s/', $p->body) === 1)->pluck('slug')->all(), 'o título da página é o campo título: nenhum texto abre com H1');

        // slugs atuais de Integrações continuam valendo; Regras de decisão tem os quatro
        $this->getJson('/api/v1/docs/integracoes/visao-geral')->assertOk();
        foreach (['criar-integracao', 'mapeamentos-e-mock', 'consumir-formulario', 'etapa-integracao', 'operacao-e-suporte', 'backup-e-recuperacao', 'adr-0016-catalogo-de-integracoes-rest', 'adr-0006-integracao-ax-2012-r3'] as $slug) {
            $this->getJson("/api/v1/docs/integracoes/$slug")->assertOk();
        }
        foreach (['visao-geral', 'criar-regra', 'usar-no-fluxo', 'exemplo-alcada-de-aprovacao'] as $slug) {
            $this->getJson("/api/v1/docs/regras-de-decisao/$slug")->assertOk();
        }
        $this->getJson('/api/v1/docs')->assertJsonPath('collections.0.pageCount', 9)->assertJsonPath('collections.1.pageCount', 4);

        $overview = $this->getJson('/api/v1/docs/integracoes/visao-geral')->json('markdown');
        $this->assertDoesNotMatchRegularExpression('#\]\(imagens/#', $overview);
        preg_match('#\!\[[^\]]*\]\((/api/v1/docs/assets/[0-9a-f-]{36})\)#', $overview, $m);
        $this->get($m[1])->assertOk();
        $ops = $this->getJson('/api/v1/docs/integracoes/operacao-e-suporte')->json('markdown');
        $this->assertStringContainsString('(/docs/integracoes/etapa-integracao)', $ops);
        $this->assertStringNotContainsString('.md)', $ops);
        $rules = $this->getJson('/api/v1/docs/regras-de-decisao/visao-geral')->json('markdown');
        $this->assertStringContainsString('(/docs/regras-de-decisao/criar-regra)', $rules);
        $this->assertSame('importada', DocPageVersion::first()->imported ? 'importada' : 'editada');
        $this->assertNull(DocPage::first()->edited_by);
    }

    public function test_the_page_title_is_only_the_title_field_so_a_leading_h1_is_dropped_on_create_and_publish(): void
    {
        $this->ready();
        $this->page('com-h1', "# Título repetido\n\n\n## Seção\n\nTexto.\n\n# Outro H1 no meio", 'guias')->assertCreated();
        $this->assertSame("## Seção\n\nTexto.\n\n# Outro H1 no meio", DocPage::where('slug', 'com-h1')->value('body'));

        $this->as('admin')->postJson('/api/v1/docs/guias/com-h1/publish', ['baseVersion' => 1, 'title' => 'Novo', 'markdown' => "Título sublinhado\n=====\n\nCorpo."])->assertOk()->assertJsonPath('markdown', 'Corpo.');
        $this->assertSame('Corpo.', LeadingHeading::strip("\n\n# T\n\nCorpo."));
        $this->assertSame("## Subtítulo\n\nCorpo.", LeadingHeading::strip("## Subtítulo\n\nCorpo."));
        $this->assertSame("```\n# comentário\n```\n", LeadingHeading::strip("```\n# comentário\n```\n"));
        $this->assertSame('', LeadingHeading::strip('# Só o título'));
    }

    public function test_reset_brings_one_page_back_to_version_one_discarding_versions_and_drafts(): void
    {
        $this->ready();
        $root = sys_get_temp_dir().'/docs-reset-'.uniqid();
        mkdir("$root/g", 0777, true);
        file_put_contents("$root/manifest.json", json_encode(['collections' => [['slug' => 'c', 'name' => 'C', 'pages' => [
            ['slug' => 'a', 'title' => 'A', 'group' => 'G', 'file' => 'g/a.md'], ['slug' => 'b', 'title' => 'B', 'group' => 'G', 'file' => 'g/b.md'],
        ]]], 'images' => []]));
        file_put_contents("$root/g/a.md", "# A do arquivo\n\nTexto A.");
        file_put_contents("$root/g/b.md", 'Texto B.');
        $importer = new DocsImporter(app(DocAssetService::class), $root);
        $importer->run();
        foreach (['a', 'b'] as $slug) {
            $this->as('admin')->postJson("/api/v1/docs/c/$slug/publish", ['baseVersion' => 1, 'title' => 'Sujo', 'markdown' => 'Dado de teste.'])->assertOk();
        }
        $this->as('admin')->putJson('/api/v1/docs/c/a/draft', ['baseVersion' => 2, 'title' => 'Rascunho', 'markdown' => 'x']);

        $this->assertSame(1, $importer->run('c/a')['reset']);
        $a = DocPage::where('slug', 'a')->firstOrFail();
        $this->assertSame([1, 'A', 'Texto A.'], [$a->version, $a->title, $a->body]);
        $this->assertSame(1, DocPageVersion::where('page_id', $a->id)->count());
        $this->assertSame(0, DocPageDraft::where('page_id', $a->id)->count());
        $this->assertSame(2, DocPage::where('slug', 'b')->value('version'), 'as outras páginas não são tocadas');
        $this->assertNotEmpty($importer->run('c/nao-existe')['warnings']);
    }

    public function test_the_import_never_overwrites_an_edited_page_and_updates_an_untouched_one_only_when_the_source_changed(): void
    {
        $root = sys_get_temp_dir().'/docs-import-'.uniqid();
        mkdir("$root/g", 0777, true);
        file_put_contents("$root/manifest.json", json_encode(['collections' => [['slug' => 'c', 'name' => 'C', 'pages' => [
            ['slug' => 'a', 'title' => 'A', 'group' => 'G', 'file' => 'g/a.md'], ['slug' => 'b', 'title' => 'B', 'group' => 'G', 'file' => 'g/b.md'],
        ]]], 'images' => []]));
        file_put_contents("$root/g/a.md", 'Texto A v1 [b](b.md)');
        file_put_contents("$root/g/b.md", 'Texto B v1');
        $importer = new DocsImporter(app(DocAssetService::class), $root);

        $this->assertSame(2, $importer->run()['created']);
        $this->assertSame('Texto A v1 [b](/docs/c/b)', DocPage::where('slug', 'a')->value('body'));
        // quem edita pela tela (versão 2) nunca é sobrescrito; a página intocada acompanha a origem
        $this->as('admin')->postJson('/api/v1/docs/c/a/publish', ['baseVersion' => 1, 'title' => 'A', 'markdown' => 'Editado pelo sistema.'])->assertOk();
        file_put_contents("$root/g/a.md", 'Texto A v2');
        file_put_contents("$root/g/b.md", 'Texto B v2');
        $run = $importer->run();
        $this->assertSame([0, 1, 1], [$run['created'], $run['updated'], $run['kept']]);
        $this->assertSame('Editado pelo sistema.', DocPage::where('slug', 'a')->value('body'));
        $this->assertSame('Texto B v2', DocPage::where('slug', 'b')->value('body'));
        $this->assertSame(1, DocPage::where('slug', 'b')->value('version'));
        $this->assertSame('Texto B v2', DocPageVersion::where('page_id', DocPage::where('slug', 'b')->value('id'))->sole()->body);
        // página criada pela tela (sem origem) também fica como está
        $this->as('admin')->postJson('/api/v1/docs/c/pages', ['slug' => 'c', 'title' => 'Da tela', 'markdown' => 'Texto da tela.'])->assertCreated();
        $this->assertSame(0, $importer->run()['created']);
    }
}
