<?php

namespace Tests\Feature;

use App\Models\SecretEntry;
use App\Models\Tenant;
use App\Settings\SecretStore;
use App\Settings\Types\EmailSettings;
use App\Tenancy\TenantChannel;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Cofre de segredos por tenant, remetente de e-mail e nome do canal (roadmap, Fase 3, parte 3). */
class TenantVaultAndMailTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $legacy;

    private Tenant $a;

    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        config(['bpm.secrets.key' => base64_encode(str_repeat('k', 32))]);
        $this->legacy = Tenant::query()->whereRaw('lower(slug) = ?', [strtolower((string) config('bpm.organization.key'))])->firstOrFail();
        $this->a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $this->b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
    }

    private function enable(): void
    {
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.legacy_key' => $this->legacy->slug]);
    }

    private function inTenant(Tenant $tenant, callable $fn): mixed
    {
        return app(TenantContext::class)->runAs($tenant, $fn);
    }

    public function test_the_legacy_tenant_keeps_the_master_key_so_existing_secrets_stay_readable(): void
    {
        $ref = app(SecretStore::class)->put('smtp', 'senha-antiga');
        $masterKeyId = SecretEntry::findOrFail(substr($ref, 3))->key_id;

        $this->enable();

        $this->assertSame('senha-antiga', $this->inTenant($this->legacy, fn () => app(SecretStore::class)->get($ref)));
        $this->assertSame($masterKeyId, SecretEntry::withoutGlobalScopes()->findOrFail(substr($ref, 3))->key_id);
    }

    public function test_each_tenant_has_its_own_derived_key_and_cannot_read_the_others_secrets(): void
    {
        $this->enable();
        $store = app(SecretStore::class);
        $refA = $this->inTenant($this->a, fn () => $store->put('smtp', 'segredo-de-a'));
        $refB = $this->inTenant($this->b, fn () => $store->put('smtp', 'segredo-de-b'));

        $keyA = SecretEntry::withoutGlobalScopes()->findOrFail(substr($refA, 3))->key_id;
        $keyB = SecretEntry::withoutGlobalScopes()->findOrFail(substr($refB, 3))->key_id;
        $this->assertNotSame($keyA, $keyB, 'chave derivada por tenant');
        $this->assertSame('segredo-de-a', $this->inTenant($this->a, fn () => $store->get($refA)));
        $this->assertNull($this->inTenant($this->b, fn () => $store->get($refA)), 'o registro nem aparece para outro tenant');

        // mesmo que o registro fosse alcançado, a chave de B não abre o texto cifrado de A
        $row = SecretEntry::withoutGlobalScopes()->findOrFail(substr($refA, 3));
        $row->forceFill(['tenant_id' => $this->b->id])->save();
        $this->expectException(\RuntimeException::class);
        $this->inTenant($this->b, fn () => $store->get($refA));
    }

    public function test_mounted_file_secrets_belong_to_the_platform_and_other_tenants_cannot_read_them(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bpm-secrets-'.uniqid();
        mkdir($dir);
        file_put_contents($dir.DIRECTORY_SEPARATOR.'smtp-pass', 'da-plataforma');
        file_put_contents($dir.DIRECTORY_SEPARATOR.'tenant-'.$this->a->id.'--smtp', 'do-tenant-a');
        config(['bpm.secrets.files_dir' => $dir]);
        $this->enable();
        $store = app(SecretStore::class);

        $this->assertSame('da-plataforma', $this->inTenant($this->legacy, fn () => $store->get('file:smtp-pass')));
        $this->assertNull($this->inTenant($this->a, fn () => $store->get('file:smtp-pass')));
        $this->assertSame('do-tenant-a', $this->inTenant($this->a, fn () => $store->get('file:tenant-'.$this->a->id.'--smtp')));
        $this->assertNull($this->inTenant($this->b, fn () => $store->get('file:tenant-'.$this->a->id.'--smtp')));

        array_map('unlink', glob($dir.DIRECTORY_SEPARATOR.'*'));
        rmdir($dir);
    }

    public function test_a_new_tenant_never_inherits_the_platform_sender_address(): void
    {
        config(['bpm.notifications.from' => 'bpm@plataforma.test']);
        $this->enable();

        $this->assertSame('bpm@plataforma.test', $this->inTenant($this->legacy, fn () => app(EmailSettings::class)->defaults()['fromAddress']));
        $this->assertSame('', $this->inTenant($this->a, fn () => app(EmailSettings::class)->defaults()['fromAddress']));
    }

    public function test_channel_name_is_the_old_one_when_disabled_and_carries_the_tenant_when_enabled(): void
    {
        $this->assertSame('users.u1', TenantChannel::user('u1'));

        $this->enable();
        $this->assertSame('tenants.'.$this->a->id.'.users.u1', $this->inTenant($this->a, fn () => TenantChannel::user('u1')));
    }
}
