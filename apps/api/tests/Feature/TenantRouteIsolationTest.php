<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantRls;
use App\Tenancy\TenantTables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Isolamento por rota (MT-15), gerado a partir da tabela de rotas: nenhuma rota nova entra sem classificação
 * e nenhum identificador do tenant original abre dados para um usuário de outro tenant.
 */
class TenantRouteIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** Rotas sem login por desenho (entrada de autenticação, saúde, arquivo assinado, webhooks verificados por assinatura). */
    private const PUBLIC_PREFIXES = [
        'api/v1/health', 'api/v1/dev/', 'api/v1/auth/', 'api/v1/files/', 'api/v1/public/', 'api/v1/branding', 'api/v1/realtime/', 'api/v1/webhooks/',
        'api/v1/ready', 'api/v1/maintenance', 'api/v1/openapi.yaml', 'api/v1/docs',
    ];

    /** @return list<\Illuminate\Routing\Route> */
    private function apiRoutes(): array
    {
        return array_values(array_filter(Route::getRoutes()->getRoutes(), fn ($r) => str_starts_with($r->uri(), 'api/')));
    }

    private function isPublic(string $uri): bool
    {
        foreach (self::PUBLIC_PREFIXES as $prefix) {
            if (str_starts_with($uri, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function test_every_api_route_is_either_authenticated_or_explicitly_public(): void
    {
        $open = [];
        foreach ($this->apiRoutes() as $route) {
            $guarded = in_array('auth:api', $route->gatherMiddleware(), true) || in_array('signed', $route->gatherMiddleware(), true);
            if (! $guarded && ! $this->isPublic($route->uri())) {
                $open[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }

        $this->assertSame([], $open, "Rotas sem autenticação e fora da lista pública (classifique-as em PUBLIC_PREFIXES ou proteja-as):\n".implode("\n", $open));
    }

    public function test_every_platform_route_requires_the_platform_permission(): void
    {
        $weak = [];
        foreach ($this->apiRoutes() as $route) {
            if (! str_contains($route->uri(), 'api/v1/platform/')) {
                continue;
            }
            $action = $route->getActionName();
            $source = $action === 'Closure' ? '' : (string) @file_get_contents((new \ReflectionClass(explode('@', $action)[0]))->getFileName());
            if (! str_contains($source, 'PLATFORM_TENANTS_MANAGE')) {
                $weak[] = $route->uri();
            }
        }

        $this->assertSame([], $weak, 'Rotas da plataforma sem a permissão platform.tenants.manage: '.implode(', ', $weak));
    }

    public function test_a_user_of_another_tenant_never_reaches_the_original_tenant_data_by_id(): void
    {
        $this->seedIdentity();
        $legacy = Tenant::query()->where('slug', strtolower((string) config('bpm.organization.key')))->firstOrFail();
        config(['bpm.tenancy.enabled' => 'true', 'bpm.tenancy.base_domain' => 'bpm.test']);
        $b = Tenant::create(['slug' => 'isolado', 'name' => 'Isolado', 'status' => Tenant::STATUS_ACTIVE]);
        $b->domains()->create(['hostname' => 'isolado.bpm.test', 'status' => TenantDomain::STATUS_ACTIVE, 'is_primary' => true]);
        $intruder = app(TenantContext::class)->runAs($b, function () use ($b) {
            $user = new User;
            $user->forceFill(['tenant_id' => $b->id, 'name' => 'Intruso', 'email' => 'intruso@isolado.test', 'username' => 'intruso', 'is_active' => true, 'auth_source' => User::SOURCE_DEMO,
                'user_category' => User::CATEGORY_INTERNAL, 'roles' => [(string) config('bpm.roles.admin'), ...User::defaultManualRoles()], 'groups' => [], 'manual_groups' => [], 'manual_roles' => [(string) config('bpm.roles.admin')],
                'token_roles' => [], 'token_groups' => [], 'directory_roles' => [], 'directory_groups' => []])->save();

            return $user;
        });
        $this->assertNotNull($intruder->id);

        // identificadores do tenant original: um ou dois por tabela com chave uuid
        $ids = [];
        TenantRls::withoutRls('teste de isolamento por rota', function () use ($legacy, &$ids) {
            foreach (TenantTables::owned() as $table) {
                if (! Schema::hasColumn($table, 'id') || ! Schema::hasColumn($table, 'tenant_id')) {
                    continue;
                }
                foreach (DB::table($table)->where('tenant_id', $legacy->id)->limit(2)->pluck('id') as $id) {
                    if (is_string($id) && Str::isUuid($id)) {
                        $ids[$id] = $table;
                    }
                }
            }
        });
        $this->assertNotEmpty($ids, 'O tenant original precisa ter dados para o teste valer.');

        // o intruso precisa estar de fato autenticado no próprio host (senão todas as rotas dariam 401 e o teste não provaria nada)
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->withHeader('Authorization', 'Bearer dev:intruso')->getJson('http://isolado.bpm.test/api/v1/me')->assertOk()->assertJsonPath('email', 'intruso@isolado.test');

        $random = (string) Str::uuid();
        $leaks = [];
        $reached = 0;
        foreach ($this->apiRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || $this->isPublic($route->uri()) || str_contains($route->uri(), '/platform/')) {
                continue;
            }
            $params = $route->parameterNames();
            if (count($params) !== 1) {
                continue;
            }
            $baseline = $this->probe($route->uri(), $params[0], $random);
            foreach ($ids as $id => $table) {
                $res = $this->probe($route->uri(), $params[0], $id);
                $reached++;
                if ($res['status'] === 200 && ($baseline['status'] !== 200 || $res['body'] !== $baseline['body'])) {
                    $leaks[] = "{$route->uri()} ← {$table}:{$id}";
                }
            }
        }

        $this->assertGreaterThan(50, $reached, 'O teste precisa ter sondado rotas de verdade.');
        $this->assertSame([], $leaks, "Rotas que abriram dados de outro tenant:\n".implode("\n", $leaks));
    }

    /** @return array{status: int, body: string} */
    private function probe(string $uri, string $param, string $value): array
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $path = str_replace('{'.$param.'}', $value, preg_replace('/\{'.preg_quote($param, '/').'\?\}/', $value, $uri));
        $res = $this->withHeader('Authorization', 'Bearer dev:intruso')->getJson('http://isolado.bpm.test/'.$path);

        return ['status' => $res->getStatusCode(), 'body' => (string) $res->getContent()];
    }
}
