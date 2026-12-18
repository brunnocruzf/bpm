<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\BpmGroup;
use App\Models\BpmGroupMembership;
use App\Models\DirectoryRoleMapping;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Exclusão com dupla conferência, arquivamento e bloqueio de remoção do último membro apto
 * (ticket grupos-excluir-arquivar; regra aprovada pelo usuário via Produto em 2026-12-11).
 * Nada conecta ao Entra real: o vínculo do diretório é só um uuid fictício.
 */
class AdminGroupsArchiveTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'CQ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
    }

    private function group(): BpmGroup
    {
        return BpmGroup::where('key', self::KEY)->firstOrFail();
    }

    /** Fluxo com uma etapa humana atribuída ao grupo (lane + regra Quem executa) no estado informado. */
    private function flowWithStage(string $status): ProcessDefinitionVersion
    {
        $catalog = ProcessCatalog::create(['key' => 'fluxo-cq-'.$status, 'name' => 'Fluxo CQ ('.$status.')', 'category' => 'Qualidade', 'status' => 'active', 'instance_prefix' => 'QA']);
        $version = ProcessDefinitionVersion::create(['catalog_id' => $catalog->id, 'version' => 1, 'status' => $status]);
        ProcessStageVersion::create(['definition_version_id' => $version->id, 'stage_key' => 'revisar', 'element_id' => 'revisar', 'name' => 'Revisar', 'stage_type' => 'user_task', 'lane' => self::KEY, 'position' => 1,
            'config' => ['assignment' => ['mode' => 'group', 'group' => self::KEY]]]);
        if ($status === 'published') {
            $catalog->update(['current_published_version_id' => $version->id]);
        }

        return $version;
    }

    /** @param array<string,mixed> $overrides */
    private function worker(string $username, string $name, string $group = self::KEY, array $overrides = []): User
    {
        return User::create(array_merge(['name' => $name, 'email' => $username.'@bpm.btech.local', 'auth_source' => User::SOURCE_LOCAL, 'is_active' => true,
            'username' => $username, 'roles' => ['Bpm.Initiator', 'Bpm.TaskWorker'], 'groups' => [$group], 'manual_groups' => [$group],
            'token_roles' => [], 'token_groups' => [], 'directory_roles' => [], 'directory_groups' => []], $overrides));
    }

    public function test_delete_archive_and_unarchive_require_settings_manage(): void
    {
        foreach (['cq', 'designer'] as $user) {
            $this->as($user)->deleteJson('/api/v1/admin/groups/'.self::KEY)->assertForbidden();
            $this->as($user)->postJson('/api/v1/admin/groups/'.self::KEY.'/archive')->assertForbidden();
            $this->as($user)->postJson('/api/v1/admin/groups/'.self::KEY.'/unarchive')->assertForbidden();
        }
    }

    public function test_free_group_is_deleted_with_links_and_audit(): void
    {
        $group = $this->group();
        $member = $this->worker('membro', 'Marcos Membro');
        BpmGroupMembership::create(['group_id' => $group->id, 'user_id' => $member->id, 'source' => 'manual', 'created_at' => now()]);
        // acesso bloqueado localmente, sem vínculo que conceda (origem do Entra não é tocada)
        $blocked = $this->worker('bloqueado', 'Bruna Bloqueada', self::KEY, ['manual_groups' => [], 'excluded_groups' => [self::KEY]]);
        BpmGroupMembership::create(['group_id' => $group->id, 'user_id' => $blocked->id, 'source' => 'excluded', 'created_at' => now()]);
        DirectoryRoleMapping::create(['entra_group_id' => '11111111-1111-4111-8111-111111111111', 'entra_group_name' => 'CQ Entra', 'tmsa_group_key' => self::KEY, 'tmsa_roles' => ['Bpm.TaskWorker']]);

        $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::KEY)->assertNoContent();
        $this->assertNull(BpmGroup::where('key', self::KEY)->first());
        $this->assertSame(0, BpmGroupMembership::where('group_id', $group->id)->count());
        $this->assertSame(0, DirectoryRoleMapping::where('tmsa_group_key', self::KEY)->count());
        $this->assertSame([], $member->fresh()->manual_groups);
        $this->assertNotContains(self::KEY, $blocked->fresh()->groups);
        $event = AuditEvent::where('action', 'group.deleted')->first();
        $this->assertNotNull($event);
        $this->assertSame(2, $event->data['members']);
        $this->assertSame(1, $event->data['roleMappings']);
    }

    public function test_group_in_use_cannot_be_deleted_and_lists_the_usages(): void
    {
        $this->flowWithStage('published');
        $res = $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::KEY)->assertConflict()->assertJsonPath('code', 'group_in_use');
        $usos = $res->json('usos');
        $this->assertSame('em_uso', $usos['kind']);
        $this->assertGreaterThan(0, $usos['total']);
        $this->assertStringContainsString(self::KEY, $res->json('detail'));
        $this->assertNotNull(BpmGroup::where('key', self::KEY)->first());
        $this->assertSame(0, AuditEvent::where('action', 'group.deleted')->count());
    }

    public function test_archiving_needs_history_only_and_without_running_requests(): void
    {
        // uso ativo (publicada) bloqueia
        $version = $this->flowWithStage('published');
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::KEY.'/archive')->assertConflict()->assertJsonPath('code', 'group_active_use');

        // substituída (só histórico) e sem solicitação em andamento permite
        $version->update(['status' => 'retired']);
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::KEY.'/archive')->assertOk();
        $this->assertTrue($this->group()->fresh()->isArchived());
        $this->assertSame(1, AuditEvent::where('action', 'group.archived')->count());

        // idempotente: arquivar de novo não cria outro evento
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::KEY.'/archive')->assertOk();
        $this->assertSame(1, AuditEvent::where('action', 'group.archived')->count());

        // arquivado sai do seletor do editor (meta) e continua legível em archivedGroups; lista administrativa mantém
        $meta = $this->as('admin')->getJson('/api/v1/meta')->assertOk();
        $this->assertNotContains(self::KEY, collect($meta->json('groups'))->pluck('key')->all());
        $this->assertSame([['key' => self::KEY, 'name' => $this->group()->name]], $meta->json('archivedGroups'));
        $item = collect($this->as('admin')->getJson('/api/v1/admin/groups')->assertOk()->json('data'))->firstWhere('key', self::KEY);
        $this->assertNotNull($item['archived']['at']);

        // o nome do registro é o da hora do arquivamento: renomear depois não muda archivedGroups
        $this->group()->update(['name' => 'CQ Renomeado']);
        $meta = $this->as('admin')->getJson('/api/v1/meta')->assertOk();
        $this->assertSame([['key' => self::KEY, 'name' => 'CQ / Recebimento']], $meta->json('archivedGroups'));
        $this->assertSame('CQ Renomeado', collect($this->as('admin')->getJson('/api/v1/admin/groups')->json('data'))->firstWhere('key', self::KEY)['name']);

        // desarquivar devolve o grupo ao seletor e o tira de archivedGroups (idempotente)
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::KEY.'/unarchive')->assertOk();
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::KEY.'/unarchive')->assertOk();
        $this->assertNull($this->group()->fresh()->archived_at);
        $this->assertSame(1, AuditEvent::where('action', 'group.restored')->count());
        $meta = $this->as('admin')->getJson('/api/v1/meta')->assertOk();
        $this->assertContains(self::KEY, collect($meta->json('groups'))->pluck('key')->all());
        $this->assertSame([], $meta->json('archivedGroups'));
    }

    public function test_free_group_cannot_be_archived(): void
    {
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::KEY.'/archive')->assertConflict()->assertJsonPath('code', 'group_not_archivable');
        $this->assertNull($this->group()->fresh()->archived_at);
    }

    public function test_the_last_responsible_member_cannot_be_removed(): void
    {
        $this->flowWithStage('published');
        // o seed traz 'cq' apto neste grupo: fora do quadro, para o membro novo ser o único
        $this->dev('cq')->update(['is_active' => false]);
        $member = $this->worker('membro', 'Marcos Membro');
        BpmGroupMembership::create(['group_id' => $this->group()->id, 'user_id' => $member->id, 'source' => 'manual', 'created_at' => now()]);
        $this->worker('outro', 'Outra Pessoa', 'OUTRO');

        // último apto do grupo: a remoção é recusada com a mensagem pronta do ticket
        $res = $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::KEY.'/members/'.$member->id)
            ->assertConflict()->assertJsonPath('code', 'group_last_responsible');
        $this->assertStringContainsString('único responsável', $res->json('detail'));
        $this->assertStringContainsString('Revisar', $res->json('detail'));
        $this->assertSame(1, BpmGroupMembership::where('group_id', $this->group()->id)->count());

        // com outro apto no grupo, a remoção passa
        $second = $this->worker('segundo', 'Sérgio Segundo');
        BpmGroupMembership::create(['group_id' => $this->group()->id, 'user_id' => $second->id, 'source' => 'manual', 'created_at' => now()]);
        $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::KEY.'/members/'.$member->id)->assertNoContent();
    }

    public function test_the_last_responsible_member_cannot_be_excluded(): void
    {
        $this->flowWithStage('published');
        $cq = $this->dev('cq'); // task_worker do grupo CQ (seed)
        BpmGroupMembership::create(['group_id' => $this->group()->id, 'user_id' => $cq->id, 'source' => 'manual', 'created_at' => now()]);

        $res = $this->as('admin')->putJson('/api/v1/admin/groups/'.self::KEY.'/exclusions/'.$cq->id)->assertConflict()->assertJsonPath('code', 'group_last_responsible');
        $this->assertSame(0, BpmGroupMembership::where('group_id', $this->group()->id)->where('source', 'excluded')->count());
        $this->assertContains(self::KEY, $cq->fresh()->groups);

        // com outro apto no grupo, o bloqueio segue (o vínculo sai de grupos)
        $second = $this->worker('segundo', 'Sérgio Segundo');
        BpmGroupMembership::create(['group_id' => $this->group()->id, 'user_id' => $second->id, 'source' => 'manual', 'created_at' => now()]);
        $this->as('admin')->putJson('/api/v1/admin/groups/'.self::KEY.'/exclusions/'.$cq->id)->assertNoContent();
        $this->assertNotContains(self::KEY, $cq->fresh()->groups);
    }
}
