<?php

namespace Tests\Feature;

use App\Identity\Google\GoogleDirectorySyncService;
use App\Models\AuditEvent;
use App\Models\DirectoryGroup;
use App\Models\DirectoryMembership;
use App\Models\DirectoryRoleMapping;
use App\Models\DirectorySyncRun;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Importação de usuários e grupos do Google Workspace (Admin SDK; ADR-0044): enumeração completa, trava e mapeamentos. */
class GoogleDirectorySyncTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN = 'tmsa.example';

    private const CLIENT_ID = '123456789012-abcdefghij.apps.googleusercontent.com';

    private string $privateKey = '';

    /** @var array<string,array<string,mixed>> */
    private array $users = [];

    /** @var array<string,array<string,mixed>> grupo id => ['email','name','members'=>[user id]] */
    private array $groups = [];

    /** @var list<string> */
    private array $apiCalls = [];

    private ?string $tokenError = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        config([
            'bpm.auth.identity_provider' => 'google', 'bpm.auth.google.client_id' => self::CLIENT_ID, 'bpm.auth.google.allowed_domains' => [self::DOMAIN],
            'bpm.auth.entra.tenant_id' => null, 'bpm.auth.entra.audiences' => [],
        ]);
        $this->privateKey = (string) file_get_contents(base_path('tests/Fixtures/entra-test-private-key.pem'));
        $this->users = [
            '1001' => $this->person('1001', 'ana', 'Ana Souza', 'Compras', '9001'),
            '1002' => $this->person('1002', 'bruno', 'Bruno Lima', 'Compras', '9002', 'ana'),
            '1003' => $this->person('1003', 'carla', 'Carla Dias', 'Financeiro', '9003'),
        ];
        $this->groups = [
            'grp-compras' => ['email' => 'compras@'.self::DOMAIN, 'name' => 'Compras', 'members' => ['1001', '1002']],
            'grp-fin' => ['email' => 'financeiro@'.self::DOMAIN, 'name' => 'Financeiro', 'members' => ['1003']],
        ];
        $this->fakeGoogle();
    }

    /** @return array<string,mixed> */
    private function person(string $id, string $local, string $name, string $dept, string $matricula, ?string $manager = null, bool $suspended = false): array
    {
        return [
            'id' => $id, 'primaryEmail' => $local.'@'.self::DOMAIN, 'name' => ['fullName' => $name], 'suspended' => $suspended, 'archived' => false,
            'organizations' => [['department' => $dept, 'primary' => true]], 'externalIds' => [['type' => 'organization', 'value' => $matricula]],
            'relations' => $manager ? [['type' => 'manager', 'value' => $manager.'@'.self::DOMAIN]] : [],
        ];
    }

    private function fakeGoogle(): void
    {
        $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey));
        Http::fake(function (Request $request) use ($b64, $details) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return $this->tokenError ? Http::response(['error' => $this->tokenError, 'error_description' => 'x'], 400) : Http::response(['access_token' => 'tok-sa', 'expires_in' => 3600]);
            }
            if (str_contains($url, 'www.googleapis.com/oauth2/v3/certs')) {
                return Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'g-kid-1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])]]]);
            }
            if (str_contains($url, 'admin.googleapis.com')) {
                $this->apiCalls[] = $path;
                if (preg_match('#/directory/v1/users$#', $path)) {
                    return Http::response(['users' => array_values($this->users)]);
                }
                if (preg_match('#/directory/v1/groups$#', $path)) {
                    return Http::response(['groups' => array_values(array_map(fn ($id, $g) => ['id' => $id, 'email' => $g['email'], 'name' => $g['name']], array_keys($this->groups), $this->groups))]);
                }
                if (preg_match('#/directory/v1/groups/([^/]+)/members$#', $path, $m)) {
                    $g = $this->groups[$this->groupId(urldecode($m[1]))] ?? null;

                    return $g ? Http::response(['members' => array_map(fn ($uid) => ['id' => $uid, 'email' => $this->users[$uid]['primaryEmail'] ?? 'x@x', 'type' => 'USER', 'status' => 'ACTIVE'], $g['members'])]) : Http::response(['error' => ['message' => 'Resource Not Found: groupKey']], 404);
                }
                if (preg_match('#/directory/v1/groups/([^/]+)$#', $path, $m)) {
                    $id = $this->groupId(urldecode($m[1]));

                    return $id ? Http::response(['id' => $id, 'email' => $this->groups[$id]['email'], 'name' => $this->groups[$id]['name']]) : Http::response(['error' => ['message' => 'Resource Not Found: groupKey']], 404);
                }
            }

            return Http::response([], 404);
        });
    }

    private function groupId(string $key): ?string
    {
        foreach ($this->groups as $id => $g) {
            if ($key === $id || mb_strtolower($key) === $g['email']) {
                return $id;
            }
        }

        return null;
    }

    private function admin(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer dev:admin');
    }

    /** @param array<string,mixed> $over */
    private function configure(array $over = []): void
    {
        $json = json_encode(['type' => 'service_account', 'project_id' => 'bpm-proj', 'private_key_id' => 'kid1', 'private_key' => $this->privateKey, 'client_email' => 'bpm-sync@bpm-proj.iam.gserviceaccount.com', 'client_id' => '123456789012345678901']);
        $this->admin()->putJson('/api/v1/admin/settings/google/directory', array_replace([
            'enabled' => true, 'adminEmail' => 'admin@'.self::DOMAIN, 'serviceAccountJson' => $json, 'scope' => 'groups',
            'groups' => [['id' => 'compras@'.self::DOMAIN, 'name' => 'Compras'], ['id' => 'grp-fin']],
        ], $over))->assertOk();
    }

    private function sync(string $mode = 'full'): DirectorySyncRun
    {
        $id = $this->admin()->postJson('/api/v1/admin/google/sync/'.($mode === 'preview' ? 'preview' : 'run'))->assertStatus(202)->json('id');
        app(GoogleDirectorySyncService::class)->execute($id);

        return DirectorySyncRun::findOrFail($id);
    }

    private function mapGroup(string $groupId, array $roles = [], ?string $raia = null, bool $privileged = false, ?string $why = null): void
    {
        $this->admin()->postJson('/api/v1/admin/google/mappings', array_filter([
            'entraGroupId' => $groupId, 'entraGroupName' => $groupId, 'tmsaRoles' => $roles, 'tmsaGroupKey' => $raia, 'privileged' => $privileged, 'justification' => $why,
        ], fn ($v) => $v !== null && $v !== []))->assertCreated();
    }

    private function google(string $id): User
    {
        return User::where('auth_source', 'google')->where('idp_subject', $id)->firstOrFail();
    }

    // ---------------------------------------------------------------- configuração

    public function test_service_account_key_is_write_only_and_validated(): void
    {
        $this->admin()->putJson('/api/v1/admin/settings/google/directory', ['serviceAccountJson' => '{"type":"authorized_user"}'])->assertStatus(422)->assertJsonValidationErrors(['serviceAccountJson']);
        $this->admin()->putJson('/api/v1/admin/settings/google/directory', ['serviceAccountJson' => json_encode(['type' => 'service_account', 'client_email' => 'x@proj.iam.gserviceaccount.com', 'private_key' => 'lixo', 'client_id' => '1'])])->assertStatus(422);
        $this->configure();
        $res = $this->admin()->getJson('/api/v1/admin/settings/google/directory')->assertOk()
            ->assertJsonPath('value.serviceAccount.clientEmail', 'bpm-sync@bpm-proj.iam.gserviceaccount.com')
            ->assertJsonPath('value.serviceAccount.clientId', '123456789012345678901')->assertJsonPath('value.credential.configured', true);
        $this->assertStringNotContainsString('PRIVATE KEY', $res->getContent());
        $this->assertStringNotContainsString('credentialRef', $res->getContent());
        $this->assertCount(3, $res->json('value.scopes'));
        foreach ($res->json('value.scopes') as $scope) {
            $this->assertStringEndsWith('.readonly', $scope, 'somente leitura');
        }
        $this->assertTrue(AuditEvent::where('action', 'settings.secret_updated')->exists());
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode(AuditEvent::all()->toArray()));
    }

    public function test_all_directory_scope_needs_explicit_confirmation_and_fictitious_groups_are_refused_for_real(): void
    {
        $this->configure();
        $this->admin()->putJson('/api/v1/admin/settings/google/directory', ['scope' => 'all'])->assertStatus(422)->assertJsonValidationErrors(['scope']);
        $this->admin()->putJson('/api/v1/admin/settings/google/directory', ['scope' => 'all', 'confirmAllDirectory' => true])->assertOk();
        $this->admin()->putJson('/api/v1/admin/settings/google/directory', ['scope' => 'groups', 'groups' => [['id' => 'gmock-ti']]])->assertStatus(422)->assertJsonValidationErrors(['groups']);
    }

    public function test_connection_test_reports_each_scope_and_explains_a_missing_delegation(): void
    {
        $this->configure();
        $this->admin()->postJson('/api/v1/admin/settings/google/directory/test')->assertOk()->assertJsonPath('lastValidation.code', 'connection_ok')->assertJsonPath('lastValidation.ok', true);
        $this->assertContains('/admin/directory/v1/users', $this->apiCalls);

        // o access token fica em cache por ~50 min: sem limpar, a falha da delegação só apareceria na renovação
        $this->tokenError = 'unauthorized_client';
        Cache::flush();
        $this->admin()->postJson('/api/v1/admin/settings/google/directory/test')->assertOk()->assertJsonPath('lastValidation.code', 'delegation_missing')->assertJsonPath('lastValidation.ok', false);
        $this->tokenError = 'invalid_grant';
        Cache::flush();
        $this->admin()->postJson('/api/v1/admin/settings/google/directory/test')->assertOk()->assertJsonPath('lastValidation.code', 'admin_invalid');
    }

    public function test_incomplete_configuration_cannot_be_tested_or_run(): void
    {
        $this->admin()->postJson('/api/v1/admin/settings/google/directory/test')->assertStatus(422);
        $this->admin()->postJson('/api/v1/admin/google/sync/run')->assertStatus(409)->assertJsonPath('code', 'sync_disabled');
    }

    // ---------------------------------------------------------------- importação

    public function test_preview_plans_changes_without_writing_anything(): void
    {
        $this->configure();
        $run = $this->sync('preview');
        $this->assertSame('completed', $run->status);
        $this->assertSame(3, $run->totals['created']);
        $this->assertNotEmpty($run->plan['changes']);
        $this->assertSame(0, User::where('auth_source', 'google')->count());
        $this->assertSame(0, DirectoryGroup::count());
    }

    public function test_full_run_imports_users_groups_and_memberships_with_stable_google_ids(): void
    {
        $this->configure();
        $run = $this->sync();
        $this->assertSame('completed', $run->status, (string) $run->error_message);
        $this->assertSame(3, $run->totals['created']);
        $this->assertSame(2, $run->totals['groups']);
        $this->assertSame(3, $run->totals['memberships_added']);

        $ana = $this->google('1001');
        $this->assertSame('ana@'.self::DOMAIN, $ana->email);
        $this->assertSame('Compras', $ana->department);
        $this->assertSame('9001', $ana->registration_number);
        $this->assertTrue($ana->is_active);
        $this->assertSame(self::DOMAIN, $ana->idp_tenant);
        $this->assertSame(['Bpm.Initiator', 'Bpm.TaskWorker'], $ana->manual_roles, 'só papéis padrão: grupo importado não concede nada sem mapeamento');
        $this->assertSame($ana->id, $this->google('1002')->manager_user_id, 'gestor resolvido pelo e-mail dentro do Google');
        $this->assertSame(3, DirectoryMembership::whereNull('removed_at')->count());
        $this->assertTrue(AuditEvent::where('action', 'directory.user_created')->exists());
        $this->assertSame(true, $run->cursor_advanced);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->configure();
        $this->sync();
        $again = $this->sync();
        $this->assertSame('completed', $again->status);
        $this->assertSame(0, $again->totals['created']);
        $this->assertSame(0, $again->totals['memberships_added']);
        $this->assertSame(3, $again->totals['unchanged']);
        $this->assertSame(3, User::where('auth_source', 'google')->count());
    }

    public function test_groups_grant_access_only_through_explicit_mappings_and_follow_membership(): void
    {
        $this->configure();
        $this->mapGroup('grp-compras', ['Bpm.Reporter'], 'CQ');
        $this->sync();
        $this->assertContains('Bpm.Reporter', $this->google('1001')->roles);
        $this->assertContains('CQ', $this->google('1001')->groups);
        $this->assertNotContains('Bpm.Reporter', $this->google('1003')->roles, 'o grupo Financeiro não tem mapeamento');

        // saiu do grupo no Google: perde o acesso na próxima rodada
        $this->groups['grp-compras']['members'] = ['1001'];
        $run = $this->sync();
        $this->assertSame(1, $run->totals['memberships_removed']);
        $this->assertNotContains('Bpm.Reporter', $this->google('1002')->roles);
        $this->assertNotContains('CQ', $this->google('1002')->groups);
        $this->assertContains('Bpm.Reporter', $this->google('1001')->roles);
    }

    public function test_privileged_roles_need_the_privileged_flag_and_a_justification(): void
    {
        $this->configure();
        $this->admin()->postJson('/api/v1/admin/google/mappings', ['entraGroupId' => 'grp-compras', 'tmsaRoles' => ['Bpm.Admin']])->assertStatus(422)->assertJsonValidationErrors(['privileged']);
        $this->mapGroup('grp-compras', ['Bpm.Admin'], null, true, 'Administradores da plataforma');
        $this->sync();
        $this->assertContains('Bpm.Admin', $this->google('1001')->roles);
    }

    public function test_mappings_are_listed_per_provider(): void
    {
        DirectoryRoleMapping::create(['entra_group_id' => '11111111-2222-3333-4444-555555555555', 'entra_group_name' => 'Entra', 'tmsa_roles' => ['Bpm.Reporter'], 'enabled' => true]);
        $this->mapGroup('grp-compras', ['Bpm.Reporter']);
        $this->admin()->getJson('/api/v1/admin/google/mappings')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.entraGroupId', 'grp-compras');
        $this->admin()->postJson('/api/v1/admin/google/mappings', ['entraGroupId' => 'x', 'tmsaRoles' => ['Bpm.Reporter']])->assertStatus(422);
    }

    public function test_scope_groups_only_imports_members_of_the_selected_groups(): void
    {
        $this->configure(['groups' => [['id' => 'grp-compras']]]);
        $run = $this->sync();
        $this->assertSame(2, $run->totals['created']);
        $this->assertSame(0, User::where('auth_source', 'google')->where('idp_subject', '1003')->count());
        $this->assertSame(1, $run->totals['groups']);
    }

    public function test_scope_all_imports_the_whole_domain_and_lists_all_groups(): void
    {
        $this->configure(['scope' => 'all', 'confirmAllDirectory' => true]);
        $run = $this->sync();
        $this->assertSame(3, $run->totals['created']);
        $this->admin()->getJson('/api/v1/admin/google/groups')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_an_account_registered_by_the_admin_is_activated_with_the_google_id_not_duplicated(): void
    {
        $this->artisan('bpm:google-user', ['email' => 'ana@'.self::DOMAIN, '--name' => 'Ana cadastro'])->assertSuccessful();
        $pending = User::where('email', 'ana@'.self::DOMAIN)->firstOrFail();
        $this->configure();
        $this->sync();
        $this->assertSame(1, User::where('email', 'ana@'.self::DOMAIN)->count());
        $this->assertSame('1001', $pending->fresh()->idp_subject);
        $this->assertSame(2, User::where('auth_source', 'google')->whereNotNull('idp_subject')->where('idp_subject', '!=', '1001')->count());
    }

    public function test_an_email_owned_by_another_source_is_never_merged(): void
    {
        User::create(['name' => 'Ana local', 'email' => 'ana@'.self::DOMAIN, 'username' => 'ana.local', 'auth_source' => 'local', 'is_active' => true, 'roles' => ['Bpm.Admin']]);
        $this->configure();
        $run = $this->sync();
        $this->assertSame('partial', $run->status);
        $this->assertSame('email_in_use', $run->errors[0]['code']);
        $this->assertSame(2, $run->totals['created']);
        $this->assertSame('local', User::where('username', 'ana.local')->firstOrFail()->auth_source);
    }

    public function test_suspended_and_deleted_people_are_deactivated_but_never_erased(): void
    {
        $this->configure();
        $this->sync();
        $this->users['1002']['suspended'] = true;
        unset($this->users['1003']);
        $this->groups['grp-fin']['members'] = [];
        $run = $this->sync();
        $this->assertSame('completed', $run->status);
        $this->assertSame(2, $run->totals['disabled']);
        $bruno = $this->google('1002');
        $this->assertFalse($bruno->is_active);
        $this->assertSame('directory_disabled', $bruno->disabled_reason);
        $this->assertSame('directory_deleted', $this->google('1003')->disabled_reason);
        $this->assertSame(3, User::where('auth_source', 'google')->count(), 'nada é apagado');

        // voltou no Google: a conta reativa
        $this->users['1002']['suspended'] = false;
        $this->sync();
        $this->assertTrue($this->google('1002')->fresh()->is_active);
    }

    public function test_mass_removal_is_blocked_on_every_round_and_nothing_is_deactivated(): void
    {
        $this->users = [];
        for ($i = 1; $i <= 14; $i++) {
            $this->users[(string) (2000 + $i)] = $this->person((string) (2000 + $i), 'p'.$i, 'Pessoa '.$i, 'X', (string) $i);
        }
        $this->groups = ['grp-compras' => ['email' => 'compras@'.self::DOMAIN, 'name' => 'Compras', 'members' => array_keys($this->users)]];
        $this->configure(['groups' => [['id' => 'grp-compras']]]);
        $this->sync();
        $this->assertSame(14, User::where('auth_source', 'google')->where('is_active', true)->count());

        // 12 de 14 somem do Google (85%): acima da trava
        foreach (range(1, 12) as $i) {
            unset($this->users[(string) (2000 + $i)]);
        }
        $this->groups['grp-compras']['members'] = ['2013', '2014'];
        $run = $this->sync();
        $this->assertSame('blocked', $run->status);
        $this->assertSame('removal_threshold', $run->error_code);
        $this->assertSame(0, $run->totals['disabled']);
        $this->assertSame(14, User::where('auth_source', 'google')->where('is_active', true)->count());
        $this->assertFalse($run->cursor_advanced);
        $this->assertTrue(AuditEvent::where('action', 'directory.sync_blocked')->exists());
    }

    public function test_an_empty_directory_from_google_is_blocked_instead_of_deactivating_everyone(): void
    {
        $this->configure();
        $this->sync();
        $this->users = [];
        $this->groups['grp-compras']['members'] = [];
        $this->groups['grp-fin']['members'] = [];
        $run = $this->sync();
        $this->assertSame('blocked', $run->status);
        $this->assertSame(3, User::where('auth_source', 'google')->where('is_active', true)->count());
    }

    public function test_a_failed_read_writes_nothing_and_explains_the_cause(): void
    {
        $this->configure();
        $this->tokenError = 'unauthorized_client';
        $run = $this->sync();
        $this->assertSame('failed', $run->status);
        $this->assertSame('delegation_missing', $run->error_code);
        $this->assertSame(0, User::where('auth_source', 'google')->count());
        $this->assertNotNull($this->admin()->getJson('/api/v1/admin/google/sync/runs/'.$run->id)->assertOk()->json('explain.action'));
    }

    public function test_a_missing_selected_group_is_a_per_record_error_not_a_failure(): void
    {
        $this->configure(['groups' => [['id' => 'grp-compras'], ['id' => 'grupo-que-nao-existe']]]);
        $run = $this->sync();
        $this->assertSame('partial', $run->status);
        $this->assertSame('group_not_found', $run->errors[0]['code']);
        $this->assertSame(2, $run->totals['created']);
    }

    public function test_run_history_and_overview(): void
    {
        $this->configure();
        $this->sync();
        $res = $this->admin()->getJson('/api/v1/admin/google/sync/runs')->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame(3, $res->json('overview.counts.users'));
        $this->assertNotNull($res->json('overview.lastSuccessAt'));
        $this->assertNotContains('log', array_keys($res->json('data.0')), 'o log completo só vem no detalhe da execução');
    }

    public function test_scheduler_only_runs_for_the_google_provider_and_when_due(): void
    {
        $this->configure(['scheduleMinutes' => 60]);
        $svc = app(GoogleDirectorySyncService::class);
        $first = $svc->runIfDue();
        $this->assertNotNull($first);
        $this->assertNull($svc->runIfDue(), 'já há uma execução ativa');
        config(['bpm.auth.identity_provider' => 'entra']);
        DirectorySyncRun::query()->delete();
        $this->assertNull($svc->runIfDue(), 'com outro provedor não importa');
    }

    public function test_routes_do_not_exist_while_the_provider_is_not_google(): void
    {
        $this->configure();
        config(['bpm.auth.identity_provider' => 'entra']);
        foreach (['sync/runs', 'groups', 'mappings'] as $path) {
            $this->admin()->getJson('/api/v1/admin/google/'.$path)->assertNotFound();
        }
        // a tela de configuração segue aberta para preparar a troca
        $this->admin()->getJson('/api/v1/admin/settings/google/directory')->assertOk();
    }

    public function test_only_settings_managers_can_use_it(): void
    {
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer dev:cq')->postJson('/api/v1/admin/google/sync/preview')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer dev:cq')->putJson('/api/v1/admin/settings/google/directory', ['enabled' => true])->assertForbidden();
    }

    public function test_the_mock_directory_imports_fictitious_people_outside_production(): void
    {
        $this->admin()->putJson('/api/v1/admin/settings/google/directory', ['enabled' => true, 'transport' => 'mock', 'scope' => 'all', 'confirmAllDirectory' => true])->assertOk();
        $run = $this->sync();
        $this->assertSame('completed', $run->status, (string) $run->error_message);
        $this->assertSame('gmock', $run->transport);
        $this->assertSame(9, $run->totals['created'], 'a pessoa suspensa não é importada com includeSuspended desligado');
        $this->assertSame(1, $run->totals['excluded']);
        $this->assertSame(0, User::where('auth_source', 'google')->where('email', 'like', '%@'.self::DOMAIN)->count());
    }

    public function test_an_imported_person_can_log_in_with_google_and_gets_the_mapped_access(): void
    {
        $this->configure();
        $this->mapGroup('grp-compras', ['Bpm.Reporter'], 'CQ');
        $this->sync();

        $token = JWT::encode(['iss' => 'https://accounts.google.com', 'aud' => self::CLIENT_ID, 'sub' => '1001', 'email' => 'ana@'.self::DOMAIN, 'email_verified' => true, 'hd' => self::DOMAIN,
            'name' => 'Ana Souza', 'iat' => time(), 'nbf' => time() - 5, 'exp' => time() + 3600], $this->privateKey, 'RS256', 'g-kid-1');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $response = $this->postJson('/api/v1/auth/google/login', ['credential' => $token])->assertOk();
        $session = (string) $response->getCookie('bpm_local_session', false)?->getValue();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withHeader('Authorization', 'Bearer '.$session)->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('name', 'Ana Souza')->assertJsonPath('area', 'Compras')->assertJsonPath('groups.0.key', 'CQ');
        $this->assertSame(1, User::where('auth_source', 'google')->where('email', 'ana@'.self::DOMAIN)->count(), 'o login usa a conta importada, não cria outra');
    }
}
