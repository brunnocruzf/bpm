<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use App\Models\ProcessCatalog;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\PublicApi\WebhookTarget;
use App\Settings\SecretStore;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PublicAccessController extends ApiController
{
    public function accounts(): JsonResponse
    {
        return response()->json(['data' => ServiceAccount::with('user')->orderBy('created_at')->orderBy('id')->get()->map($this->accountData(...))]);
    }

    public function createAccount(Request $request): JsonResponse
    {
        $data = $this->accountInput($request, true);
        $token = 'bpmsc_'.bin2hex(random_bytes(32));
        $account = DB::transaction(function () use ($data, $token) {
            $user = User::create([
                'name' => 'Conta de serviço '.$data['name'],
                'auth_source' => User::SOURCE_SERVICE,
                'is_active' => false,
                'roles' => [],
                'groups' => [],
            ]);
            $account = ServiceAccount::create([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $token),
                'allowed_ips' => [],
                ...$this->accountAttributes($data),
            ]);
            AuditLogger::record('public_api.account_changed', 'service_account', $account->id, ['operation' => 'create']);

            return $account;
        });

        return response()->json($this->accountData($account) + ['token' => $token], 201, ['Cache-Control' => 'no-store']);
    }

    public function updateAccount(Request $request, string $id): JsonResponse
    {
        $data = $this->accountInput($request, false);
        $account = DB::transaction(function () use ($id, $data) {
            $account = ServiceAccount::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($account->revoked_at) {
                throw ApiProblem::conflict('Esta chave já foi revogada.', 'service_key_revoked');
            }
            $account->update($this->accountAttributes($data));
            if (isset($data['name'])) {
                $account->user->update(['name' => 'Conta de serviço '.$data['name']]);
            }
            AuditLogger::record('public_api.account_changed', 'service_account', $id, ['operation' => 'update']);

            return $account;
        });

        return response()->json($this->accountData($account));
    }

    public function revokeAccount(string $id): JsonResponse
    {
        $account = DB::transaction(function () use ($id) {
            $account = ServiceAccount::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($account->revoked_at === null) {
                $account->update(['revoked_at' => now()]);
                AuditLogger::record('public_api.account_changed', 'service_account', $id, ['operation' => 'revoke']);
            }

            return $account;
        });

        return response()->json($this->accountData($account));
    }

    public function subscriptions(): JsonResponse
    {
        return response()->json(['data' => WebhookSubscription::orderBy('created_at')->orderBy('id')->get()->map($this->subscriptionData(...))]);
    }

    public function createSubscription(Request $request, SecretStore $secrets): JsonResponse
    {
        $data = $this->subscriptionInput($request, true);
        $secret = bin2hex(random_bytes(32));
        $subscription = DB::transaction(function () use ($data, $secret, $secrets) {
            $subscription = WebhookSubscription::create([
                'enabled' => true,
                ...$data,
                'secret_ref' => $secrets->put('public_api.webhook', $secret, $this->user()),
            ]);
            AuditLogger::record('public_api.webhook_changed', 'webhook_subscription', $subscription->id, ['operation' => 'create']);

            return $subscription;
        });

        return response()->json($this->subscriptionData($subscription) + ['secret' => $secret], 201, ['Cache-Control' => 'no-store']);
    }

    public function updateSubscription(Request $request, string $id): JsonResponse
    {
        $data = $this->subscriptionInput($request, false);
        $subscription = DB::transaction(function () use ($id, $data) {
            $subscription = WebhookSubscription::whereKey($id)->lockForUpdate()->firstOrFail();
            $subscription->update($data);
            AuditLogger::record('public_api.webhook_changed', 'webhook_subscription', $id, ['operation' => 'update']);

            return $subscription;
        });

        return response()->json($this->subscriptionData($subscription));
    }

    public function deliveries(Request $request): JsonResponse
    {
        $filter = $request->validate(['subscriptionId' => ['sometimes', 'uuid'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $query = WebhookDelivery::latest()->orderByDesc('id');
        if (isset($filter['subscriptionId'])) {
            $query->where('subscription_id', $filter['subscriptionId']);
        }

        return response()->json($query->paginate(30)->through($this->deliveryData(...)));
    }

    public function retryDelivery(string $id): JsonResponse
    {
        $delivery = DB::transaction(function () use ($id) {
            $delivery = WebhookDelivery::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($delivery->status !== 'dead') {
                throw ApiProblem::conflict('Somente entregas esgotadas podem ser reenviadas.', 'delivery_not_dead');
            }
            $subscription = WebhookSubscription::findOrFail($delivery->subscription_id);
            if (! $subscription->enabled || $subscription->url !== $delivery->destination
                || ! in_array($delivery->event, $subscription->events, true)
                || ! in_array($delivery->catalog_id, $subscription->flow_ids, true)) {
                throw ApiProblem::conflict('O destino, o evento e o fluxo precisam continuar habilitados na assinatura original.', 'webhook_destination_changed');
            }
            $delivery->update(['status' => 'pending', 'attempts' => 0, 'http_status' => null, 'available_at' => now()]);
            AuditLogger::record('public_api.delivery_retried', 'webhook_delivery', $id);

            return $delivery;
        });

        return response()->json($this->deliveryData($delivery));
    }

    private function accountInput(Request $request, bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$presence, 'required', 'string', 'max:120'],
            'scopes' => [$presence, 'required', 'array', 'list', 'min:1', 'max:4'],
            'scopes.*' => ['required', 'string', 'distinct', Rule::in(ServiceAccount::SCOPES)],
            'flowKeys' => [$presence, 'required', 'array', 'list', 'min:1', 'max:100'],
            'flowKeys.*' => ['required', 'string', 'distinct', 'max:64'],
            'expiresAt' => [$presence, 'required', 'date', 'after:now'],
            'allowedIps' => ['sometimes', 'array', 'list', 'max:100'],
            'allowedIps.*' => ['required', 'distinct', 'ip'],
        ]);

        return $data;
    }

    private function accountAttributes(array $data): array
    {
        $out = array_intersect_key($data, ['scopes' => true]);
        foreach (['expiresAt' => 'expires_at', 'allowedIps' => 'allowed_ips', 'flowKeys' => 'flow_ids'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $out[$column] = match ($key) {
                    'flowKeys' => $this->flowIds($data[$key]),
                    'expiresAt' => CarbonImmutable::parse($data[$key])->utc(),
                    default => $data[$key],
                };
            }
        }

        return $out;
    }

    private function subscriptionInput(Request $request, bool $creating): array
    {
        $presence = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$presence, 'required', 'string', 'max:120'],
            'url' => [$presence, 'required', 'string', 'max:2048', 'url:https'],
            'events' => [$presence, 'required', 'array', 'list', 'min:1', 'max:5'],
            'events.*' => ['required', 'string', 'distinct', Rule::in(WebhookSubscription::EVENTS)],
            'flowKeys' => [$presence, 'required', 'array', 'list', 'min:1', 'max:100'],
            'flowKeys.*' => ['required', 'string', 'distinct', 'max:64'],
            'enabled' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['url'])) {
            app(WebhookTarget::class)->resolve($data['url']);
        }
        if (isset($data['flowKeys'])) {
            $data['flow_ids'] = $this->flowIds($data['flowKeys']);
            unset($data['flowKeys']);
        }

        return $data;
    }

    private function flowIds(array $keys): array
    {
        $ids = ProcessCatalog::whereNull('tour_owner_id')->whereIn('key', $keys)->pluck('id')->all();
        if (count($ids) !== count($keys)) {
            throw ApiProblem::validation(['flowKeys' => ['Selecione fluxos válidos.']]);
        }

        return $ids;
    }

    private function flowKeys(array $ids): array
    {
        return ProcessCatalog::whereIn('id', $ids)->orderBy('key')->pluck('key')->all();
    }

    private function accountData(ServiceAccount $account): array
    {
        return [
            'id' => $account->id,
            'name' => substr($account->user->name, strlen('Conta de serviço ')),
            'scopes' => $account->scopes,
            'flowKeys' => $this->flowKeys($account->flow_ids),
            'expiresAt' => $account->expires_at->toIso8601String(),
            'allowedIps' => $account->allowed_ips,
            'revokedAt' => $account->revoked_at?->toIso8601String(),
        ];
    }

    private function subscriptionData(WebhookSubscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'name' => $subscription->name,
            'url' => $subscription->url,
            'events' => $subscription->events,
            'flowKeys' => $this->flowKeys($subscription->flow_ids),
            'enabled' => $subscription->enabled,
        ];
    }

    private function deliveryData(WebhookDelivery $delivery): array
    {
        return [
            'id' => $delivery->id,
            'subscriptionId' => $delivery->subscription_id,
            'event' => $delivery->event,
            'status' => $delivery->status,
            'attempts' => $delivery->attempts,
            'httpStatus' => $delivery->http_status,
            'availableAt' => $delivery->available_at->toIso8601String(),
            'createdAt' => $delivery->created_at?->toIso8601String(),
            'updatedAt' => $delivery->updated_at?->toIso8601String(),
        ];
    }
}
