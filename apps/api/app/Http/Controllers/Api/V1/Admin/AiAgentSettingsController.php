<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Ai\AiAgentService;
use App\Authorization\Permissions;
use App\Http\Controllers\Api\V1\ApiController;
use App\Settings\SettingsRepository;
use App\Settings\Types\AiAgentSettings;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Configuração do agente de BPMN (ADR-0030, F1): metadados do segredo apenas, nunca a chave. Exige settings.manage. */
class AiAgentSettingsController extends ApiController
{
    public function __construct(private readonly SettingsRepository $settings, private readonly AiAgentService $agent) {}

    private function show(): JsonResponse
    {
        $type = app(AiAgentSettings::class);

        // Na demonstração a tela mostra o valor efetivo (provedor de teste ligado), não o que estiver salvo.
        $value = AiAgentService::demo() ? $this->agent->config() : $this->settings->value($type);

        return response()->json(AiAgentSettings::config($value, $this->settings->get($type->key())->version, AiAgentService::demo()));
    }

    public function get(): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return $this->show();
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        if (AiAgentService::demo()) {
            throw ApiProblem::conflict('Na demonstração o agente usa só o provedor de teste, e a configuração é fixa.', 'ai_demo_unavailable');
        }
        if (strlen((string) $request->getContent()) > 16 * 1024) {
            throw ApiProblem::validation(['body' => ['Payload inválido.']]);
        }
        $type = app(AiAgentSettings::class);
        $input = $request->json()->all();
        $this->settings->update($type, $input, $this->user());
        if (is_string($input['apiKey'] ?? null) && trim($input['apiKey']) !== '') {
            AuditLogger::record('settings.secret_updated', 'app_setting', $type->key(), ['setting' => $type->key()], null, $this->user(), context: ['object_name' => $type->label()]);
        }

        return $this->show();
    }

    public function test(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $target = $request->input('target', 'primary');
        if (! in_array($target, ['primary', 'fallback'], true)) {
            throw ApiProblem::validation(['target' => ['Use primary ou fallback.']]);
        }

        return response()->json($this->agent->testConnection($this->user(), $target));
    }

    public function usage(): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return response()->json($this->agent->usage());
    }

    /** GET /admin/settings/ai-agent/metrics?from=&to= — medição do agente (B01): números e rótulos, nunca texto de pedido. */
    public function metrics(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return response()->json($this->agent->metrics($request->query('from'), $request->query('to')));
    }
}
