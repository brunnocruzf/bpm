<?php

namespace Tests\Feature;

use App\Identity\Graph\MockGraphClient;
use App\Models\AuditEvent;
use App\Models\BpmGroup;
use App\Models\BpmGroupMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prévia e importação de membros do grupo do Entra ID (Microsoft Graph). Os testes usam o diretório
 * FICTÍCIO (transport mock): NUNCA conectam ao Graph real.
 */
class EntraGroupImportTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP_KEY = 'CQ';

    /** Grupo do diretório fictício com os membros 1, 2 e 6 (duas páginas na prévia). */
    private const ENTRA_GROUP_ID = '6f1e0c1a-0000-4000-8000-0000000000c1';

    private const OID_ONE = '9a5d0000-0000-4000-8000-000000000001';

    private const OID_TWO = '9a5d0000-0000-4000-8000-000000000002';

    private const OID_SIX = '9a5d0000-0000-4000-8000-000000000006';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        // diretório fictício ligado nas configurações (mock é proibido em produção; aqui é teste)
        $this->as('admin')->putJson('/api/v1/admin/settings/entra/directory-sync', [
            'enabled' => true, 'transport' => 'mock', 'scope' => 'all', 'confirmAllDirectory' => true,
        ])->assertOk();
        $this->group = BpmGroup::where('key', self::GROUP_KEY)->firstOrFail();
        $this->group->forceFill(['entra_group_id' => self::ENTRA_GROUP_ID])->save();
    }

    private BpmGroup $group;

    /** Usuário BPM que corresponde a um membro do diretório fictício. */
    private function entraUser(string $oid, string $name, array $extra = []): User
    {
        return User::create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.test', 'auth_source' => User::SOURCE_ENTRA, 'is_active' => true,
            'entra_oid' => $oid, 'entra_tid' => MockGraphClient::TENANT, 'roles' => [], 'groups' => [], 'manual_groups' => [],
            'token_roles' => [], 'token_groups' => [], 'directory_roles' => [], 'directory_groups' => [], ...$extra]);
    }

    public function test_preview_lists_entra_members_across_pages_with_matching(): void
    {
        $this->entraUser(self::OID_ONE, 'Membro Um');
        $res = $this->as('admin')->getJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/entra-members')->assertOk();
        // o diretório fictício pagina de 2 em 2: o grupo tem 3 membros e a prévia precisa percorrer as duas páginas
        $data = $res->json('data');
        $this->assertCount(3, $data);
        $this->assertSame([self::OID_ONE, self::OID_TWO, self::OID_SIX], array_column($data, 'id'));
        $one = $data[0];
        $this->assertTrue($one['matched']);
        $this->assertSame(User::where('entra_oid', self::OID_ONE)->value('id'), $one['userId']);
        $this->assertSame('Usuária Um (fictícia)', $one['displayName']);
        $this->assertTrue($one['accountEnabled']);
        $this->assertFalse($data[1]['matched']);
        $this->assertNull($data[1]['userId']);
        $this->assertSame(self::ENTRA_GROUP_ID, $res->json('group.entraGroupId'));
    }

    public function test_import_creates_entra_import_memberships_and_recomputes_effective_groups(): void
    {
        $user = $this->entraUser(self::OID_ONE, 'Membro Um');
        $this->entraUser(self::OID_TWO, 'Membro Dois');
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE, self::OID_TWO]])
            ->assertStatus(201)->assertJsonPath('imported', 2)->assertJsonPath('requested', 2);
        foreach ([$user->id, User::where('entra_oid', self::OID_TWO)->value('id')] as $id) {
            $this->assertDatabaseHas('bpm_group_membership', ['group_id' => $this->group->id, 'user_id' => $id, 'source' => 'entra_import']);
            $this->assertContains(self::GROUP_KEY, User::find($id)->groups, 'acesso efetivo recalculado');
        }
        $this->assertTrue(AuditEvent::where('action', 'identity.group_members_imported')->where('data->imported', 2)->exists());
        // o vínculo aparece na listagem com a origem de importação
        $members = $this->as('admin')->getJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members')->assertOk()->json('data');
        $imported = collect($members)->firstWhere('id', $user->id);
        $this->assertSame('entra_import', $imported['source']);
    }

    public function test_import_is_idempotent_and_does_not_duplicate_memberships(): void
    {
        $this->entraUser(self::OID_ONE, 'Membro Um');
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE]])->assertStatus(201);
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE]])
            ->assertStatus(201)->assertJsonPath('imported', 0);
        $this->assertSame(1, BpmGroupMembership::where('group_id', $this->group->id)->where('source', 'entra_import')->count());
        $this->assertTrue(AuditEvent::where('action', 'identity.group_members_imported')->where('data->imported', 0)->exists());
    }

    public function test_import_skips_unmatched_entra_users_without_failing_the_batch(): void
    {
        $user = $this->entraUser(self::OID_ONE, 'Membro Um');
        // o OID 6 existe no diretório fictício, mas não tem conta BPM com entra_oid correspondente: pula, não falha o lote
        $res = $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE, self::OID_SIX]])
            ->assertStatus(201)->assertJsonPath('requested', 2)->assertJsonPath('imported', 1);
        $this->assertSame([['entraUserId' => self::OID_SIX, 'reason' => 'not_matched']], $res->json('skipped'));
        $this->assertDatabaseHas('bpm_group_membership', ['group_id' => $this->group->id, 'user_id' => $user->id, 'source' => 'entra_import']);
        $this->assertSame(1, BpmGroupMembership::where('group_id', $this->group->id)->count());
    }

    public function test_import_skips_inactive_matched_user(): void
    {
        $user = $this->entraUser(self::OID_ONE, 'Membro Um', ['is_active' => false, 'disabled_at' => now()]);
        $res = $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE]])
            ->assertStatus(201)->assertJsonPath('requested', 1)->assertJsonPath('imported', 0);
        $this->assertSame([['entraUserId' => self::OID_ONE, 'reason' => 'inactive']], $res->json('skipped'));
        $this->assertDatabaseMissing('bpm_group_membership', ['group_id' => $this->group->id, 'user_id' => $user->id, 'source' => 'entra_import']);
    }

    public function test_preview_and_import_refuse_group_without_entra_id(): void
    {
        $this->group->forceFill(['entra_group_id' => null])->save();
        $this->as('admin')->getJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/entra-members')->assertStatus(422)->assertJsonPath('code', 'group_without_entra_id');
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE]])
            ->assertStatus(422)->assertJsonPath('code', 'group_without_entra_id');
    }

    public function test_preview_refuses_entra_group_that_no_longer_exists(): void
    {
        $this->group->forceFill(['entra_group_id' => '00000000-0000-4000-8000-000000000000'])->save();
        $this->as('admin')->getJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/entra-members')
            ->assertStatus(422)->assertJsonPath('code', 'entra_group_not_found');
    }

    public function test_imported_link_can_be_removed(): void
    {
        $user = $this->entraUser(self::OID_ONE, 'Membro Um');
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE]])->assertStatus(201);
        $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/'.$user->id)->assertNoContent();
        $this->assertDatabaseMissing('bpm_group_membership', ['group_id' => $this->group->id, 'user_id' => $user->id, 'source' => 'entra_import']);
        $this->assertNotContains(self::GROUP_KEY, $user->fresh()->groups);
        $this->assertTrue(AuditEvent::where('action', 'identity.entra_import_member_removed')->exists());
        // remover de novo: sem vínculo e sem acesso → 404
        $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/'.$user->id)->assertStatus(404);
    }

    public function test_imported_link_can_be_blocked_and_restored_via_exclusions(): void
    {
        $user = $this->entraUser(self::OID_ONE, 'Membro Um');
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE]])->assertStatus(201);
        $this->as('admin')->putJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/exclusions/'.$user->id)->assertNoContent();
        $this->assertDatabaseHas('bpm_group_membership', ['group_id' => $this->group->id, 'user_id' => $user->id, 'source' => 'entra_import']);
        $this->assertDatabaseHas('bpm_group_membership', ['group_id' => $this->group->id, 'user_id' => $user->id, 'source' => 'excluded']);
        $this->assertNotContains(self::GROUP_KEY, $user->fresh()->groups);
        $this->assertTrue(AuditEvent::where('action', 'identity.group_member_excluded')->exists());
        $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/exclusions/'.$user->id)->assertNoContent();
        $this->assertContains(self::GROUP_KEY, $user->fresh()->groups, 'restaurar o bloqueio devolve o acesso do vínculo importado');
    }

    public function test_token_derived_access_still_cannot_be_removed_directly(): void
    {
        $user = $this->entraUser(self::OID_ONE, 'Membro Um', ['token_groups' => [self::GROUP_KEY]]);
        $user->recomputeEffectiveGroups();
        $user->save();
        $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/'.$user->id)
            ->assertStatus(409)->assertJsonPath('code', 'membership_not_manual');
    }

    public function test_manual_link_is_not_removed_from_manual_groups_when_an_imported_link_remains(): void
    {
        $user = $this->entraUser(self::OID_ONE, 'Membro Um');
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/import-entra', ['entraUserIds' => [self::OID_ONE]])->assertStatus(201);
        $this->as('admin')->postJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members', ['userIds' => [$user->id]])->assertStatus(201);
        // remove o manual: o importado segue concedendo
        $this->as('admin')->deleteJson('/api/v1/admin/groups/'.self::GROUP_KEY.'/members/'.$user->id)->assertNoContent();
        $this->assertContains(self::GROUP_KEY, $user->fresh()->groups);
        $this->assertDatabaseHas('bpm_group_membership', ['group_id' => $this->group->id, 'user_id' => $user->id, 'source' => 'entra_import']);
    }
}
