<?php

namespace Tests\Feature;

use App\Integrations\IntegrationUnavailable;
use App\Integrations\Rest\RestIntegration;
use App\Models\IntegrationBinding;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEndpoint;
use App\Models\IntegrationExecution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** M18: cabeçalho de idempotência e política de repetição por endpoint. */
class IntegrationRetryTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://apidax.test';

    private IntegrationConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        config(['bpm.integrations.allowed_hosts' => ['apidax.test']]);
        Sleep::fake();
        $this->conn = IntegrationConnection::create(['key' => 'apidax', 'name' => 'API', 'system' => 'AX2012', 'base_url' => self::BASE, 'environment' => 'homologacao',
            'enabled' => true, 'timeout_seconds' => 5, 'auth_type' => 'none', 'allow_writes' => true, 'writes_approval' => 'CHG-1']);
    }

    /** @param array<string,mixed> $extra */
    private function binding(string $method, array $extra = []): IntegrationBinding
    {
        $endpoint = IntegrationEndpoint::create(['connection_id' => $this->conn->id, 'key' => 'Operacao', 'name' => 'Operação', 'method' => $method, 'path' => '/v1/operacao',
            'enabled' => true, 'params' => [], 'response_fields' => [], 'source' => 'manual', ...$extra]);

        return IntegrationBinding::create(['operation' => 'op.teste', 'endpoint_id' => $endpoint->id, 'enabled' => true,
            'input_map' => $method === 'GET' ? [] : ['body:ref' => 'input:ref'], 'output_map' => ['orderId' => 'id']]);
    }

    private function execute(IntegrationBinding $binding, string $key = 'cmd-1'): array
    {
        return app(RestIntegration::class)->executeBound($binding->fresh('endpoint.connection'), ['ref' => 'A-1'], $key);
    }

    /** @return list<IntegrationExecution> */
    private function attempts(string $key = 'cmd-1'): array
    {
        return IntegrationExecution::where('idempotency_key', $key)->orderBy('attempt')->get()->all();
    }

    public function test_write_with_idempotency_header_retries_with_the_same_key_until_it_works(): void
    {
        $calls = 0;
        Http::fake([self::BASE.'/v1/operacao' => function () use (&$calls) {
            $calls++;

            return match ($calls) {
                1 => throw new ConnectionException('cURL error 28: Operation timed out'),
                2 => Http::response('erro', 503),
                default => Http::response(['id' => 'OT-1']),
            };
        }]);
        $binding = $this->binding('POST', ['idempotency_header' => 'Idempotency-Key']);

        $this->assertSame(['orderId' => 'OT-1'], $this->execute($binding));

        $this->assertSame(3, $calls);
        $rows = $this->attempts();
        $this->assertSame(['timeout', 'provider_error', 'success'], array_map(fn ($r) => $r->result, $rows));
        $this->assertSame([null, 503, 200], array_map(fn ($r) => $r->http_status, $rows));
        $this->assertTrue($rows[0]->response_masked['willRetry']);
        $keys = [];
        Http::assertSent(function (Request $r) use (&$keys) {
            $keys[] = $r->header('Idempotency-Key')[0] ?? null;

            return true;
        });
        $this->assertCount(1, array_unique($keys), 'a chave é a mesma em todas as tentativas');
        $this->assertSame($rows[0]->id, $keys[0], 'e é o id da primeira execução');
        $this->assertSame(['name' => 'Idempotency-Key', 'value' => $rows[0]->id], $rows[2]->request_masked['idempotencyHeader']);
        Sleep::assertSleptTimes(2);
    }

    public function test_lost_response_followed_by_retry_does_not_duplicate_the_effect(): void
    {
        $effects = [];
        Http::fake([self::BASE.'/v1/operacao' => function (Request $r) use (&$effects) {
            $key = $r->header('Idempotency-Key')[0] ?? 'sem-chave';
            $effects[$key] ??= 'OT-'.(count($effects) + 1);
            if (count($effects) > 0 && ! isset($this->answered[$key])) {
                $this->answered[$key] = true;

                throw new ConnectionException('cURL error 28: Operation timed out'); // gravou, mas a resposta se perdeu
            }

            return Http::response(['id' => $effects[$key]]);
        }]);

        $this->assertSame(['orderId' => 'OT-1'], $this->execute($this->binding('POST', ['idempotency_header' => 'X-Request-Id'])));

        $this->assertSame(['OT-1'], array_values($effects), 'um único efeito no destino');
    }

    /** @var array<string,bool> */
    private array $answered = [];

    public function test_write_without_header_is_never_retried_and_stays_for_manual_reconciliation(): void
    {
        $calls = 0;
        Http::fake([self::BASE.'/v1/operacao' => function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 28: Operation timed out');
        }]);
        $binding = $this->binding('POST');

        try {
            $this->execute($binding);
            $this->fail('timeout');
        } catch (IntegrationUnavailable $e) {
            $this->assertSame('timeout', $e->reason);
        }
        $this->assertSame(1, $calls);
        $this->assertSame(['unknown'], array_map(fn ($r) => $r->result, $this->attempts()));
        Sleep::assertNeverSlept();

        try {
            $this->execute($binding);
            $this->fail('deveria exigir reconciliação');
        } catch (IntegrationUnavailable $e) {
            $this->assertSame('reconciliation_required', $e->reason);
        }
    }

    public function test_after_the_extra_attempts_a_write_with_key_is_left_as_unknown(): void
    {
        $calls = 0;
        Http::fake([self::BASE.'/v1/operacao' => function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 28: Operation timed out');
        }]);
        $binding = $this->binding('POST', ['idempotency_header' => 'Idempotency-Key', 'retry_policy' => ['attempts' => 1, 'waitSeconds' => 7, 'statuses' => [503], 'onNoResponse' => true]]);

        try {
            $this->execute($binding);
            $this->fail('timeout');
        } catch (IntegrationUnavailable $e) {
            $this->assertSame('timeout', $e->reason);
        }

        $this->assertSame(2, $calls);
        $this->assertSame(['timeout', 'unknown'], array_map(fn ($r) => $r->result, $this->attempts()));
        Sleep::assertSleptTimes(1);
        Sleep::assertSequence([Sleep::for(7)->seconds()]);
    }

    public function test_read_always_retries_on_the_configured_codes_and_not_on_others(): void
    {
        $calls = 0;
        $status = 502;
        Http::fake([self::BASE.'/v1/operacao' => function () use (&$calls, &$status) {
            $calls++;

            return $status === 502 && $calls > 1 ? Http::response(['id' => 'R-1']) : Http::response('x', $status);
        }]);
        $binding = $this->binding('GET');
        $this->assertSame(['orderId' => 'R-1'], $this->execute($binding));
        $this->assertSame(2, $calls);

        $calls = 0;
        $status = 400;
        try {
            $this->execute($binding, 'cmd-2');
            $this->fail('400');
        } catch (IntegrationUnavailable $e) {
            $this->assertSame('request_rejected', $e->reason);
        }
        $this->assertSame(1, $calls, '400 não repete');
    }

    public function test_retry_can_be_turned_off(): void
    {
        $calls = 0;
        Http::fake([self::BASE.'/v1/operacao' => function () use (&$calls) {
            $calls++;

            return Http::response('x', 503);
        }]);
        $binding = $this->binding('GET', ['retry_policy' => ['attempts' => 0]]);

        $this->expectException(IntegrationUnavailable::class);
        try {
            $this->execute($binding);
        } finally {
            $this->assertSame(1, $calls);
        }
    }

    public function test_admin_saves_header_and_policy_with_validation_and_sees_the_attempts(): void
    {
        $post = IntegrationEndpoint::create(['connection_id' => $this->conn->id, 'key' => 'Gravar', 'name' => 'Gravar', 'method' => 'POST', 'path' => '/v1/gravar', 'enabled' => true, 'params' => [['name' => 'X-Trace', 'in' => 'header', 'mode' => 'input']], 'source' => 'manual']);
        $get = IntegrationEndpoint::create(['connection_id' => $this->conn->id, 'key' => 'Ler', 'name' => 'Ler', 'method' => 'GET', 'path' => '/v1/ler', 'enabled' => true, 'params' => [], 'source' => 'manual']);
        $url = fn (IntegrationEndpoint $e) => "/api/v1/admin/integrations/endpoints/{$e->id}";

        $this->as('admin')->putJson($url($get), ['idempotencyHeader' => 'Idempotency-Key'])->assertStatus(422)->assertJsonPath('errors.idempotencyHeader.0', 'Só endpoints de escrita usam chave de idempotência.');
        $this->as('admin')->putJson($url($post), ['idempotencyHeader' => 'Authorization'])->assertStatus(422)->assertJsonValidationErrors(['idempotencyHeader'], 'errors');
        $this->as('admin')->putJson($url($post), ['idempotencyHeader' => 'x-trace'])->assertStatus(422)->assertJsonValidationErrors(['idempotencyHeader'], 'errors');
        $this->as('admin')->putJson($url($post), ['idempotencyHeader' => 'Chave com espaço'])->assertStatus(422);
        $this->as('admin')->putJson($url($post), ['retryAttempts' => 6, 'retryWaitSeconds' => 31, 'retryStatuses' => [418]])->assertStatus(422)
            ->assertJsonValidationErrors(['retryAttempts', 'retryWaitSeconds', 'retryStatuses'], 'errors');

        $detail = $this->as('admin')->putJson($url($post), ['idempotencyHeader' => 'Idempotency-Key', 'retryAttempts' => 3, 'retryWaitSeconds' => 5, 'retryStatuses' => [503, 429], 'retryOnNoResponse' => false])->assertOk()->json();
        $this->assertSame('Idempotency-Key', $detail['idempotencyHeader']);
        $this->assertSame(['attempts' => 3, 'waitSeconds' => 5, 'statuses' => [503, 429], 'onNoResponse' => false], $detail['retry']);
        $this->assertSame('with_key', $detail['retryMode']);

        $list = collect($this->as('admin')->getJson('/api/v1/admin/integrations/endpoints')->assertOk()->json('data'))->keyBy('key');
        $this->assertSame('with_key', $list['Gravar']['retryMode']);
        $this->assertSame('always', $list['Ler']['retryMode']);

        $this->as('admin')->putJson($url($post), ['idempotencyHeader' => ''])->assertOk()->assertJsonPath('retryMode', 'never');
        $this->as('admin')->putJson($url($get), ['retryAttempts' => 0])->assertOk()->assertJsonPath('retryMode', 'never');
    }

    public function test_execution_detail_lists_every_attempt_and_the_header_sent(): void
    {
        $calls = 0;
        Http::fake([self::BASE.'/v1/operacao' => function () use (&$calls) {
            $calls++;

            return $calls === 1 ? Http::response('x', 503) : Http::response(['id' => 'OT-9']);
        }]);
        $this->execute($this->binding('POST', ['idempotency_header' => 'Idempotency-Key']));
        $last = IntegrationExecution::where('idempotency_key', 'cmd-1')->orderByDesc('attempt')->firstOrFail();

        $detail = $this->as('admin')->getJson("/api/v1/admin/integrations/executions/{$last->id}")->assertOk()->json();

        $this->assertSame(2, $detail['attemptCount']);
        $this->assertSame('success', $detail['result']);
        $this->assertSame('Idempotency-Key', $detail['idempotencyHeader']['name']);
        $this->assertSame([1, 2], array_column($detail['attempts'], 'n'));
        $this->assertSame([503, 200], array_column($detail['attempts'], 'httpStatus'));
        $this->assertTrue($detail['attempts'][0]['willRetry']);
        $this->assertNotNull($detail['attempts'][0]['message']);
        $this->as('cq')->getJson("/api/v1/admin/integrations/executions/{$last->id}")->assertForbidden();
    }
}
