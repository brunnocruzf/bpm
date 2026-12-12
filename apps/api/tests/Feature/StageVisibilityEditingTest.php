<?php

namespace Tests\Feature;

use App\Flow\FlowBlueprint as B;
use App\Forms\FormioBuilder as F;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessStageVersion as S;
use App\Packages\Bpmpkg\GroupRefs;
use App\Packages\Bpmpkg\PackageExporter;
use App\Packages\Bpmpkg\PackageFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** Visibilidade da etapa (ADR-0029): edição, validação de publicação, histórico, pacote e busca de pessoas do editor. */
class StageVisibilityEditingTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'vis_flow';

    private const BASE = '/api/v1/definitions/vis_flow/versions/1';

    private function spec(?array $visibility, array $extra = []): array
    {
        $approval = ['key' => 'aprovar', 'name' => 'Aprovar', 'type' => S::USER_TASK, 'lane' => 'GEF', 'form' => ['components' => [F::textarea('parecer', 'Parecer')]]];
        if ($visibility !== null) {
            $approval['config'] = ['visibility' => $visibility];
        }

        return array_replace_recursive([
            'key' => self::KEY, 'name' => 'Visibilidade', 'category' => 'Teste', 'prefix' => 'VIS',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => S::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => S::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [F::text('item', 'Item')]]],
                $approval,
                ['key' => 'fim', 'name' => 'Fim', 'type' => S::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'aprovar'], ['aprovar', 'fim']],
        ], $extra);
    }

    private function problems(array $spec): string
    {
        try {
            B::create($spec, $this->dev('designer'));

            return '';
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    private function draft(?array $visibility = null): void
    {
        $this->seedIdentity();
        B::create($this->spec($visibility), $this->dev('designer'));
        $this->takeEdit(self::KEY, 1);
    }

    private function config(string $stageKey = 'aprovar'): array
    {
        $version = ProcessCatalog::where('key', self::KEY)->firstOrFail()->versions()->where('version', 1)->firstOrFail();

        return (array) S::where('definition_version_id', $version->id)->where('stage_key', $stageKey)->firstOrFail()->config;
    }

    private function latestSummary(): string
    {
        return (string) DefinitionVersionEvent::orderByDesc('seq')->firstOrFail()->summary;
    }

    public function test_the_editor_saves_a_normalized_rule_and_an_empty_config_goes_back_to_everyone(): void
    {
        $this->draft();
        $this->assertArrayNotHasKey('visibility', $this->config(), 'sem a chave a etapa é visível para todos');
        $cq = $this->dev('cq')->id;

        $this->as('designer')->patchJson(self::BASE.'/stages/aprovar', ['config' => ['visibility' => [
            'show' => true, 'by' => 'people', 'users' => [strtoupper($cq)], 'groups' => ['CQ'], 'conditions' => [['component' => 'x', 'operator' => 'isEmpty']],
        ]]])->assertOk();

        $this->assertSame(['show' => true, 'by' => 'people', 'users' => [$cq], 'groups' => ['CQ']], $this->config()['visibility']);
        $this->assertStringContainsString('Restringiu a visibilidade da etapa', $this->latestSummary());
        $this->assertStringContainsString('1 usuário e 1 grupo', $this->latestSummary());

        $this->as('designer')->patchJson(self::BASE.'/stages/aprovar', ['config' => []])->assertOk();

        $this->assertArrayNotHasKey('visibility', $this->config());
        $this->assertStringContainsString('para todos', $this->latestSummary());
    }

    public function test_the_history_text_tells_hide_and_field_rules_apart(): void
    {
        $this->draft();

        $this->as('designer')->patchJson(self::BASE.'/stages/aprovar', ['config' => ['visibility' => ['show' => false, 'by' => 'people', 'groups' => ['CQ', 'SUP']]]])->assertOk();
        $this->assertStringContainsString('Ocultou a etapa', $this->latestSummary());
        $this->assertStringContainsString('de 2 grupos', $this->latestSummary());

        $this->as('designer')->patchJson(self::BASE.'/stages/aprovar', ['config' => ['visibility' => [
            'show' => true, 'by' => 'field', 'conditions' => [['component' => 'item', 'operator' => 'isEqual', 'value' => 'a']],
        ]]])->assertOk();
        $this->assertStringContainsString('só quando 1 condição do formulário', $this->latestSummary());
    }

    public function test_a_malformed_rule_is_refused_with_422_in_config_visibility(): void
    {
        $this->draft();
        $bad = [
            ['by' => 'people', 'users' => ['nao-e-uuid']],
            ['by' => 'people', 'groups' => ['minusculo']],
            ['by' => 'field', 'conditions' => array_fill(0, 11, ['component' => 'item', 'operator' => 'isEmpty'])],
            ['by' => 'field', 'conditions' => [['component' => 'item', 'operator' => 'inventado']]],
            ['by' => 'tudo'],
            'texto',
        ];
        foreach ($bad as $visibility) {
            $this->as('designer')->patchJson(self::BASE.'/stages/aprovar', ['config' => ['visibility' => $visibility]])
                ->assertStatus(422)->assertJsonValidationErrors(['config.visibility'], 'errors');
        }
        $this->assertArrayNotHasKey('visibility', $this->config());
    }

    public function test_an_incomplete_rule_is_kept_in_the_draft_and_the_option_is_ignored_where_it_does_not_apply(): void
    {
        $this->draft();

        $this->as('designer')->patchJson(self::BASE.'/stages/aprovar', ['config' => ['visibility' => ['by' => 'people']]])->assertOk();
        $this->assertSame(['show' => true, 'by' => 'people', 'users' => [], 'groups' => []], $this->config()['visibility']);

        $this->as('designer')->patchJson(self::BASE.'/stages/fim', ['config' => ['result' => 'concluido', 'visibility' => ['by' => 'people', 'groups' => ['CQ']]]])->assertOk();
        $this->assertArrayNotHasKey('visibility', $this->config('fim'), 'fim não tem visibilidade');
    }

    public function test_publish_validation_demands_targets_that_exist(): void
    {
        $this->seedIdentity();
        $this->assertStringContainsString('escolha ao menos um usuário ou grupo', $this->problems($this->spec(['by' => 'people'])));
        $this->assertStringContainsString('o grupo "NAO_EXISTE" da visibilidade não existe', $this->problems($this->spec(['by' => 'people', 'groups' => ['NAO_EXISTE']], ['key' => 'vis_a'])));
        $this->assertStringContainsString('um usuário da visibilidade não existe mais', $this->problems($this->spec(['by' => 'people', 'users' => ['99999999-9999-4999-8999-999999999999']], ['key' => 'vis_b'])));
        $this->assertStringContainsString('informe ao menos uma condição de visibilidade', $this->problems($this->spec(['by' => 'field'], ['key' => 'vis_c'])));
        $this->assertSame('', $this->problems($this->spec(['by' => 'people', 'groups' => ['SUP'], 'users' => [$this->dev('cq')->id]], ['key' => 'vis_ok'])));
    }

    public function test_the_condition_field_must_exist_in_the_flow(): void
    {
        $this->seedIdentity();
        $missing = ['show' => false, 'by' => 'field', 'conditions' => [['component' => 'inexistente', 'operator' => 'isEqual', 'value' => 'x']]];
        $this->assertStringContainsString('o campo "inexistente" da visibilidade não existe em nenhum formulário', $this->problems($this->spec($missing)));

        $earlier = ['show' => true, 'by' => 'field', 'conditions' => [['component' => 'item', 'operator' => 'isNotEmpty']]];
        $this->assertSame('', $this->problems($this->spec($earlier, ['key' => 'vis_field_ok'])), 'campo de etapa anterior é válido');
    }

    public function test_the_opening_stage_cannot_be_restricted(): void
    {
        $this->seedIdentity();
        $spec = $this->spec(null);
        $spec['stages'][1]['config'] = ['visibility' => ['by' => 'people', 'groups' => ['SUP']]];

        $this->assertStringContainsString('a etapa de abertura é preenchida por quem abre a solicitação e não pode ter visibilidade restrita', $this->problems($spec));
    }

    public function test_the_package_keeps_groups_and_conditions_but_drops_user_ids(): void
    {
        $this->seedIdentity();
        $catalog = B::create($this->spec(['show' => true, 'by' => 'people', 'users' => [$this->dev('cq')->id], 'groups' => ['SUP']]), $this->dev('designer'));
        $bytes = app(PackageExporter::class)->export($catalog->latestVersion(), $this->dev('designer'))['bytes'];

        $path = tempnam(sys_get_temp_dir(), 'vis');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $zip->open($path);
        $flow = json_decode((string) $zip->getFromName(PackageFormat::FLOW), true);
        $zip->close();
        @unlink($path);

        $stage = collect($flow['stages'])->firstWhere('key', 'aprovar');
        $this->assertSame(['show' => true, 'by' => 'people', 'users' => [], 'groups' => ['SUP']], $stage['config']['visibility']);
    }

    public function test_group_remap_follows_the_visibility_groups(): void
    {
        $config = ['visibility' => ['by' => 'people', 'groups' => ['A_ORIGEM', 'B_ORIGEM']]];

        $this->assertEqualsCanonicalizing(['A_ORIGEM', 'B_ORIGEM'], GroupRefs::collect(null, $config));
        [, $remapped] = GroupRefs::remap(null, $config, ['A_ORIGEM' => 'A_DESTINO']);
        $this->assertSame(['A_DESTINO', 'B_ORIGEM'], $remapped['visibility']['groups']);
    }

    public function test_the_editor_searches_people_and_groups_without_admin_permission(): void
    {
        $this->seedIdentity();
        $cq = $this->dev('cq');

        $res = $this->as('designer')->getJson('/api/v1/directory/people?q='.rawurlencode(mb_substr($cq->name, 0, 3)))->assertOk();
        $this->assertContains($cq->id, collect($res->json('data'))->pluck('id')->all());
        $this->assertSame(['type', 'id', 'name', 'area', 'active'], array_keys($res->json('data.0')));

        $resolved = $this->as('designer')->getJson('/api/v1/directory/people?ids='.$cq->id.',CQ')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['user', 'group'], array_column($resolved, 'type'));

        $this->as('designer')->getJson('/api/v1/directory/people?q='.str_repeat('a', 81))->assertStatus(422);
        $this->as('cq')->getJson('/api/v1/directory/people')->assertForbidden();
    }
}
