<?php

namespace Tests\Feature;

use App\Ai\AiContextBuilder;
use App\Ai\AiProposalApplier;
use App\Ai\AiProposalRejected;
use App\Ai\AiProposalValidator;
use App\Ai\AiTools;
use App\Flow\StageService;
use App\Models\BpmGroup;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Support\ApiProblem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Agente de IA × grupos arquivados (08): arquivado sai das escolhas novas; leitura histórica continua. */
class AiArchivedGroupsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $res = $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Solicitação de compra', 'category' => 'Compras'])->assertCreated();
        $this->takeEdit($res->json('flow.key'), 1);
    }

    private function version(): ProcessDefinitionVersion
    {
        return ProcessCatalog::where('key', 'solicitacao_de_compra')->firstOrFail()->versions()->where('version', 1)->firstOrFail();
    }

    private function firstTaskKey(): string
    {
        return ProcessStageVersion::where('definition_version_id', $this->version()->id)
            ->where('stage_type', 'user_task')->orderBy('position')->firstOrFail()->stage_key;
    }

    private function group(string $key, string $name, bool $archived = false): BpmGroup
    {
        $group = BpmGroup::create(['key' => $key, 'name' => $name]);
        if ($archived) {
            $group->update(['archived_at' => now(), 'archived_by' => $this->dev('admin')->id, 'archived_name' => $name]);
        }

        return $group;
    }

    public function test_context_excludes_archived_groups_and_lists_them_separately(): void
    {
        $this->group('ATIVO1', 'Ativo Um');
        $this->group('ARQ1', 'Arquivado Um', true);

        $context = app(AiContextBuilder::class)->build($this->version());

        $keys = array_column($context['groups'], 'key');
        $this->assertContains('ATIVO1', $keys);
        $this->assertNotContains('ARQ1', $keys, 'grupo arquivado não é oferecido ao modelo');
        $this->assertSame([['key' => 'ARQ1', 'name' => 'Arquivado Um']], array_values(array_filter(
            $context['archivedGroups'] ?? [],
            fn ($g) => ($g['key'] ?? null) === 'ARQ1',
        )), 'archivedGroups espelha a forma do /meta: chave + nome do arquivamento');
    }

    public function test_list_groups_tool_excludes_archived(): void
    {
        $this->group('ATIVO2', 'Ativo Dois');
        $this->group('ARQ2', 'Arquivado Dois', true);
        $context = app(AiContextBuilder::class)->build($this->version());

        $result = app(AiTools::class)->execute('list_groups', ['query' => ''], $context);
        $this->assertTrue($result['ok']);
        $keys = array_column($result['data']['groups'], 'key');
        $this->assertContains('ATIVO2', $keys);
        $this->assertNotContains('ARQ2', $keys);
    }

    /** @return array<string,mixed> */
    private function validatorContext(): array
    {
        $context = app(AiContextBuilder::class)->build($this->version());
        $context['archivedGroups'] = [['key' => 'ARQ9', 'name' => 'Arquivado Nove']];

        return $context;
    }

    public function test_assignee_to_archived_group_is_rejected_with_the_archived_reason(): void
    {
        $task = $this->firstTaskKey();
        $message = null;
        try {
            (new AiProposalValidator)->validate([
                ['op' => 'set_assignee', 'stage' => $task, 'mode' => 'group', 'group' => 'ARQ9'],
            ], $this->validatorContext());
        } catch (AiProposalRejected $e) {
            $message = $e->getMessage();
        }
        $this->assertNotNull($message);
        $this->assertStringContainsString('arquivado', $message);
        $this->assertStringContainsString('Arquivado Nove', $message);

        $message = null;
        try {
            (new AiProposalValidator)->validate([
                ['op' => 'set_assignee', 'stage' => $task, 'mode' => 'requester', 'fallbackGroup' => 'ARQ9'],
            ], $this->validatorContext());
        } catch (AiProposalRejected $e) {
            $message = $e->getMessage();
        }
        $this->assertNotNull($message);
        $this->assertStringContainsString('arquivado', $message);
    }

    public function test_historical_stage_with_archived_lane_stays_readable(): void
    {
        $archived = $this->group('ARQ3', 'Arquivado Três', true);
        $stage = ProcessStageVersion::where('definition_version_id', $this->version()->id)
            ->where('stage_key', $this->firstTaskKey())->firstOrFail();
        app(StageService::class)->update($stage, ['lane' => $archived->key], $this->dev('designer'));

        $context = app(AiContextBuilder::class)->build($this->version());
        $found = collect($context['stages'])->firstWhere('key', $stage->stage_key);
        $this->assertSame('ARQ3', $found['group'], 'a etapa histórica continua legível com a raia arquivada');

        // e o agente pode mexer nela (renomear), sem revalidar o grupo existente
        $items = (new AiProposalValidator)->validate([
            ['op' => 'rename_stage', 'stage' => $stage->stage_key, 'name' => 'Nova etapa'],
        ], $context);
        $this->assertSame('changed', $items[0]['change']);
    }

    public function test_applying_after_archiving_refuses_the_new_assignment(): void
    {
        $active = $this->group('ATIVO4', 'Ativo Quatro');
        $taskKey = $this->firstTaskKey();

        // proposta montada com o grupo ativo: valida
        $context = app(AiContextBuilder::class)->build($this->version());
        $items = (new AiProposalValidator)->validate([
            ['op' => 'set_assignee', 'stage' => $taskKey, 'mode' => 'group', 'group' => 'ATIVO4'],
        ], $context);
        $op = $items[0]['op'];

        // o grupo é arquivado antes de aplicar
        $active->update(['archived_at' => now(), 'archived_by' => $this->dev('admin')->id, 'archived_name' => 'Ativo Quatro']);

        try {
            app(AiProposalApplier::class)->apply($this->version(), $this->dev('designer'), [$op]);
            $this->fail('a aplicação devia recusar o grupo arquivado no meio do caminho');
        } catch (ApiProblem $e) {
            $flat = $e->getMessage().' '.implode(' ', array_merge([], ...array_values(array_map('array_values', $e->errors))));
            $this->assertStringContainsString('arquivado depois', $flat);
        }
        $stage = ProcessStageVersion::where('definition_version_id', $this->version()->id)->where('stage_key', $taskKey)->firstOrFail();
        $this->assertNotSame('ATIVO4', $stage->lane, 'nada foi atribuído');
    }
}
