<?php

namespace Tests\Feature;

use App\Auth\AuthMethods;
use App\Auth\GoogleAuthConfig;
use App\Models\AppSetting;
use App\Models\AuditEvent;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Configurações → Autenticação (ADR-0039): a organização escolhe Entra ID, Google Workspace ou nenhum, pela tela. */
class AuthProviderSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = '123456789012-abcdefghij.apps.googleusercontent.com';

    private const DOMAIN = 'tmsa.example';

    private string $privateKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        // ambiente sem nenhum provedor configurado: tudo vem da tela
        config([
            'bpm.auth.identity_provider' => 'entra',
            'bpm.auth.google.client_id' => null,
            'bpm.auth.google.allowed_domains' => [],
            'bpm.auth.entra.tenant_id' => null,
            'bpm.auth.entra.audiences' => [],
        ]);
        $this->privateKey = (string) file_get_contents(base_path('tests/Fixtures/entra-test-private-key.pem'));
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey));
        $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        Http::fake([
            'accounts.google.com/.well-known/*' => Http::response(['issuer' => 'https://accounts.google.com', 'jwks_uri' => 'https://www.googleapis.com/oauth2/v3/certs', 'id_token_signing_alg_values_supported' => ['RS256']]),
            'www.googleapis.com/*' => Http::response(['keys' => [['kty' => 'RSA', 'kid' => 'g-kid-1', 'use' => 'sig', 'alg' => 'RS256', 'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e'])]]]),
        ]);
    }

    /** @param array<string,mixed> $override */
    private function idToken(array $override = []): string
    {
        return JWT::encode(array_merge([
            'iss' => 'https://accounts.google.com', 'aud' => self::CLIENT_ID, 'sub' => '110248495921238986420', 'email' => 'ana@'.self::DOMAIN,
            'email_verified' => true, 'hd' => self::DOMAIN, 'name' => 'Ana Google', 'iat' => time(), 'nbf' => time() - 5, 'exp' => time() + 3600,
        ], $override), $this->privateKey, 'RS256', 'g-kid-1');
    }

    /** Administração como visitante de demonstração (origem demo: não perde acesso ao trocar de provedor). */
    private function admin(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer dev:admin');
    }

    private function configureAndActivateGoogle(): void
    {
        $this->admin()->putJson('/api/v1/admin/settings/google/auth', ['clientId' => self::CLIENT_ID, 'allowedDomains' => [self::DOMAIN]])->assertOk();
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/validate')->assertOk()->assertJsonPath('lastValidation.code', 'discovery_ok');
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/token-test', ['credential' => $this->idToken()])->assertOk()->assertJsonPath('lastValidation.code', 'token_ok');
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/activate')->assertOk();
    }

    public function test_no_provider_is_chosen_at_first_and_the_environment_default_applies(): void
    {
        $this->admin()->getJson('/api/v1/admin/settings/identity/provider')->assertOk()->assertJsonPath('value.provider', '')->assertJsonPath('status', 'incomplete');
        $this->assertFalse(AuthMethods::providerChosen());
        $this->assertSame('entra', AuthMethods::identityProvider());
    }

    public function test_google_cannot_be_chosen_before_it_is_validated_and_activated(): void
    {
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertStatus(409)->assertJsonPath('code', 'provider_not_ready');
        $this->admin()->putJson('/api/v1/admin/settings/google/auth', ['clientId' => self::CLIENT_ID, 'allowedDomains' => [self::DOMAIN]])->assertOk()->assertJsonPath('status', 'test_pending');
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/activate')->assertStatus(409)->assertJsonPath('code', 'validation_required');
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertStatus(409);
        $this->assertSame('entra', AuthMethods::identityProvider());
    }

    public function test_entra_cannot_be_chosen_without_a_working_entra_configuration(): void
    {
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'entra'])->assertStatus(409)->assertJsonPath('code', 'provider_not_ready');
    }

    public function test_google_settings_are_validated_server_side(): void
    {
        $this->admin()->putJson('/api/v1/admin/settings/google/auth', ['clientId' => 'qualquer-coisa', 'allowedDomains' => ['gmail', 'ok.example']])
            ->assertStatus(422)->assertJsonValidationErrors(['clientId', 'allowedDomains']);
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/validate')->assertStatus(422);
    }

    public function test_a_bad_login_test_never_activates_and_the_token_is_not_stored(): void
    {
        $this->admin()->putJson('/api/v1/admin/settings/google/auth', ['clientId' => self::CLIENT_ID, 'allowedDomains' => [self::DOMAIN]])->assertOk();
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/validate')->assertOk();
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/token-test', ['credential' => $this->idToken(['aud' => 'outro.apps.googleusercontent.com'])])
            ->assertOk()->assertJsonPath('lastValidation.code', 'audience_mismatch')->assertJsonPath('status', 'error');
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/activate')->assertStatus(409);
        $stored = json_encode(AppSetting::all()->toArray()).json_encode(AuditEvent::all()->toArray());
        $this->assertStringNotContainsString($this->idToken(['aud' => 'outro.apps.googleusercontent.com']), $stored);
    }

    public function test_editing_the_settings_requires_a_new_validation(): void
    {
        $this->configureAndActivateGoogle();
        $this->admin()->putJson('/api/v1/admin/settings/google/auth', ['allowedDomains' => [self::DOMAIN, 'filial.example']])->assertOk()->assertJsonPath('activatedAt', null);
        $this->assertFalse(GoogleAuthConfig::ready(), 'sem ativação vale o ambiente (vazio aqui)');
    }

    public function test_choosing_google_switches_login_for_the_whole_organization_without_touching_env(): void
    {
        $this->configureAndActivateGoogle();
        $this->getJson('/api/v1/public/auth-config')->assertJsonPath('provider', 'entra')->assertJsonPath('methods.google', false);

        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertOk()->assertJsonPath('value.provider', 'google')->assertJsonPath('status', 'configured');
        $this->getJson('/api/v1/public/auth-config')->assertOk()
            ->assertJsonPath('provider', 'google')->assertJsonPath('methods.google', true)->assertJsonPath('methods.entra', false)
            ->assertJsonPath('google.clientId', self::CLIENT_ID)->assertJsonPath('google.hostedDomain', self::DOMAIN)->assertJsonPath('entra', null);
        $this->assertTrue(AuditEvent::where('action', 'identity.provider_changed')->exists());

        // o login Google usa a configuração da tela
        $this->artisan('bpm:google-user', ['email' => 'ana@'.self::DOMAIN])->assertSuccessful();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->postJson('/api/v1/auth/google/login', ['credential' => $this->idToken()])->assertOk();
    }

    public function test_the_provider_in_use_cannot_have_its_configuration_edited_or_deactivated(): void
    {
        $this->configureAndActivateGoogle();
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertOk();
        $this->admin()->putJson('/api/v1/admin/settings/google/auth', ['allowedDomains' => ['outro.example']])->assertStatus(409)->assertJsonPath('code', 'provider_in_use');
        $this->admin()->postJson('/api/v1/admin/settings/google/auth/deactivate')->assertStatus(409)->assertJsonPath('code', 'provider_in_use');
    }

    public function test_none_leaves_only_local_and_superadmin(): void
    {
        $this->configureAndActivateGoogle();
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertOk();
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'none'])->assertOk();
        $this->getJson('/api/v1/public/auth-config')->assertJsonPath('provider', 'none')->assertJsonPath('methods.google', false)->assertJsonPath('methods.entra', false)->assertJsonPath('methods.local', true);
        $this->postJson('/api/v1/auth/google/login', ['credential' => $this->idToken()])->assertNotFound();
    }

    public function test_back_to_entra_when_entra_is_configured(): void
    {
        $this->configureAndActivateGoogle();
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertOk();
        config(['bpm.auth.entra.tenant_id' => 'tid', 'bpm.auth.entra.audiences' => ['api://bpm']]);
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'entra'])->assertOk();
        $this->getJson('/api/v1/public/auth-config')->assertJsonPath('provider', 'entra')->assertJsonPath('methods.entra', true)->assertJsonPath('google', null);
    }

    public function test_the_admin_switching_from_entra_to_google_keeps_access_through_a_registered_google_account(): void
    {
        $this->configureAndActivateGoogle();
        $actor = User::create(['name' => 'Adm Entra', 'email' => 'adm@'.self::DOMAIN, 'auth_source' => 'entra', 'entra_oid' => 'o1', 'entra_tid' => 't1', 'is_active' => true,
            'roles' => ['Bpm.Admin'], 'manual_roles' => ['Bpm.Admin'], 'token_roles' => [], 'directory_roles' => [], 'token_groups' => [], 'directory_groups' => []]);
        $actor->recomputeEffectiveAccess();
        $actor->save();

        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'api')->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertOk();
        $copy = User::where('auth_source', 'google')->where('email', 'adm@'.self::DOMAIN)->firstOrFail();
        $this->assertContains('Bpm.Admin', $copy->roles);
        $this->assertNull($copy->idp_subject, 'vincula ao sub só no primeiro login');
    }

    public function test_an_admin_outside_the_allowed_domains_is_not_locked_out_by_the_switch(): void
    {
        $this->configureAndActivateGoogle();
        $actor = User::create(['name' => 'Adm Entra', 'email' => 'adm@outro.example', 'auth_source' => 'entra', 'entra_oid' => 'o1', 'entra_tid' => 't1', 'is_active' => true,
            'roles' => ['Bpm.Admin'], 'manual_roles' => ['Bpm.Admin'], 'token_roles' => [], 'directory_roles' => [], 'token_groups' => [], 'directory_groups' => []]);
        $actor->recomputeEffectiveAccess();
        $actor->save();

        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'api')->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertStatus(409)->assertJsonPath('code', 'actor_would_lose_access');
        $this->assertSame('entra', AuthMethods::identityProvider());
    }

    public function test_leaving_google_while_logged_in_by_google_needs_an_explicit_confirmation(): void
    {
        $this->configureAndActivateGoogle();
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertOk();
        config(['bpm.auth.entra.tenant_id' => 'tid', 'bpm.auth.entra.audiences' => ['api://bpm']]);
        $actor = User::create(['name' => 'Adm Google', 'email' => 'adm@'.self::DOMAIN, 'auth_source' => 'google', 'idp_subject' => 's1', 'idp_tenant' => self::DOMAIN, 'is_active' => true,
            'roles' => ['Bpm.Admin'], 'manual_roles' => ['Bpm.Admin'], 'token_roles' => [], 'directory_roles' => [], 'token_groups' => [], 'directory_groups' => []]);
        $actor->recomputeEffectiveAccess();
        $actor->save();

        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'api')->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'entra'])->assertStatus(409)->assertJsonPath('code', 'lockout_confirmation_required');
        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'api')->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'entra', 'acknowledgeLockout' => true])->assertOk();
    }

    public function test_both_providers_settings_stay_reachable_but_only_admins_can_use_them(): void
    {
        $this->configureAndActivateGoogle();
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'google'])->assertOk();
        // com o Google em uso, a tela do Entra continua acessível (é de onde se prepara a volta)...
        foreach (['entra/auth', 'entra/directory-sync', 'identity/provider', 'google/auth'] as $slug) {
            $this->admin()->getJson('/api/v1/admin/settings/'.$slug)->assertOk();
        }
        // ...mas a importação do Entra (operação) não existe enquanto o provedor é o Google
        $this->admin()->getJson('/api/v1/admin/entra/groups')->assertNotFound();
        // e sem settings.manage nada disso abre
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer dev:cq')->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'none'])->assertForbidden();
    }

    public function test_environment_variable_stays_as_the_default_until_the_screen_chooses(): void
    {
        config(['bpm.auth.identity_provider' => 'google', 'bpm.auth.google.client_id' => self::CLIENT_ID, 'bpm.auth.google.allowed_domains' => [self::DOMAIN]]);
        $this->assertSame('google', AuthMethods::identityProvider());
        $this->admin()->putJson('/api/v1/admin/settings/identity/provider', ['provider' => 'none'])->assertOk();
        $this->assertSame('none', AuthMethods::identityProvider(), 'a escolha da tela vence o ambiente');
    }
}
