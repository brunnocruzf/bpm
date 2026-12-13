<?php

namespace Tests\Feature;

use App\Auth\AuthMethods;
use App\Models\AuditEvent;
use App\Models\AuthSession;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Login Google Workspace (ADR-0033): provedor único por instância, ID token trocado por sessão opaca do BPM. */
class GoogleLoginTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = '123456-bpm.apps.googleusercontent.com';

    private const DOMAIN = 'tmsa.example';

    private string $privateKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'bpm.auth.driver' => 'entra',
            'bpm.auth.identity_provider' => 'google',
            'bpm.auth.google.client_id' => self::CLIENT_ID,
            'bpm.auth.google.allowed_domains' => [self::DOMAIN],
            'bpm.auth.google.auto_provision' => false,
            'bpm.auth.entra.tenant_id' => null,
            'bpm.auth.entra.audiences' => [],
        ]);
        // chave RSA exclusiva de teste (a mesma fixture da suíte do Entra): sem valor fora da suíte
        $this->privateKey = (string) file_get_contents(base_path('tests/Fixtures/entra-test-private-key.pem'));
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey));
        $b64 = fn ($v) => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        Http::fake(['www.googleapis.com/*' => Http::response(['keys' => [[
            'kty' => 'RSA', 'kid' => 'g-kid-1', 'use' => 'sig', 'alg' => 'RS256',
            'n' => $b64($details['rsa']['n']), 'e' => $b64($details['rsa']['e']),
        ]]])]);
    }

    /** @param array<string,mixed> $override */
    private function idToken(array $override = [], ?string $key = null): string
    {
        $claims = array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::CLIENT_ID,
            'sub' => '110248495921238986420',
            'email' => 'ana@'.self::DOMAIN,
            'email_verified' => true,
            'hd' => self::DOMAIN,
            'name' => 'Ana Google',
            'iat' => time(), 'nbf' => time() - 5, 'exp' => time() + 3600,
        ], $override);

        return JWT::encode($claims, $key ?? $this->privateKey, 'RS256', 'g-kid-1');
    }

    private function provision(string $email = 'ana@'.self::DOMAIN): User
    {
        $this->artisan('bpm:google-user', ['email' => $email, '--name' => 'Ana'])->assertSuccessful();

        return User::where('email', $email)->firstOrFail();
    }

    private function login(string $credential)
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->postJson('/api/v1/auth/google/login', ['credential' => $credential]);
    }

    private function sessionToken($response): string
    {
        return (string) $response->getCookie('bpm_local_session', false)?->getValue();
    }

    private function me(string $sessionToken)
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeader('Authorization', 'Bearer '.$sessionToken)->getJson('/api/v1/me');
    }

    public function test_auth_config_exposes_a_single_corporate_provider(): void
    {
        $json = $this->getJson('/api/v1/public/auth-config')->assertOk()
            ->assertJsonPath('provider', 'google')
            ->assertJsonPath('methods.google', true)
            ->assertJsonPath('methods.entra', false)
            ->assertJsonPath('google.clientId', self::CLIENT_ID)
            ->assertJsonPath('google.hostedDomain', self::DOMAIN)
            ->assertJsonPath('entra', null)
            ->json();
        $this->assertArrayNotHasKey('allowedDomains', $json['google']);
    }

    public function test_default_provider_is_entra_and_google_is_off(): void
    {
        config(['bpm.auth.identity_provider' => 'entra']);
        $this->getJson('/api/v1/public/auth-config')->assertOk()
            ->assertJsonPath('provider', 'entra')->assertJsonPath('methods.google', false)->assertJsonPath('google', null);
        $this->postJson('/api/v1/auth/google/login', ['credential' => $this->idToken()])->assertNotFound();
    }

    public function test_unknown_provider_fails_closed(): void
    {
        config(['bpm.auth.identity_provider' => 'okta']);
        $this->assertSame('none', AuthMethods::identityProvider());
        $this->getJson('/api/v1/public/auth-config')->assertOk()
            ->assertJsonPath('provider', 'none')->assertJsonPath('methods.google', false)->assertJsonPath('methods.entra', false)->assertJsonPath('methods.local', true);
    }

    public function test_boot_refuses_google_without_allowed_domains(): void
    {
        config(['bpm.auth.google.allowed_domains' => []]);
        $this->expectExceptionMessage('BPM_GOOGLE_ALLOWED_DOMAINS');
        AuthMethods::assertSafeConfiguration();
    }

    public function test_provisioned_account_logs_in_and_gets_an_opaque_http_only_session(): void
    {
        $user = $this->provision();
        $response = $this->login($this->idToken())->assertOk()
            ->assertJsonPath('user.name', 'Ana')->assertJsonPath('user.email', 'ana@'.self::DOMAIN)
            ->assertJsonMissingPath('token')->assertHeader('Cache-Control');
        $cookie = $response->getCookie('bpm_local_session', false);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertStringStartsWith('bpmg_', $cookie->getValue());
        $this->assertNotNull($response->getCookie('bpm_local_csrf', false));

        $user->refresh();
        $this->assertSame('110248495921238986420', $user->idp_subject);
        $this->assertSame(self::DOMAIN, $user->idp_tenant);
        $this->assertSame('google', AuthSession::firstOrFail()->method);
        $this->assertNotSame($cookie->getValue(), AuthSession::firstOrFail()->token_hash, 'só o hash do token é gravado');

        $this->me($cookie->getValue())->assertOk()->assertJsonPath('name', 'Ana')->assertJsonPath('auth.method', 'google')->assertJsonPath('roles', ['Bpm.Initiator', 'Bpm.TaskWorker']);
        $this->assertTrue(AuditEvent::where('action', 'auth.login')->exists());
    }

    public function test_session_is_bound_to_sub_and_survives_a_changed_email(): void
    {
        $this->provision();
        $this->login($this->idToken())->assertOk();
        $this->login($this->idToken(['email' => 'ana.nova@'.self::DOMAIN]))->assertOk();
        $this->assertSame(1, User::where('auth_source', 'google')->count());
        $this->assertSame('ana.nova@'.self::DOMAIN, User::where('auth_source', 'google')->firstOrFail()->email);
    }

    public function test_unregistered_person_is_refused_with_a_clear_message_and_no_account_is_created(): void
    {
        $this->login($this->idToken())->assertForbidden()->assertJsonPath('code', 'google_account_not_provisioned');
        $this->assertSame(0, User::where('auth_source', 'google')->count());
        $this->assertSame(0, AuthSession::count());
        $this->assertTrue(AuditEvent::where('action', 'auth.login_failed')->exists());
    }

    public function test_auto_provision_creates_the_account_with_default_roles_only(): void
    {
        config(['bpm.auth.google.auto_provision' => true]);
        $response = $this->login($this->idToken())->assertOk();
        $this->me($this->sessionToken($response))->assertOk()->assertJsonPath('roles', ['Bpm.Initiator', 'Bpm.TaskWorker']);
        $this->assertNotContains('Bpm.Admin', User::where('auth_source', 'google')->firstOrFail()->roles);
    }

    public function test_never_merges_into_an_account_from_another_source_by_email(): void
    {
        config(['bpm.auth.google.auto_provision' => true]);
        User::create(['name' => 'Ana Local', 'email' => 'ana@'.self::DOMAIN, 'username' => 'ana.local', 'auth_source' => 'local', 'is_active' => true, 'roles' => ['Bpm.Admin']]);
        $this->login($this->idToken())->assertForbidden()->assertJsonPath('code', 'google_email_in_use');
        $this->assertSame(0, AuthSession::count());
    }

    public function test_disabled_account_is_refused(): void
    {
        $user = $this->provision();
        $user->forceFill(['is_active' => false])->save();
        $this->login($this->idToken())->assertForbidden()->assertJsonPath('code', 'account_inactive');
    }

    public function test_rejects_invalid_id_tokens_with_stable_reasons(): void
    {
        $this->provision();
        $valid = $this->idToken();
        $cases = [
            'audience_mismatch' => $this->idToken(['aud' => 'outro-app.apps.googleusercontent.com']),
            'issuer_mismatch' => $this->idToken(['iss' => 'https://evil.example']),
            'domain_not_allowed' => $this->idToken(['hd' => 'outra.example', 'email' => 'ana@outra.example']),
            'not_workspace_account' => $this->idToken(['hd' => null, 'email' => 'ana@gmail.com']),
            'email_not_verified' => $this->idToken(['email_verified' => false]),
            'token_expired' => $this->idToken(['exp' => time() - 3600, 'nbf' => time() - 7200, 'iat' => time() - 7200]),
            'signature_invalid' => substr($valid, 0, -6).(str_ends_with($valid, 'AAAAAA') ? 'BBBBBB' : 'AAAAAA'),
            'token_malformed' => 'isto-nao-e-um-jwt',
            'no_user_identity' => $this->idToken(['sub' => '']),
        ];
        foreach ($cases as $reason => $token) {
            $this->login($token)->assertUnauthorized()->assertJsonPath('code', 'google_token_invalid')->assertJsonPath('reason', $reason);
        }
        // hd divergente do domínio do e-mail (conta de outro domínio com hd forjado) também é recusado
        $this->login($this->idToken(['email' => 'ana@outra.example']))->assertUnauthorized()->assertJsonPath('reason', 'domain_not_allowed');
        $this->assertSame(0, AuthSession::count());
    }

    public function test_google_id_token_is_not_accepted_as_a_bearer_for_the_api(): void
    {
        $this->provision();
        $this->me($this->idToken())->assertUnauthorized();
    }

    public function test_entra_tokens_are_refused_when_provider_is_google(): void
    {
        config(['bpm.auth.entra.tenant_id' => 'tid', 'bpm.auth.entra.allowed_tenants' => ['tid'], 'bpm.auth.entra.audiences' => ['api://bpm']]);
        $this->me($this->idToken(['aud' => 'api://bpm', 'tid' => 'tid', 'oid' => 'o1', 'scp' => 'access_as_user']))->assertUnauthorized();
        $this->assertSame(0, User::whereNotNull('entra_oid')->count());
    }

    public function test_entra_operation_is_closed_but_settings_stay_open_when_provider_is_google(): void
    {
        $admin = User::create(['name' => 'Adm', 'email' => 'adm@'.self::DOMAIN, 'auth_source' => 'google', 'is_active' => true, 'manual_roles' => ['Bpm.Admin'], 'token_roles' => [], 'directory_roles' => [], 'token_groups' => [], 'directory_groups' => []]);
        $admin->recomputeEffectiveAccess();
        $admin->save();
        $this->login($this->idToken(['email' => 'adm@'.self::DOMAIN, 'sub' => 's-adm']))->assertOk();
        $token = AuthSession::firstOrFail();
        $response = $this->login($this->idToken(['email' => 'adm@'.self::DOMAIN, 'sub' => 's-adm']))->assertOk();
        $cookie = $this->sessionToken($response);
        // as telas de Configurações → Autenticação dos dois provedores seguem abertas (ADR-0039): é delas que se volta ao Entra
        foreach (['entra/auth', 'entra/directory-sync', 'google/auth', 'identity/provider'] as $path) {
            $this->app['auth']->forgetGuards();
            $this->withHeader('Authorization', 'Bearer '.$cookie)->getJson('/api/v1/admin/settings/'.$path)->assertOk();
        }
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$cookie)->getJson('/api/v1/admin/entra/groups')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$cookie)->getJson('/api/v1/admin/settings/branding')->assertOk();
        $this->assertNotNull($token);
    }

    public function test_logout_revokes_the_session(): void
    {
        $this->provision();
        $token = $this->sessionToken($this->login($this->idToken())->assertOk());
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertNotNull(AuthSession::firstOrFail()->revoked_at);
        $this->me($token)->assertUnauthorized();
    }

    public function test_session_expires_after_idle_time_and_is_limited_per_user(): void
    {
        $this->provision();
        $token = $this->sessionToken($this->login($this->idToken())->assertOk());
        $this->travel(31)->minutes();
        $this->me($token)->assertUnauthorized();
        $this->travelBack();
        Cache::flush();

        for ($i = 0; $i < 4; $i++) {
            $this->login($this->idToken())->assertOk();
        }
        $this->assertSame(3, AuthSession::active()->count(), 'no máximo 3 sessões ativas por pessoa');
    }

    public function test_throttles_repeated_failures_from_the_same_ip(): void
    {
        config(['bpm.auth.google.max_attempts' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->login('lixo')->assertUnauthorized();
        }
        $this->login('lixo')->assertStatus(429);
    }

    public function test_cli_refuses_other_providers_and_foreign_domains(): void
    {
        $this->assertSame(1, Artisan::call('bpm:google-user', ['email' => 'x@fora.example']));
        config(['bpm.auth.identity_provider' => 'entra']);
        $this->assertSame(1, Artisan::call('bpm:google-user', ['email' => 'x@'.self::DOMAIN]));
    }
}
