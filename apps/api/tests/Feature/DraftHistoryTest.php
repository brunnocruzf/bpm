<?php

namespace Tests\Feature;

use App\Flow\History\DraftHistory;
use App\Flow\History\DraftSnapshot;
use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\DefinitionVersionEvent;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Histórico do rascunho, desfazer, refazer e voltar a um ponto (ADR-0024, fase B). */
class DraftHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'solicitacao_de_compra';

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

    private const ADMIN = 'aba-admin-00001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $res = $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Solicitação de compra', 'category' => 'Compras'])->assertCreated();
        $this->takeEdit($res->json('flow.key'), 1);
    }

    /**
     * O lock da versão vem antes do retrato "antes": duas capture() sobre a mesma versão não intercalam o par
     * antes/depois. O SQLite do teste ignora FOR UPDATE, então aqui se prova a ordem das consultas; a exclusão
     * real entre processos só se exercita com PostgreSQL/MySQL.
     */
    public function test_capture_locks_the_version_before_taking_the_before_snapshot(): void
    {
        $version = $this->version();
        $user = $this->dev('designer');

        DB::flushQueryLog();
        DB::enableQueryLog();
        app(DraftHistory::class)->capture($version, $user, 'etapas', 'noop', fn () => null);
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        $first = $queries->first();
        $this->assertNotNull($first);
        $this->assertStringContainsString('"process_definition_version"', $first['query']);
        $this->assertSame([$version->id], $first['bindings']);
    }

    private function version(): ProcessDefinitionVersion
    {
        return ProcessCatalog::where('key', self::KEY)->firstOrFail()->versions()->where('version', 1)->firstOrFail();
    }

    private function snap(): array
    {
        return DraftSnapshot::take($this->version());
    }

    private function admin(): static
    {
        return $this->as('admin')->withHeader('X-Edit-Session', self::ADMIN);
    }

    private function latest(): DefinitionVersionEvent
    {
        return DefinitionVersionEvent::where('definition_version_id', $this->version()->id)->orderByDesc('seq')->firstOrFail();
    }

    private function save(array $components, string $user = 'designer')
    {
        return ($user === 'designer' ? $this->as('designer') : $this->admin())->putJson(self::BASE.'/forms/f_etapa_1', ['schema' => ['components' => $components]]);
    }

    public function test_every_mutation_records_an_event_with_a_portuguese_summary(): void
    {
        config(['bpm.drafts.form_merge_minutes' => 0]); // um evento por salvamento, para ver cada resumo
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Recebimento'])->assertOk();
        $this->assertSame('stage', $this->latest()->area);
        $this->assertSame('Renomeou a etapa 1-Etapa 1 para "Recebimento".', $this->latest()->summary);

        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['lane' => 'SUP'])->assertOk();
        $this->assertStringStartsWith('Mudou o grupo responsável da etapa 1-Recebimento de "sem grupo" para "', $this->latest()->summary);

        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['config' => ['slaDays' => 1]])->assertOk();
        $this->assertSame('Mudou o prazo da etapa 1-Recebimento de sem prazo para 1 dia.', $this->latest()->summary);
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['config' => ['slaDays' => 3]])->assertOk();
        $this->assertSame('Mudou o prazo da etapa 1-Recebimento de 1 dia para 3 dias.', $this->latest()->summary);

        $this->save([F::text('nf', 'Nota fiscal'), F::text('item', 'Item')])->assertOk();
        $this->assertSame('form', $this->latest()->area);
        $this->assertSame('Adicionou 2 campos ao formulário da etapa 1-Recebimento.', $this->latest()->summary);

        $this->save([F::text('nf', 'NF'), F::text('item', 'Item')])->assertOk();
        $this->assertSame('Alterou o rótulo do campo NF de "Nota fiscal" para "NF" no formulário da etapa 1-Recebimento.', $this->latest()->summary);

        $this->as('designer')->postJson(self::BASE.'/stages', ['type' => 'user_task', 'after' => 'etapa_1', 'name' => 'Análise'])->assertCreated();
        $this->assertSame('Adicionou a etapa 2-Análise.', $this->latest()->summary);

        $this->as('designer')->putJson(self::BASE.'/stages/etapa_1/transitions', ['transitions' => [['target' => 'fim']]])->assertOk();
        $this->assertSame('stage', $this->latest()->area);
        $this->assertStringStartsWith('Mudou o que acontece depois da etapa 1-Recebimento', $this->latest()->summary);

        $this->as('designer')->putJson(self::BASE.'/stages-order', ['keys' => ['inicio', 'etapa_2', 'etapa_1', 'fim']])->assertOk();
        $this->assertStringStartsWith('Reorganizou a ordem das etapas: moveu ', $this->latest()->summary);

        $this->as('designer')->deleteJson(self::BASE.'/stages/etapa_2')->assertOk();
        $this->assertSame('Excluiu a etapa 1-Análise e o formulário ligado a ela (0 campos).', $this->latest()->summary);

        $xml = $this->as('designer')->get(self::BASE.'/bpmn')->getContent();
        $this->as('designer')->postJson(self::BASE.'/bpmn/import', ['xml' => $xml])->assertOk();
        $count = DefinitionVersionEvent::count();
        $this->as('designer')->postJson(self::BASE.'/bpmn/import', ['xml' => $xml])->assertOk();
        $this->assertSame($count, DefinitionVersionEvent::count(), 'sem mudança, sem evento');

        $this->assertTrue(DefinitionVersionEvent::where('kind', 'draft_created')->exists());
        $this->assertTrue(DefinitionVersionEvent::where('kind', 'edit_acquired')->exists());
    }

    public function test_undo_and_redo_round_trip_for_each_kind_of_change(): void
    {
        $steps = [
            fn () => $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Recebimento', 'lane' => 'SUP', 'description' => 'Conferir']),
            fn () => $this->save([F::text('nf', 'Nota fiscal'), F::yesNo('ok', 'OK?')]),
            fn () => $this->as('designer')->postJson(self::BASE.'/stages', ['type' => 'exclusive_gateway', 'after' => 'etapa_1']),
            fn () => $this->as('designer')->postJson(self::BASE.'/stages', ['type' => 'user_task', 'after' => 'etapa_1', 'name' => 'Segunda']),
            fn () => $this->as('designer')->putJson(self::BASE.'/stages-order', ['keys' => ['inicio', 'etapa_2', 'etapa_1', 'fim']]),
            fn () => $this->as('designer')->putJson(self::BASE.'/stages/etapa_1/transitions', ['transitions' => [['target' => 'fim']]]),
            fn () => $this->as('designer')->deleteJson(self::BASE.'/stages/etapa_2'),
        ];
        foreach ($steps as $i => $step) {
            $before = $this->snap();
            $step()->assertSuccessful();
            $event = $this->latest();
            $after = $this->snap();
            $this->assertNotSame($before, $after, "passo $i mudou algo");

            $undo = $this->as('designer')->postJson(self::BASE.'/history/'.$event->id.'/undo')->assertOk();
            $this->assertSame($before, $this->snap(), "passo $i: desfazer devolve o estado anterior");
            $undo->assertJsonPath('event.area', 'history')->assertJsonPath('event.kind', 'undo');
            $this->assertStringStartsWith('Desfez a alteração: ', $undo->json('event.summary'));
            $this->assertTrue((bool) $this->as('designer')->getJson(self::BASE.'/history/'.$event->id)->json('event.undone'));

            $redo = $this->as('designer')->postJson(self::BASE.'/history/'.$undo->json('event.id').'/undo')->assertOk();
            $this->assertSame($after, $this->snap(), "passo $i: refazer devolve o estado depois");
            $redo->assertJsonPath('event.kind', 'redo');
            $this->assertFalse((bool) $this->as('designer')->getJson(self::BASE.'/history/'.$event->id)->json('event.undone'));
        }
    }

    public function test_diagram_import_is_undone_as_one_change(): void
    {
        $this->as('designer')->postJson(self::BASE.'/stages', ['type' => 'user_task', 'after' => 'etapa_1', 'name' => 'Segunda'])->assertCreated();
        $xml = $this->as('designer')->get(self::BASE.'/bpmn')->getContent();
        $this->as('designer')->deleteJson(self::BASE.'/stages/etapa_2')->assertOk();
        $before = $this->snap();

        $this->as('designer')->postJson(self::BASE.'/bpmn/import', ['xml' => $xml])->assertOk();
        $this->assertSame('diagram', $this->latest()->area);
        $this->assertStringStartsWith('Reorganizou o diagrama', $this->latest()->summary);
        $this->assertNotSame($before, $this->snap());

        $this->as('designer')->postJson(self::BASE.'/history/'.$this->latest()->id.'/undo')->assertOk();
        $this->assertSame($before, $this->snap());
    }

    public function test_autosaves_of_the_same_form_merge_into_one_entry_and_same_body_changes_nothing(): void
    {
        $formEvents = fn () => DefinitionVersionEvent::where('kind', 'form_saved')->count();
        $start = $this->snap();

        $this->save([F::text('nf', 'Nota fiscal')])->assertOk();
        // mesmo corpo de novo: nada muda
        $lock = $this->version()->lock_version;
        $this->save([F::text('nf', 'Nota fiscal')])->assertOk()->assertJsonPath('lockVersion', $lock);
        $this->assertSame($lock, $this->version()->lock_version);
        $this->assertSame(1, $formEvents());
        $this->travel(4)->minutes();
        $this->save([F::text('nf', 'NF')])->assertOk();
        $this->travel(4)->minutes();
        $this->save([F::text('nf', 'NF'), F::text('item', 'Item')])->assertOk();
        $this->assertSame(1, $formEvents(), 'três salvamentos em menos de 10 min viram uma entrada');
        $this->assertSame('Adicionou 2 campos ao formulário da etapa 1-Etapa 1.', $this->latest()->summary);
        $this->assertTrue($this->latest()->at->eq(now()->startOfSecond()) || $this->latest()->at->diffInSeconds(now()) < 2, 'hora da última');

        $merged = $this->latest();
        $this->as('designer')->postJson(self::BASE.'/history/'.$merged->id.'/undo')->assertOk();
        $this->assertSame($start, $this->snap(), 'desfazer volta ao antes do primeiro');

        // desfazer separa: o próximo salvamento é uma entrada nova; outra área no meio também separa
        $this->save([F::text('a', 'A')])->assertOk();
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['description' => 'x'])->assertOk();
        $this->save([F::text('a', 'A'), F::text('b', 'B')])->assertOk();
        $this->assertSame(3, $formEvents());

        // fora da janela: entrada nova
        $this->as('designer')->postJson(self::BASE.'/edit-lock/renew', ['sessionId' => self::EDIT_SESSION])->assertOk();
        $this->travel(11)->minutes();
        $this->save([F::text('a', 'A2'), F::text('b', 'B')])->assertOk();
        $this->assertSame(4, $formEvents());

        // voltar ao estado do início da série remove a entrada fundida
        $this->save([F::text('a', 'A'), F::text('b', 'B')])->assertOk();
        $this->assertSame(3, $formEvents());
    }

    public function test_undo_conflict_names_the_later_change_and_clears_after_undoing_it(): void
    {
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Um'])->assertOk();
        $first = $this->latest();
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Dois'])->assertOk();
        $second = $this->latest();

        $this->as('designer')->postJson(self::BASE.'/history/'.$first->id.'/undo')->assertStatus(409)->assertJsonPath('code', 'undo_conflict')
            ->assertJsonPath('blockedBy.id', $second->id)->assertJsonPath('blockedBy.user.name', 'Diego Designer')
            ->assertJsonPath('blockedBy.summary', $second->summary);
        $items = collect($this->as('designer')->getJson(self::BASE.'/history')->json('items'));
        $this->assertFalse($items->firstWhere('id', $first->id)['canUndo']);
        $this->assertNotEmpty($items->firstWhere('id', $first->id)['cannotUndoReason']);

        $this->as('designer')->postJson(self::BASE.'/history/'.$second->id.'/undo')->assertOk();
        $this->as('designer')->postJson(self::BASE.'/history/'.$first->id.'/undo')->assertOk();
        $this->assertSame('Etapa 1', $this->version()->stages()->where('stage_key', 'etapa_1')->value('name'));
        $this->as('designer')->postJson(self::BASE.'/history/'.$first->id.'/undo')->assertStatus(409)->assertJsonPath('code', 'already_undone');
        $this->as('designer')->postJson(self::BASE.'/history/'.$this->latest()->id.'/undo')->assertOk(); // refaz
    }

    public function test_undo_state_follows_the_last_active_change_of_the_user_per_area(): void
    {
        $state = fn () => $this->as('designer')->getJson(self::BASE.'/history/undo-state')->assertOk()->json();
        $this->assertNull($state()['stages']['undo']);

        $this->save([F::text('nf', 'NF')])->assertOk();
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Um'])->assertOk();
        $one = $this->latest();
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Dois'])->assertOk();
        $two = $this->latest();

        $s = $state();
        $this->assertSame($two->id, $s['stages']['undo']['eventId']);
        $this->assertNull($s['stages']['redo']);
        $this->assertNull($s['forms']['undo'], 'o formulário foi tocado depois pela renomeação da etapa');
        $this->assertNull($s['diagram']['undo']);

        $undoTwo = $this->as('designer')->postJson(self::BASE.'/history/'.$two->id.'/undo')->assertOk();
        $s = $undoTwo->json('undoState');
        $this->assertSame($one->id, $s['stages']['undo']['eventId'], 'o próximo é a anterior');
        $this->assertSame($undoTwo->json('event.id'), $s['stages']['redo']['eventId']);

        // alteração nova na mesma área encerra o refazer
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['description' => 'x'])->assertOk();
        $this->assertNull($state()['stages']['redo']);
        // a de outra pessoa não é "minha"
        $this->assertNull($this->admin()->getJson(self::BASE.'/history/undo-state')->json('forms.undo'));
    }

    public function test_restore_to_a_point_undoes_everything_after_it_including_other_peoples_changes_atomically(): void
    {
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Ponto'])->assertOk();
        $point = $this->latest();
        $atPoint = $this->snap();

        $this->as('designer')->postJson(self::BASE.'/stages', ['type' => 'user_task', 'after' => 'etapa_1', 'name' => 'Nova'])->assertCreated();
        $this->save([F::text('a', 'A')])->assertOk();
        $this->as('designer')->postJson(self::BASE.'/edit-lock/release', ['sessionId' => 'test-edit-session'])->assertNoContent();
        $this->takeEdit(self::KEY, 1, 'admin', self::ADMIN);
        $this->admin()->patchJson(self::BASE.'/stages/etapa_1', ['description' => 'Da Ana'])->assertOk();
        $this->admin()->postJson(self::BASE.'/history/'.$this->latest()->id.'/undo')->assertOk(); // desfazer já feito no meio
        $this->admin()->patchJson(self::BASE.'/stages/etapa_1', ['lane' => 'SUP'])->assertOk();

        $preview = $this->admin()->getJson(self::BASE.'/history/'.$point->id.'/restore-preview')->assertOk();
        $preview->assertJsonPath('total', 3)->assertJsonPath('othersCount', 2);
        $this->assertSame('Diego Designer', $preview->json('others.0.name'));
        $this->assertSame(2, $preview->json('others.0.count'));

        $res = $this->admin()->postJson(self::BASE.'/history/'.$point->id.'/restore')->assertOk();
        $this->assertSame($atPoint, $this->snap());
        $res->assertJsonPath('event.kind', 'restore')->assertJsonPath('event.restoredTo.id', $point->id);
        $this->assertStringStartsWith('Voltou o rascunho ao estado e desfez 3 alterações', $res->json('event.summary'));
        $this->assertSame(1, DefinitionVersionEvent::where('kind', 'restore')->count(), 'um evento só');
        $this->assertSame(1, AuditEvent::where('action', 'draft.restored_to_point')->count());
        $this->admin()->postJson(self::BASE.'/history/'.$point->id.'/restore')->assertStatus(409)->assertJsonPath('code', 'nothing_to_restore');
        $items = collect($this->admin()->getJson(self::BASE.'/history')->json('items'));
        $this->assertSame(0, $items->where('area', 'stage')->where('undone', false)->where('seq', '>', $point->seq)->count());
        $this->assertFalse($items->firstWhere('id', $res->json('event.id'))['canUndo'], 'voltar a um ponto não se desfaz');
        $this->assertSame('Voltar a um ponto não se desfaz. Se não era isso, volte a outro ponto do histórico.', $items->firstWhere('id', $res->json('event.id'))['cannotUndoReason']);
    }

    public function test_restore_is_atomic_when_it_fails_midway(): void
    {
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Ponto'])->assertOk();
        $point = $this->latest();
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Depois'])->assertOk();
        $after = $this->snap();
        $events = DefinitionVersionEvent::count();

        AuditEvent::creating(fn () => throw new \RuntimeException('falha simulada'));
        $this->withoutExceptionHandling();
        try {
            $this->as('designer')->postJson(self::BASE.'/history/'.$point->id.'/restore');
            $this->fail('deveria falhar');
        } catch (\RuntimeException) {
        }
        $this->assertSame($after, $this->snap(), 'nada ficou pela metade');
        $this->assertSame($events, DefinitionVersionEvent::count());
    }

    public function test_history_needs_the_edit_to_change_but_not_to_read(): void
    {
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Um'])->assertOk();
        $id = $this->latest()->id;

        $this->admin()->postJson(self::BASE.'/history/'.$id.'/undo')->assertStatus(423)->assertJsonPath('code', 'draft_locked');
        $this->admin()->postJson(self::BASE.'/history/'.$id.'/restore')->assertStatus(423);
        $this->admin()->getJson(self::BASE.'/history')->assertOk();
        $this->as('auditor')->getJson(self::BASE.'/history/'.$id)->assertOk()->assertJsonPath('event.summary', $this->latest()->summary);
        $this->as('cq')->getJson(self::BASE.'/history')->assertForbidden();
        $this->as('auditor')->postJson(self::BASE.'/history/'.$id.'/undo')->assertForbidden();
    }

    public function test_list_filters_paginates_and_detail_lists_changes_and_later_changes(): void
    {
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Um'])->assertOk();
        $rename = $this->latest();
        $this->save([F::text('nf', 'NF')])->assertOk();
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Dois'])->assertOk();

        $all = $this->as('designer')->getJson(self::BASE.'/history')->assertOk();
        $this->assertSame($all->json('total'), count($all->json('items')));
        $this->assertNotNull($all->json('draftCreatedAt'));
        $this->assertSame($this->latest()->summary, $all->json('items.0.summary'), 'da mais nova para a mais antiga');

        $forms = $this->as('designer')->getJson(self::BASE.'/history?area=form')->assertOk();
        $this->assertSame(1, $forms->json('total'));
        $this->assertSame(1, $forms->json('changeCount'));
        $this->assertSame(3, $all->json('changeCount'), 'sem as entradas de edição');
        $this->assertSame(0, $this->as('designer')->getJson(self::BASE.'/history?area=edit')->json('changeCount'));
        $this->assertSame('form', $forms->json('items.0.area'));
        $this->assertSame(0, $this->as('designer')->getJson(self::BASE.'/history?userId='.$this->dev('admin')->id)->json('total'));
        $this->assertSame(1, $this->as('designer')->getJson(self::BASE.'/history?q=NF')->json('total'));
        $this->assertSame($all->json('total'), $this->as('designer')->getJson(self::BASE.'/history?from='.now()->toDateString())->json('total'));
        $this->as('designer')->getJson(self::BASE.'/history?area=settings')->assertStatus(422);

        $page1 = $this->as('designer')->getJson(self::BASE.'/history?limit=2')->assertOk();
        $this->assertCount(2, $page1->json('items'));
        $this->assertNotNull($page1->json('nextCursor'));
        $page2 = $this->as('designer')->getJson(self::BASE.'/history?limit=2&cursor='.$page1->json('nextCursor'))->assertOk();
        $this->assertNotSame($page1->json('items.0.id'), $page2->json('items.0.id'));
        $this->assertLessThan($page1->json('items.1.seq'), $page2->json('items.0.seq'));

        $detail = $this->as('designer')->getJson(self::BASE.'/history/'.$rename->id)->assertOk();
        $name = collect($detail->json('changes'))->firstWhere('label', 'Nome da etapa Um');
        $this->assertSame('Etapa 1', $name['before']);
        $this->assertSame('Um', $name['after']);
        $this->assertNotNull(collect($detail->json('changes'))->firstWhere('label', 'Título do formulário'), 'o título padrão do formulário acompanha o nome');
        $this->assertSame(2, count($detail->json('laterChanges')), 'o formulário salvo e a nova renomeação mexem no mesmo alvo');
        $this->assertSame('Um', $detail->json('context.stageName'));
    }

    public function test_publishing_keeps_a_readable_history_and_publish_still_works(): void
    {
        FakeFlowable::install();
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['lane' => 'SUP'])->assertOk();
        $this->save([F::text('item', 'Item', ['required' => true])])->assertOk();
        $this->takeEdit(self::KEY, 1, 'publisher', 'aba-pub-0000001', handOver: true);
        $this->as('publisher')->withHeader('X-Edit-Session', 'aba-pub-0000001')->postJson(self::BASE.'/publish')->assertStatus(202);
        $this->drainOutbox();

        $page = $this->as('designer')->getJson(self::BASE.'/history')->assertOk();
        $this->assertGreaterThanOrEqual(4, $page->json('total'));
        $this->assertTrue(collect($page->json('items'))->every(fn ($i) => $i['canUndo'] === false));
        $this->as('designer')->postJson(self::BASE.'/history/'.$page->json('items.2.id').'/undo')->assertStatus(409)->assertJsonPath('code', 'version_not_draft');
        $this->assertSame(['stages' => ['undo' => null, 'redo' => null], 'forms' => ['undo' => null, 'redo' => null], 'diagram' => ['undo' => null, 'redo' => null]],
            $this->as('designer')->getJson(self::BASE.'/history/undo-state')->json());
    }

    public function test_discarding_the_draft_removes_its_history(): void
    {
        FakeFlowable::install();
        $this->save([F::text('item', 'Item', ['required' => true])])->assertOk();
        $this->as('designer')->patchJson(self::BASE.'/stages/etapa_1', ['lane' => 'SUP'])->assertOk();
        $this->takeEdit(self::KEY, 1, 'publisher', 'aba-pub-0000001', handOver: true);
        $this->as('publisher')->withHeader('X-Edit-Session', 'aba-pub-0000001')->postJson(self::BASE.'/publish')->assertStatus(202);
        $this->drainOutbox();
        $this->as('designer')->postJson('/api/v1/definitions/'.self::KEY.'/versions', ['sessionId' => 'test-edit-session'])->assertCreated();
        $this->as('designer')->patchJson('/api/v1/definitions/'.self::KEY.'/versions/2/stages/etapa_1', ['name' => 'v2'])->assertOk();
        $this->assertGreaterThan(0, DefinitionVersionEvent::where('definition_version_id', ProcessCatalog::where('key', self::KEY)->firstOrFail()->versions()->where('version', 2)->value('id'))->count());
        $v2 = ProcessCatalog::where('key', self::KEY)->firstOrFail()->versions()->where('version', 2)->value('id');
        $this->as('designer')->deleteJson('/api/v1/definitions/'.self::KEY.'/versions/2')->assertNoContent();
        $this->assertSame(0, DefinitionVersionEvent::where('definition_version_id', $v2)->count());
    }
}
