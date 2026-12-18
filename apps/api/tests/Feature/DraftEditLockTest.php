<?php

namespace Tests\Feature;

use App\Forms\FormioBuilder as F;
use App\Models\AuditEvent;
use App\Models\DraftEditLock;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeFlowable;
use Tests\TestCase;

/** Edição exclusiva do rascunho por aba (ADR-0024), fase A. */
class DraftEditLockTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'solicitacao_de_compra';

    private const BASE = '/api/v1/definitions/solicitacao_de_compra/versions/1';

    private const A = 'aba-a-0000001';

    private const B = 'aba-b-0000002';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->as('designer')->postJson('/api/v1/flows', ['name' => 'Solicitação de compra', 'category' => 'Compras'])->assertCreated();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function in(string $user, string $session): static
    {
        return $this->as($user)->withHeader('X-Edit-Session', $session);
    }

    private function take(string $user, string $session, bool $takeover = false)
    {
        return $this->in($user, $session)->postJson(self::BASE.'/edit-lock', ['sessionId' => $session, 'takeover' => $takeover]);
    }

    private function rename(string $user, string $session)
    {
        return $this->in($user, $session)->patchJson(self::BASE.'/stages/etapa_1', ['name' => 'Etapa renomeada']);
    }

    public function test_mutation_requires_the_edit_and_a_free_draft_asks_to_take_it_first(): void
    {
        $this->rename('designer', self::A)->assertStatus(423)->assertJsonPath('code', 'edit_lock_required')
            ->assertJsonPath('edit.holder', null);

        $this->take('designer', self::A)->assertOk()->assertJsonPath('edit.mine', true)->assertJsonPath('edit.holder.name', 'Diego Designer');
        $this->rename('designer', self::A)->assertOk();
    }

    public function test_second_session_cannot_mutate_until_the_first_releases(): void
    {
        $this->take('designer', self::A)->assertOk();

        $this->take('admin', self::B)->assertStatus(423)->assertJsonPath('code', 'draft_locked')
            ->assertJsonPath('edit.holder.name', 'Diego Designer')->assertJsonPath('edit.mine', false);
        $this->rename('admin', self::B)->assertStatus(423)->assertJsonPath('code', 'draft_locked');
        $this->in('admin', self::B)->postJson(self::BASE.'/validate')->assertStatus(423);

        $this->in('designer', self::A)->deleteJson(self::BASE.'/edit-lock')->assertNoContent();
        $this->take('admin', self::B)->assertOk();
        $this->rename('admin', self::B)->assertOk();
    }

    public function test_watching_a_locked_draft_creates_a_central_notification_when_released(): void
    {
        $this->take('designer', self::A)->assertOk();
        $this->in('admin', self::B)->postJson(self::BASE.'/edit-lock/watch', ['enabled' => true])->assertNoContent();

        $this->in('designer', self::A)->deleteJson(self::BASE.'/edit-lock')->assertNoContent();

        $notification = UserNotification::where('user_id', $this->dev('admin')->id)->first();
        $this->assertNotNull($notification);
        $this->assertSame('draft_edit_released', $notification->type);
        $this->assertSame(ProcessDefinitionVersion::first()->id, $notification->definition_version_id);
        $this->assertNull($notification->process_instance_id);
        $this->as('admin')->getJson('/api/v1/me/notifications')->assertOk()->assertJsonFragment(['type' => 'draft_edit_released'])->assertJsonPath('data.0.url', '/flows/'.self::KEY.'/edit')->assertJsonPath('data.0.reference.instanceId', null);
        $this->as('admin')->getJson('/api/v1/me/notifications/summary')->assertOk()->assertJsonPath('unreadCount', 1);
    }

    public function test_same_user_in_another_tab_sees_it_and_can_continue_there(): void
    {
        $this->take('designer', self::A)->assertOk();

        $this->take('designer', self::B)->assertStatus(423)->assertJsonPath('code', 'draft_locked')
            ->assertJsonPath('edit.sameUserOtherSession', true)->assertJsonPath('edit.canTakeOver', true);

        $this->take('designer', self::B, takeover: true)->assertOk()->assertJsonPath('edit.mine', true);
        $this->rename('designer', self::A)->assertStatus(423)->assertJsonPath('code', 'edit_lock_lost');
        $this->in('designer', self::A)->postJson(self::BASE.'/edit-lock/renew', ['sessionId' => self::A])->assertStatus(423)->assertJsonPath('code', 'edit_lock_lost');
        $this->rename('designer', self::B)->assertOk();
    }

    public function test_takeover_needs_process_administration_for_someone_elses_edit(): void
    {
        $this->take('designer', self::A)->assertOk();

        // outra pessoa que edita (designer + publicador), mas sem processes.manage
        $this->in('publisher', self::B)->postJson(self::BASE.'/edit-lock', ['sessionId' => self::B, 'takeover' => true])->assertForbidden();

        $this->take('admin', self::B, takeover: true)->assertOk()->assertJsonPath('edit.holder.name', $this->dev('admin')->name);
        $this->rename('designer', self::A)->assertStatus(423)->assertJsonPath('code', 'edit_lock_lost')
            ->assertJsonPath('edit.holder.id', $this->dev('admin')->id);
        $this->assertSame(1, AuditEvent::where('action', 'draft.edit_taken_over')->count());
    }

    public function test_takeover_without_permission_is_refused_with_its_code(): void
    {
        $this->take('admin', self::A)->assertOk();
        // designer comum (sem processes.manage) tentando assumir a edição do admin
        $this->take('designer', self::B, takeover: true)->assertStatus(403)->assertJsonPath('code', 'takeover_forbidden');
        $this->assertSame($this->dev('admin')->id, DraftEditLock::first()->user_id);
    }

    public function test_idle_expiry_and_renew_with_a_frozen_clock(): void
    {
        Carbon::setTestNow('2026-11-12 10:00:00');
        $this->take('designer', self::A)->assertOk()->assertJsonPath('edit.expiresAt', '2026-11-12T10:15:00+00:00');

        Carbon::setTestNow('2026-11-12 10:10:00');
        // ler não renova
        $this->in('designer', self::A)->getJson(self::BASE)->assertOk()->assertJsonPath('edit.mine', true)->assertJsonPath('edit.expiresAt', '2026-11-12T10:15:00+00:00');
        $this->in('designer', self::A)->postJson(self::BASE.'/edit-lock/renew', ['sessionId' => self::A])->assertOk()->assertJsonPath('edit.expiresAt', '2026-11-12T10:25:00+00:00');

        Carbon::setTestNow('2026-11-12 10:24:59');
        $this->take('admin', self::B)->assertStatus(423);

        Carbon::setTestNow('2026-11-12 10:25:01');
        $this->in('admin', self::B)->getJson(self::BASE.'/edit-lock')->assertOk()->assertJsonPath('edit.holder', null);
        $this->rename('designer', self::A)->assertStatus(423)->assertJsonPath('code', 'edit_lock_required');
        $this->take('admin', self::B)->assertOk();
        $this->assertSame(1, AuditEvent::where('action', 'draft.edit_expired')->count(), 'tomar sobre um vencido audita a expiração');
    }

    public function test_scheduled_command_clears_and_audits_expired_locks_once(): void
    {
        Carbon::setTestNow('2026-11-12 10:00:00');
        $this->take('designer', self::A)->assertOk();
        Carbon::setTestNow('2026-11-12 10:30:00');

        $this->artisan('bpm:draft-locks-expire')->assertSuccessful();
        $this->artisan('bpm:draft-locks-expire')->assertSuccessful();

        $this->assertSame(0, DraftEditLock::count());
        $this->assertSame(1, AuditEvent::where('action', 'draft.edit_expired')->count());
    }

    public function test_deferred_release_keeps_the_edit_for_a_reload_and_frees_it_after_the_grace_window(): void
    {
        Carbon::setTestNow('2026-11-12 10:00:00');
        $this->take('designer', self::A)->assertOk();
        $this->in('designer', self::A)->postJson(self::BASE.'/edit-lock/release', ['sessionId' => self::A, 'deferred' => true])->assertNoContent();
        $this->take('admin', self::B)->assertStatus(423)->assertJsonPath('code', 'draft_locked');

        // F5: a mesma aba retoma com o mesmo sessionId
        Carbon::setTestNow('2026-11-12 10:00:10');
        $this->take('designer', self::A)->assertOk()->assertJsonPath('edit.mine', true)->assertJsonPath('edit.expiresAt', '2026-11-12T10:15:10+00:00');

        // fechou de vez: passa a janela e fica livre
        $this->in('designer', self::A)->postJson(self::BASE.'/edit-lock/release', ['sessionId' => self::A, 'deferred' => true])->assertNoContent();
        Carbon::setTestNow('2026-11-12 10:00:26');
        $this->take('admin', self::B)->assertOk();
    }

    public function test_reload_resumes_with_a_new_session_id_but_a_duplicated_tab_does_not(): void
    {
        $new = 'aba-a-recarregada';
        $this->take('designer', self::A)->assertOk();

        // aba duplicada: conhece o id anterior (cópia), mas a original não saiu
        $this->in('designer', self::B)->postJson(self::BASE.'/edit-lock', ['sessionId' => self::B, 'resumeSessionId' => self::A])
            ->assertStatus(423)->assertJsonPath('code', 'draft_locked')->assertJsonPath('edit.sameUserOtherSession', true);

        // F5: pagehide adiado e retomada com id novo
        $this->in('designer', self::A)->postJson(self::BASE.'/edit-lock/release', ['sessionId' => self::A, 'deferred' => true])->assertNoContent();
        $this->in('admin', $new)->postJson(self::BASE.'/edit-lock', ['sessionId' => $new, 'resumeSessionId' => self::A])->assertStatus(423); // outra pessoa não retoma
        $this->in('designer', $new)->postJson(self::BASE.'/edit-lock', ['sessionId' => $new, 'resumeSessionId' => self::A])->assertOk()->assertJsonPath('edit.mine', true);
        $this->rename('designer', $new)->assertOk();
        $this->rename('designer', self::A)->assertStatus(423);

        // a retomada é única: o id antigo não serve de novo
        $this->in('designer', 'aba-c-0000003')->postJson(self::BASE.'/edit-lock', ['sessionId' => 'aba-c-0000003', 'resumeSessionId' => self::A])->assertStatus(423);
    }

    public function test_owner_releases_from_any_tab_but_closing_another_tab_or_another_person_does_not(): void
    {
        $this->take('designer', self::A)->assertOk();

        // sair do editor não libera: o catálogo continua mostrando a edição como minha
        $this->assertTrue(collect($this->as('designer')->getJson('/api/v1/catalog/processes')->json('data'))->firstWhere('key', self::KEY)['draftEditor']['mine']);

        $this->as('admin')->withHeader('X-Edit-Session', self::B)->deleteJson(self::BASE.'/edit-lock')->assertNoContent();
        $this->in('designer', self::B)->postJson(self::BASE.'/edit-lock/release', ['sessionId' => self::B])->assertNoContent();
        $this->in('designer', self::B)->postJson(self::BASE.'/edit-lock/release', ['sessionId' => self::B, 'deferred' => true])->assertNoContent();
        $this->assertSame(1, DraftEditLock::count(), 'outra pessoa ou o fechamento de outra aba não liberam');

        // "Liberar" no catálogo, sem o X-Edit-Session da aba que tomou
        $this->as('designer')->deleteJson(self::BASE.'/edit-lock')->assertNoContent();
        $this->assertSame(0, DraftEditLock::count());
    }

    public function test_photo_route_only_serves_people_who_appear_in_the_draft(): void
    {
        $this->take('designer', self::A)->assertOk();
        $this->as('admin')->getJson(self::BASE.'/people/'.$this->dev('cq')->id.'/photo')->assertNotFound();
        // quem aparece mas não tem foto importada: 404 também, e a tela usa as iniciais
        $this->as('admin')->getJson(self::BASE.'/people/'.$this->dev('designer')->id.'/photo')->assertNotFound();
        $this->as('cq')->getJson(self::BASE.'/people/'.$this->dev('designer')->id.'/photo')->assertForbidden();
        $this->assertArrayHasKey('photo', collect($this->as('admin')->getJson('/api/v1/catalog/processes')->json('data'))->firstWhere('key', self::KEY)['draftEditor']);
    }

    public function test_renew_resumes_when_free_and_release_by_another_session_is_ignored(): void
    {
        $this->in('designer', self::A)->postJson(self::BASE.'/edit-lock/renew', ['sessionId' => self::A])->assertOk()->assertJsonPath('edit.mine', true);
        $this->in('designer', self::B)->postJson(self::BASE.'/edit-lock/release', ['sessionId' => self::B])->assertNoContent();
        $this->assertSame(1, DraftEditLock::count());
        $this->in('designer', self::A)->postJson(self::BASE.'/edit-lock/release', ['sessionId' => self::A])->assertNoContent();
        $this->assertSame(0, DraftEditLock::count());
    }

    public function test_show_carries_edit_state_and_published_versions_have_none(): void
    {
        $this->in('designer', self::A)->getJson(self::BASE)->assertOk()->assertJsonPath('edit.holder', null)->assertJsonPath('edit.canTakeOver', false);
        $this->take('designer', self::A)->assertOk();
        $this->in('admin', self::B)->getJson(self::BASE)->assertOk()->assertJsonPath('edit.holder.name', 'Diego Designer')
            ->assertJsonPath('edit.mine', false)->assertJsonPath('edit.canTakeOver', true);
        // leitura do rascunho não é bloqueada por causa da edição de outra pessoa
        $this->in('auditor', self::B)->getJson(self::BASE)->assertOk();
        $this->in('auditor', self::B)->getJson(self::BASE.'/edit-lock')->assertOk()->assertJsonPath('edit.holder.name', 'Diego Designer');

        FakeFlowable::install();
        $this->in('designer', self::A)->postJson(self::BASE.'/validate')->assertOk();
        $this->in('publisher', self::B)->postJson(self::BASE.'/publish')->assertStatus(423)->assertJsonPath('code', 'draft_locked');
    }

    public function test_publishing_and_discarding_release_the_edit_and_a_new_draft_starts_with_it(): void
    {
        $engine = FakeFlowable::install();
        $this->take('admin', self::A)->assertOk();
        $this->in('admin', self::A)->patchJson(self::BASE.'/stages/etapa_1', ['lane' => 'SUP'])->assertOk();
        $this->in('admin', self::A)->putJson(self::BASE.'/forms/f_etapa_1', ['schema' => ['components' => [F::text('item', 'Item', ['required' => true])]]])->assertOk();
        $this->in('admin', self::A)->postJson(self::BASE.'/publish')->assertStatus(202);
        $this->drainOutbox();
        $this->assertNotNull($engine);
        $this->assertSame(0, DraftEditLock::count());
        $this->in('admin', self::A)->getJson(self::BASE)->assertOk()->assertJsonPath('edit', null);

        $this->in('designer', self::B)->postJson('/api/v1/definitions/'.self::KEY.'/versions', ['sessionId' => self::B])->assertCreated()
            ->assertJsonPath('edit.mine', true)->assertJsonPath('edit.holder.name', 'Diego Designer');
        // outra pessoa pedindo o rascunho existente não toma a edição
        $this->in('admin', self::A)->postJson('/api/v1/definitions/'.self::KEY.'/versions', ['sessionId' => self::A])->assertCreated()
            ->assertJsonPath('edit.mine', false)->assertJsonPath('edit.holder.name', 'Diego Designer');

        $this->in('designer', self::B)->deleteJson('/api/v1/definitions/'.self::KEY.'/versions/2')->assertNoContent();
        $this->assertSame(0, DraftEditLock::count());
    }

    public function test_catalog_lists_the_draft_editor_in_the_three_states(): void
    {
        $find = fn (string $user) => collect($this->as($user)->getJson('/api/v1/catalog/processes')->assertOk()->json('data'))->firstWhere('key', self::KEY);

        $this->assertNull($find('designer')['draftEditor'], 'livre');

        $this->take('designer', self::A)->assertOk();
        $mine = $find('designer')['draftEditor'];
        $this->assertTrue($mine['mine']);
        $this->assertSame('Diego Designer', $mine['name']);
        $other = $find('admin')['draftEditor'];
        $this->assertFalse($other['mine']);
        $this->assertSame($this->dev('designer')->id, $other['id']);
        $this->assertArrayHasKey('since', $other);

        Carbon::setTestNow(now()->addMinutes(16));
        $this->assertNull($find('admin')['draftEditor'], 'vencida vale como livre');
    }

    public function test_session_id_is_required_and_viewers_cannot_hold_the_edit(): void
    {
        $this->as('designer')->postJson(self::BASE.'/edit-lock', [])->assertStatus(422);
        $this->in('auditor', self::A)->postJson(self::BASE.'/edit-lock', ['sessionId' => self::A])->assertForbidden();
        $this->rename('designer', 'curto')->assertStatus(423)->assertJsonPath('code', 'edit_lock_required');
        $this->assertSame(0, DraftEditLock::count());
        $this->assertSame(0, ProcessDefinitionVersion::where('status', 'published')->count());
        $this->assertSame(1, ProcessCatalog::count());
    }
}
