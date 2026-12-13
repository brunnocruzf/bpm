<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Tenancy\TenantCache;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Prefixo de cache por tenant (roadmap, T5): o cache de um tenant nunca responde por outro. */
class TenantCacheTest extends TestCase
{
    use RefreshDatabase;

    /** Chaves da plataforma, sem prefixo de propósito (chaves públicas, throttle do SuperAdmin, dublês). */
    private const PLATFORM_KEYS = ['bpm:entra:jwks:', 'bpm:google:jwks-refresh', 'bpm:google:jwks:', 'superadmin-throttled:', 'bpm:token-rejected:', 'bpm:mock-photo-rev', 'mock-ax:'];

    public function test_prefix_is_empty_when_disabled_and_per_tenant_when_enabled(): void
    {
        $this->assertSame('', TenantCache::prefix());

        $a = Tenant::create(['slug' => 'a', 'name' => 'A', 'status' => 'active']);
        $b = Tenant::create(['slug' => 'b', 'name' => 'B', 'status' => 'active']);
        config(['bpm.tenancy.enabled' => 'true']);
        $context = app(TenantContext::class);

        $context->runAs($a, fn () => Cache::put(TenantCache::prefix().'bpm:setting:email', 'do-A', 60));

        $this->assertSame('do-A', $context->runAs($a, fn () => Cache::get(TenantCache::prefix().'bpm:setting:email')));
        $this->assertNull($context->runAs($b, fn () => Cache::get(TenantCache::prefix().'bpm:setting:email')));
        $this->assertSame('t:'.$a->id.':', $context->runAs($a, fn () => TenantCache::prefix()));
    }

    public function test_every_application_cache_key_is_prefixed_or_a_documented_platform_key(): void
    {
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match_all("/Cache::(?:remember|rememberForever|put|get|forget|has|add|lock|increment|decrement)\(\s*'([^']+)'/", $code, $m)) {
                foreach ($m[1] as $key) {
                    $known = array_filter(self::PLATFORM_KEYS, fn (string $prefix) => str_starts_with($key, $prefix));
                    if ($known === []) {
                        $offenders[] = basename($file->getPathname()).": '{$key}'";
                    }
                }
            }
            // chave não literal (constante, variável, método): ou leva o prefixo na própria chamada ou o arquivo monta a chave com ele
            if (preg_match_all('/Cache::(?:remember|rememberForever|put|get|forget|has|add|lock|increment|decrement)\(\s*([^\'\s][^,)]*)/', $code, $m)) {
                foreach ($m[1] as $arg) {
                    if (! str_contains($arg, 'TenantCache::prefix()') && ! str_contains($code, 'TenantCache::prefix()')) {
                        $offenders[] = basename($file->getPathname()).': '.trim($arg);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'Chave de cache sem TenantCache::prefix(): prefixe ou documente como chave da plataforma.');
    }
}
