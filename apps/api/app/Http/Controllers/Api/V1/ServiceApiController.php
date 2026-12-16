<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ProcessCatalog;
use App\Models\ProcessInstance;
use App\Models\ServiceAccount;
use App\Models\TaskProjection;
use App\PublicApi\PublicPayload;
use App\Runtime\AttachmentService;
use App\Runtime\InstanceService;
use App\Runtime\StageVisibility;
use App\Runtime\TaskService;
use App\Tenancy\TenantStamp;
use App\Support\ApiProblem;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ServiceApiController
{
    public function start(Request $request, string $key, InstanceService $instances): JsonResponse
    {
        $account = $this->account($request, 'instances.start');
        $catalog = $this->flow($account, $key);
        $data = $this->data($request);
        $id = $this->once($request, $account, 'start:'.$catalog->id, $data,
            fn () => $instances->start($account->user, $key, $data, $catalog->id)->id);

        return response()->json(PublicPayload::instance(ProcessInstance::findOrFail($id)), 202);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $instance = $this->instance($this->account($request, 'instances.read'), $id);

        return response()->json(PublicPayload::instance($instance) + ['fields' => (object) PublicPayload::fields($instance)]);
    }

    public function timeline(Request $request, string $id): JsonResponse
    {
        $instance = $this->instance($this->account($request, 'instances.read'), $id);
        $tasks = TaskProjection::where('process_instance_id', $instance->id)
            ->whereNotIn('stage_key', array_keys(StageVisibility::rulesFor($instance->definition_version_id)))
            ->with('stage')->orderBy('engine_created_at')->orderBy('created_at')->orderBy('id')->paginate(100)->through(fn (TaskProjection $task) => PublicPayload::task($task));

        return response()->json($tasks);
    }

    public function complete(Request $request, string $id, TaskService $tasks): JsonResponse
    {
        $account = $this->account($request, 'tasks.complete');
        $task = TaskProjection::find($id) ?? throw ApiProblem::notFound();
        $this->instance($account, $task->process_instance_id);
        $data = $this->data($request);
        $taskId = $this->once($request, $account, 'complete:'.$id, $data,
            fn () => $tasks->complete($account->user, $task, $data, null, asService: true)->id);

        return response()->json(PublicPayload::task(TaskProjection::findOrFail($taskId)), 202);
    }

    public function attach(Request $request, AttachmentService $attachments): JsonResponse
    {
        $account = $this->account($request, 'attachments.write');
        $input = $request->validate([
            'file' => ['required', 'file'],
            'flowKey' => ['required_without:instanceId', 'prohibits:instanceId', 'string'],
            'instanceId' => ['required_without:flowKey', 'uuid'],
        ]);
        $instance = isset($input['instanceId']) ? $this->instance($account, $input['instanceId']) : null;
        $flowId = $instance ? $instance->catalog_id : $this->flow($account, $input['flowKey'])->id;
        $attachment = $attachments->upload($input['file'], $account->user, null, null, instance: $instance, publicFlowId: $flowId);

        return response()->json(AttachmentService::present($attachment) + ['file' => AttachmentService::canonical($attachment)], 201);
    }

    private function account(Request $request, string $scope): ServiceAccount
    {
        $account = $request->attributes->get(ServiceAccount::class);
        if (! $account instanceof ServiceAccount || ! in_array($scope, $account->scopes, true)) {
            throw ApiProblem::forbidden('Escopo ausente na conta de serviço.', 'service_scope_denied');
        }

        return $account;
    }

    private function flow(ServiceAccount $account, string $key): ProcessCatalog
    {
        return ProcessCatalog::where('key', $key)->whereNull('tour_owner_id')->whereIn('id', $account->flow_ids)->first()
            ?? throw ApiProblem::notFound();
    }

    private function instance(ServiceAccount $account, string $id): ProcessInstance
    {
        return ProcessInstance::whereKey($id)->where('is_test', false)->whereIn('catalog_id', $account->flow_ids)->first()
            ?? throw ApiProblem::notFound();
    }

    /** @return array<string,mixed> */
    private function data(Request $request): array
    {
        $input = $request->validate(['data' => ['present', 'array']]);

        return $input['data'];
    }

    /** @param array<string,mixed> $data @param Closure(): string $run */
    private function once(Request $request, ServiceAccount $account, string $operation, array $data, Closure $run): string
    {
        $key = (string) $request->header('Idempotency-Key');
        if (! preg_match('/\A[A-Za-z0-9_.:-]{8,160}\z/', $key)) {
            throw ApiProblem::validation(['Idempotency-Key' => ['Informe uma chave válida entre 8 e 160 caracteres.']]);
        }
        $fingerprint = hash('sha256', json_encode([$operation, $this->canonical($data)], JSON_THROW_ON_ERROR));
        $identity = ['account_id' => $account->id, 'key_hash' => hash('sha256', $key)];

        return DB::transaction(function () use ($account, $identity, $fingerprint, $run) {
            $locked = ServiceAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            if (! $locked->active() || $locked->scopes !== $account->scopes || $locked->flow_ids !== $account->flow_ids
                || $locked->allowed_ips !== $account->allowed_ips) {
                throw ApiProblem::forbidden('Credencial alterada durante a requisição.', 'service_account_changed');
            }
            $previous = DB::table('public_api_request')->where($identity)->first();
            if ($previous) {
                if (! hash_equals($previous->fingerprint, $fingerprint)) {
                    throw ApiProblem::conflict('A chave já foi usada para outra operação ou conteúdo.', 'idempotency_conflict');
                }

                return $previous->resource_id;
            }
            $id = $run();
            DB::table('public_api_request')->insert($identity + ['tenant_id' => app(TenantStamp::class)->id(), 'fingerprint' => $fingerprint, 'resource_id' => $id]);

            return $id;
        });
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->canonical(...), $value);
    }
}
