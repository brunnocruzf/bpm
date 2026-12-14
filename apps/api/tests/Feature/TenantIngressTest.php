<?php

namespace Tests\Feature;

use App\Integrations\Rest\HostResolver;
use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Tenancy\IngressProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeDns;
use Tests\TestCase;

/** Ingress automático: vhost + certificado pedidos ao agente do host, verificados ao validar e exigidos ao ativar o endereço. */
class TenantIngressTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Emergencia-TMSA-2026!x';

    private string $dir;

    /** @var array{valid: bool, expiresAt: string|null, error: string|null} */
    private array $cert = ['valid' => false, 'expiresAt' => null, 'error' => 'Sem HTTPS válido neste endereço.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->dir = sys_get_temp_dir().'/bpm-ingress-'.uniqid();
        File::makeDirectory($this->dir.'/requests', 0777, true);
        File::makeDirectory($this->dir.'/status', 0777, true);
        config(['bpm.ingress.auto' => true, 'bpm.ingress.dir' => $this->dir, 'bpm.tenancy.base_domain' => 'bpm.test',
            'bpm.auth.superadmin.enabled' => true, 'bpm.auth.superadmin.allowed_ips' => [], 'bpm.auth.entra.tenant_id' => null, 'bpm.auth.entra.audiences' => []]);
        $file = tempnam(sys_get_temp_dir(), 'sa');
        file_put_contents($file, self::PASSWORD."\n");
        Artisan::call('bpm:superadmin', ['action' => 'set-password', '--username' => 'superadmin', '--password-file' => $file]);
        @unlink($file);
        $this->app->instance(HostResolver::class, new FakeDns(['novo.bpm.test' => ['10.0.0.5']]));
        $this->app->instance(IngressProvisioner::class, new IngressProvisioner(fn (string $host) => $this->cert));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function superadmin(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $token = $this->postJson('/api/v1/auth/superadmin/login', ['username' => 'superadmin', 'password' => self::PASSWORD])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    /** @return array<string, mixed> */
    private function newTenant(): array
    {
        return $this->superadmin()->postJson('/api/v1/platform/tenants', ['name' => 'Novo', 'slug' => 'novo', 'hostname' => 'novo.bpm.test'])->assertCreated()->json('data');
    }

    public function test_only_one_level_under_the_base_domain_is_accepted_and_the_request_is_a_file_with_the_host(): void
    {
        $ingress = new IngressProvisioner;
        $this->assertTrue($ingress->request('Cliente.bpm.test'));
        $this->assertSame("cliente.bpm.test\n", file_get_contents($this->dir.'/requests/cliente.bpm.test.req'));
        foreach (['a.b.bpm.test', 'bpm.test', 'cliente.outro.test', '-x.bpm.test', 'cliente.bpm.test.evil.com', '../x.bpm.test'] as $bad) {
            $this->assertFalse($ingress->request($bad), $bad);
        }
        $this->assertCount(1, glob($this->dir.'/requests/*.req'));
    }

    public function test_it_does_nothing_when_automatic_ingress_is_off(): void
    {
        config(['bpm.ingress.auto' => false]);

        $this->assertFalse((new IngressProvisioner)->request('cliente.bpm.test'));
        $this->assertSame(['enabled' => false], (new IngressProvisioner)->inspect('cliente.bpm.test'));
        $this->assertSame([], glob($this->dir.'/requests/*'));
    }

    public function test_status_follows_the_host_agent(): void
    {
        $ingress = new IngressProvisioner;
        $this->assertSame('none', $ingress->status('x.bpm.test')['state']);
        $ingress->request('x.bpm.test');
        $this->assertSame('queued', $ingress->status('x.bpm.test')['state']);
        unlink($this->dir.'/requests/x.bpm.test.req');
        file_put_contents($this->dir.'/status/x.bpm.test.json', '{"state":"error","message":"falhou","certExpiresAt":null,"at":"2026-12-14T10:00:00Z"}');
        $this->assertSame(['state' => 'error', 'message' => 'falhou', 'at' => '2026-12-14T10:00:00Z'], $ingress->status('x.bpm.test'));
    }

    public function test_creating_a_tenant_with_an_address_already_asks_for_the_vhost_and_the_certificate(): void
    {
        $this->newTenant();

        $this->assertFileExists($this->dir.'/requests/novo.bpm.test.req');
    }

    public function test_validating_the_address_checks_https_and_reports_the_state(): void
    {
        $t = $this->newTenant();
        unlink($this->dir.'/requests/novo.bpm.test.req');
        $domain = $t['domains'][0]['id'];

        $res = $this->superadmin()->getJson("/api/v1/platform/tenants/{$t['id']}/domains/{$domain}/dns")->assertOk();
        $res->assertJsonPath('data.resolves', true)->assertJsonPath('data.ingress.enabled', true)->assertJsonPath('data.ingress.state', 'queued')->assertJsonPath('data.ingress.certificate.valid', false);

        $this->cert = ['valid' => true, 'expiresAt' => '2027-03-01T00:00:00+00:00', 'error' => null];
        $this->superadmin()->getJson("/api/v1/platform/tenants/{$t['id']}/domains/{$domain}/dns")->assertJsonPath('data.ingress.state', 'ok')->assertJsonPath('data.ingress.certificate.expiresAt', '2027-03-01T00:00:00+00:00');
    }

    public function test_the_address_is_only_activated_with_valid_https_unless_forced(): void
    {
        $t = $this->newTenant();
        $domain = $t['domains'][0]['id'];
        $url = "/api/v1/platform/tenants/{$t['id']}/domains/{$domain}";

        $this->superadmin()->patchJson($url, ['action' => 'activate'])->assertStatus(422)->assertJsonPath('code', 'ingress_not_ready');

        $this->cert = ['valid' => true, 'expiresAt' => null, 'error' => null];
        $this->superadmin()->patchJson($url, ['action' => 'activate'])->assertOk()->assertJsonPath('data.domains.0.status', 'active');
    }

    public function test_a_forced_activation_without_https_is_allowed_and_recorded(): void
    {
        $t = $this->newTenant();
        $domain = $t['domains'][0]['id'];

        $this->superadmin()->patchJson("/api/v1/platform/tenants/{$t['id']}/domains/{$domain}", ['action' => 'activate', 'force' => true])->assertOk();
        $forced = AuditEvent::where('action', 'tenant.domain_changed')->get()->first(fn ($e) => (($e->data['change'] ?? null) === 'activated' && ($e->data['forced'] ?? false) === true));
        $this->assertNotNull($forced, 'a ativação sem HTTPS fica na auditoria');
    }

    public function test_the_console_can_ask_again_after_an_agent_error(): void
    {
        $t = $this->newTenant();
        $domain = $t['domains'][0]['id'];
        unlink($this->dir.'/requests/novo.bpm.test.req');
        file_put_contents($this->dir.'/status/novo.bpm.test.json', '{"state":"error","message":"limite do Let\'s Encrypt","certExpiresAt":null,"at":"2026-12-14T10:00:00Z"}');

        $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/domains/{$domain}/ingress")->assertStatus(202)->assertJsonPath('data.ingress.state', 'queued');
        $this->assertFileExists($this->dir.'/requests/novo.bpm.test.req');

        config(['bpm.ingress.auto' => false]);
        $this->superadmin()->postJson("/api/v1/platform/tenants/{$t['id']}/domains/{$domain}/ingress")->assertStatus(409)->assertJsonPath('code', 'ingress_disabled');
        $this->assertSame(Tenant::STATUS_PROVISIONING, Tenant::query()->where('slug', 'novo')->value('status'));
    }
}
