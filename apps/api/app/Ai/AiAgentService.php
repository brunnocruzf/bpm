<?php

namespace App\Ai;

use App\Ai\Providers\MockProvider;
use App\Ai\Providers\ProviderFactory;
use App\Auth\AuthMethods;
use App\Flow\DraftEditLocks;
use App\Flow\FlowGraph;
use App\Flow\FlowValidator;
use App\Flow\History\DraftHistory;
use App\Jobs\ProcessAiConversation;
use App\Models\AiConversation as Conversation;
use App\Models\AppSetting;
use App\Models\DefinitionVersionEvent as Event;
use App\Models\DraftEditLock;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion as Stage;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Settings\Types\AiAgentSettings;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use App\Tenancy\TenantCache;
use App\Tenancy\TenantDB;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Agente de BPMN (ADR-0030): disponibilidade, conversa em segundo plano, proposta validada no servidor e aplicação em um
 * único evento do histórico. O agente só propõe; aplicar exige seleção explícita e a edição exclusiva do rascunho.
 */
class AiAgentService
{
    private const COUNTED = [Conversation::TEXT_ONLY, Conversation::PROPOSAL, Conversation::UNSUPPORTED, Conversation::INVALID];

    private const DISCARDABLE = [Conversation::PROPOSAL, Conversation::STALE, Conversation::TEXT_ONLY, Conversation::UNSUPPORTED, Conversation::INVALID, Conversation::PROVIDER_UNAVAILABLE, Conversation::LIMIT_REACHED];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly ProviderFactory $providers,
        private readonly AiContextBuilder $context,
        private readonly AiProposalValidator $validator,
        private readonly AiProposalApplier $applier,
        private readonly DraftHistory $history,
        private readonly DraftEditLocks $locks,
        private readonly AiRemovalImpact $impact,
        private readonly AiToolLoop $loop,
        private readonly AiContextCompactor $compactor,
    ) {}

    public static function demo(): bool
    {
        return AuthMethods::demoInstance();
    }

    /** @return array<string,mixed> valor efetivo de ai.agent */
    public function config(): array
    {
        $value = $this->settings->value(app(AiAgentSettings::class));
        if (! self::demo()) {
            return $value;
        }

        // Demonstração (ADR-0030, emenda de 2026-12-14): o agente fica ligado, mas SÓ com o provedor de teste (mock), que não usa
        // rede nem chave. Provedor real, reserva, chave salva e aplicação automática ficam de fora, porque o visitante é administrador.
        return array_replace($value, [
            'enabled' => true, 'provider' => 'mock', 'baseUrl' => null, 'model' => 'mock', 'applyMode' => 'confirm', 'secretRef' => null,
            'fallback' => AiAgentSettings::fallbackDefaults(),
        ]);
    }

    public static function canUse(User $user): bool
    {
        return $user->hasRole('designer', 'admin');
    }

    // ------------------------------------------------------------------ F1: teste e uso

    /** @return array{ok:bool,provider:string,model:string,responseTimeMs:int,code:?string,testedAt:string} */
    public function testConnection(User $by, string $target = 'primary'): array
    {
        if (self::demo()) {
            throw ApiProblem::conflict('Na instância de demonstração o agente usa só o provedor de teste, que não precisa de conexão.', 'ai_demo_unavailable');
        }
        $type = app(AiAgentSettings::class);
        $row = $this->settings->get($type->key());
        if (! $row->exists) {
            throw ApiProblem::conflict('Salve a configuração antes de testar a conexão.', 'ai_not_saved');
        }
        $value = array_replace_recursive($type->defaults(), $row->value ?? []);
        $fallback = $target === 'fallback';
        $subject = $fallback ? $value['fallback'] : $value;
        $provider = $this->providers->make($subject, $fallback);
        $started = microtime(true);
        $code = null;
        try {
            $provider->ping();
        } catch (AiProviderException $e) {
            $code = $e->errorCode;
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        $result = ['ok' => $code === null, 'provider' => (string) $subject['provider'], 'model' => (string) $subject['model'], 'responseTimeMs' => $ms, 'code' => $code, 'testedAt' => now()->toIso8601String()];
        if ($fallback) {
            // o teste da reserva vale só para ela: não mexe no estado nem na última validação do principal
            DB::transaction(function () use ($type, $result, $by, $subject) {
                $setting = AppSetting::where('key', $type->key())->lockForUpdate()->firstOrFail();
                $stored = (array) $setting->value;
                $stored['fallback'] = array_replace(AiAgentSettings::fallbackDefaults(), (array) ($stored['fallback'] ?? []));
                $stored['fallback']['test'] = $result + ['fingerprint' => AiAgentSettings::fingerprint($subject), 'byName' => $by->name];
                $setting->update(['value' => $stored]);
                $this->settings->forget($type);
            });

            return $result;
        }
        $this->settings->recordValidation($type, $result['ok'], ['provider' => $result['provider'], 'code' => $code, 'durationMs' => $ms, 'message' => $code ? 'Teste do agente falhou ('.$code.').' : 'Conexão do agente confirmada.'], $by, $row->version);
        DB::transaction(function () use ($type, $result, $by, $value) {
            $setting = AppSetting::where('key', $type->key())->lockForUpdate()->firstOrFail();
            $stored = (array) $setting->value;
            $stored['test'] = $result + ['fingerprint' => AiAgentSettings::fingerprint($value), 'byName' => $by->name];
            $setting->update(['value' => $stored]);
            $this->settings->forget($type);
        });

        return $result;
    }

    /** @return array{date:string,requests:int,people:int,maxPerPerson:int,resetsAt:string} */
    public function usage(): array
    {
        $perUser = Conversation::whereNotNull('counted_at')->where('counted_at', '>=', $this->dayStart())->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n')->map(fn ($n) => (int) $n);

        return ['date' => $this->dayStart()->toDateString(), 'requests' => (int) $perUser->sum(), 'people' => $perUser->count(), 'maxPerPerson' => (int) ($perUser->max() ?? 0), 'resetsAt' => $this->dayStart()->addDay()->toIso8601String()];
    }

    /**
     * Métricas do período (B01). Padrão: últimos 30 dias; no máximo 400 dias.
     *
     * @return array<string,mixed>
     */
    public function metrics(mixed $from, mixed $to): array
    {
        $parse = function (mixed $v, string $name): ?Carbon {
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || Carbon::createFromFormat('Y-m-d', $v)->format('Y-m-d') !== $v) {
                throw ApiProblem::validation([$name => ['Informe a data no formato AAAA-MM-DD.']]);
            }

            return Carbon::createFromFormat('Y-m-d', $v)->startOfDay();
        };
        $end = $parse($to, 'to') ?? now()->startOfDay();
        $start = $parse($from, 'from') ?? $end->copy()->subDays(29);
        if ($start->gt($end)) {
            throw ApiProblem::validation(['from' => ['A data inicial não pode ser depois da final.']]);
        }
        if ($start->diffInDays($end) + 1 > AiUsageMetrics::MAX_RANGE_DAYS) {
            throw ApiProblem::validation(['to' => ['O período pode ter no máximo '.AiUsageMetrics::MAX_RANGE_DAYS.' dias.']]);
        }

        return app(AiUsageMetrics::class)->report($start, $end, $this->config());
    }

    private function dayStart(): Carbon
    {
        return now()->startOfDay();
    }

    private function usedToday(User $user): int
    {
        return Conversation::where('user_id', $user->id)->whereNotNull('counted_at')->where('counted_at', '>=', $this->dayStart())->count();
    }

    // ------------------------------------------------------------------ F2: disponibilidade e ciência

    /** @return array<string,mixed> */
    public function availability(ProcessDefinitionVersion $version, User $user): array
    {
        return $this->status($user, $version);
    }

    /**
     * Disponibilidade antes de existir um rascunho (diálogo "Criar novo fluxo", B08): os mesmos motivos que não dependem dele
     * (sem `published_read_only` nem `edit_locked`).
     *
     * @return array<string,mixed>
     */
    public function generalAvailability(User $user): array
    {
        return $this->status($user, null);
    }

    /** @return array<string,mixed> */
    private function status(User $user, ?ProcessDefinitionVersion $version): array
    {
        $config = $this->config();
        $limit = (int) $config['requestsPerUserPerDay'];
        $used = $this->usedToday($user);
        $lock = $version === null ? null : $this->locks->active($version);
        $blocked = match (true) {
            ! self::canUse($user) => 'forbidden',
            ! $config['enabled'] => 'organization_disabled',
            default => null,
        };
        $quota = $used >= $limit ? 'daily_limit_reached' : null;
        $explainReason = $blocked ?? $quota;
        $reason = $blocked ?? match (true) {
            $version !== null && ! $version->isDraft() => 'published_read_only',
            $lock !== null && $lock->user_id !== $user->id => 'edit_locked',
            default => $quota,
        };

        return [
            'available' => $reason === null, 'reason' => $reason ?? 'available', 'usedToday' => $used, 'dailyLimit' => $limit, 'remainingToday' => max(0, $limit - $used),
            'resetsAt' => $this->dayStart()->addDay()->toIso8601String(), 'provider' => $config['provider'], 'maxPromptCharacters' => (int) $config['maxPromptCharacters'],
            'consentRequired' => ! $this->consented($user),
            'explainAvailable' => $explainReason === null, 'explainReason' => $explainReason ?? 'available',
            'applyMode' => ($config['applyMode'] ?? 'confirm') === 'auto_low_risk' && $this->autoApplyPreference($user) !== 'never' ? 'auto_low_risk' : 'confirm',
        ];
    }

    public function consented(User $user): bool
    {
        return TenantDB::table('ai_consent')->where('user_id', $user->id)->exists();
    }

    public function consentAt(User $user): ?string
    {
        $at = TenantDB::table('ai_consent')->where('user_id', $user->id)->value('accepted_at');

        return $at ? Carbon::parse($at)->toIso8601String() : null;
    }

    public function accept(User $user): void
    {
        TenantDB::table('ai_consent')->insertOrIgnore(TenantDB::stamp(['user_id' => $user->id, 'accepted_at' => now()]));
    }

    public function autoApplyPreference(User $user): string
    {
        return TenantDB::table('ai_preferences')->where('user_id', $user->id)->value('auto_apply') ?? 'organization';
    }

    /** Modo de aplicação escolhido pela organização, sem a preferência pessoal (B17, painel de preferências do F07). */
    public function organizationApplyMode(): string
    {
        return ($this->config()['applyMode'] ?? 'confirm') === 'auto_low_risk' ? 'auto_low_risk' : 'confirm';
    }

    public function saveAutoApplyPreference(User $user, string $preference): void
    {
        TenantDB::table('ai_preferences')->upsert(TenantDB::stamp(['user_id' => $user->id, 'auto_apply' => $preference]), ['user_id'], ['auto_apply']);
    }

    // ------------------------------------------------------------------ F2: conversa

    /** @param array<string,string> $focus */
    public function create(ProcessDefinitionVersion $version, User $user, ?string $sessionId, string $prompt, ?string $adjustmentOf, ?string $regenerateOf, string $origin = 'editor', bool $confirmPersonalData = false, ?string $threadId = null, string $mode = 'ask', array $focus = []): Conversation
    {
        if (! in_array($origin, ['editor', 'new_flow'], true)) {
            throw ApiProblem::validation(['origin' => ['Origem inválida.']]);
        }
        $availability = $this->availability($version, $user);
        $reason = $mode === 'explain' ? $availability['explainReason'] : $availability['reason'];
        // ordem das verificações (B09): autorização, ciência, tamanho, dados pessoais e, por último, o limite do dia
        $limitReached = $reason === 'daily_limit_reached';
        if ($reason !== 'available' && ! $limitReached) {
            match ($reason) {
                'forbidden' => throw ApiProblem::forbidden(),
                'edit_locked' => throw ApiProblem::conflict('Outra pessoa está editando este rascunho.', 'edit_locked'),
                'published_read_only' => throw ApiProblem::conflict('Esta versão já foi publicada e não pode ser alterada.', 'version_not_draft'),
                default => throw ApiProblem::conflict('O agente não está disponível ('.$reason.').', 'ai_unavailable'),
            };
        }
        if ($mode === 'explain' && $origin === 'new_flow') {
            throw ApiProblem::validation(['mode' => ['O modo explicar não está disponível na criação de um fluxo.']]);
        }
        if ($mode === 'ask') {
            $this->locks->assertHolderOrFree($version, $user, $sessionId);
        }
        if ($origin === 'new_flow') {
            $this->assertBlankNewFlow($version, $user);
        }
        if ($availability['consentRequired']) {
            throw ApiProblem::conflict('Registre a ciência sobre os dados enviados ao provedor antes do primeiro uso.', 'ai_consent_required');
        }
        $prompt = trim($prompt);
        $max = (int) $availability['maxPromptCharacters'];
        if ($prompt === '' || mb_strlen($prompt) > $max) {
            throw ApiProblem::validation(['prompt' => ["Escreva o pedido com até $max caracteres."]]);
        }
        // dados pessoais no texto (B09): aviso que a pessoa confirma ou, por configuração, bloqueio; nunca devolve nem registra o valor
        $personal = PersonalDataDetector::scan($prompt);
        if ($personal !== []) {
            if ((bool) config('bpm.ai.block_personal_data')) {
                throw new ApiProblem(422, 'Dados pessoais no pedido', 'A organização não permite dados pessoais no pedido (CPF, CNPJ, e-mail ou telefone). Tire-os do texto e envie de novo.', 'ai_prompt_personal_data_blocked', [], ['types' => $personal]);
            }
            if (! $confirmPersonalData) {
                throw ApiProblem::conflict('Este pedido parece ter dados pessoais (CPF, CNPJ, e-mail ou telefone). Tire-os do texto ou confirme que quer enviá-los ao provedor.', 'ai_prompt_personal_data', ['types' => $personal]);
            }
        }
        if ($adjustmentOf && $regenerateOf) {
            throw ApiProblem::validation(['adjustmentToConversationId' => ['Informe só um: ajuste ou gerar de novo.']]);
        }
        $reference = $adjustmentOf ?? $regenerateOf;
        $parentThread = null;
        if ($reference !== null) {
            $parent = $this->find($version, $user, $reference);
            $parentThread = $parent->thread_id ?? $parent->id;
            $threadId ??= $parentThread;
        }
        if ($limitReached) {
            throw new ApiProblem(429, 'Limite do dia atingido', 'Você já usou os pedidos de hoje ao agente. O limite zera à meia-noite.', 'ai_daily_limit');
        }
        $config = $this->config();
        $resolvedFocus = $focus === [] ? null : AiFocus::resolve($focus, $this->context->build($version, $origin));
        $conversation = $this->appendTurn($version, $user, $threadId, $parentThread, [
            'definition_version_id' => $version->id, 'user_id' => $user->id, 'status' => Conversation::PREPARING, 'provider' => $config['provider'], 'prompt' => $prompt,
            'adjustment_of' => $adjustmentOf, 'regenerated_of' => $regenerateOf, 'origin' => $origin, 'expires_at' => now()->addDays((int) $config['retentionDays']),
            'mode' => $mode, 'focus' => $resolvedFocus,
        ]);
        $this->audit('ai.requested', $version, $user, $conversation, ['adjustment' => (bool) $adjustmentOf, 'regenerate' => (bool) $regenerateOf, 'origin' => $origin, 'mode' => $mode, 'turn' => $conversation->turn, 'hasFocus' => $resolvedFocus !== null]
            + ($personal !== [] ? ['personalDataConfirmed' => true, 'personalDataTypes' => $personal] : []));
        ProcessAiConversation::dispatch($conversation->id)->onConnection(config('bpm.ai.queue_connection'))->onQueue('ai');

        return $conversation;
    }

    /** @param array<string,mixed> $attributes */
    private function appendTurn(ProcessDefinitionVersion $version, User $user, ?string $threadId, ?string $parentThread, array $attributes): Conversation
    {
        $conversation = new Conversation($attributes);
        $conversation->id = $conversation->newUniqueId();
        if ($threadId === null) {
            $conversation->thread_id = $conversation->id;
            $conversation->turn = 1;
            $conversation->save();

            return $conversation;
        }

        return DB::transaction(function () use ($version, $user, $threadId, $parentThread, $conversation): Conversation {
            // Serializa pedidos simultâneos da mesma pessoa mesmo depois que o primeiro turno expirar.
            User::whereKey($user->id)->lockForUpdate()->first();
            $owned = Conversation::where('definition_version_id', $version->id)->where('user_id', $user->id);
            $latest = (clone $owned)->where('thread_id', $threadId)->orderByDesc('turn')->first();
            if ($latest === null) {
                // A API da versão anterior pode gravar uma conversa entre a migration e a troca de imagem.
                $latest = $owned->whereNull('thread_id')->whereKey($threadId)->first()
                    ?? throw ApiProblem::notFound('Conversa não encontrada.');
                $latest->update(['thread_id' => $threadId]);
            }
            if ($parentThread !== null && $threadId !== $parentThread) {
                throw ApiProblem::validation(['threadId' => ['Informe o fio da conversa que quer ajustar ou gerar de novo.']]);
            }
            $conversation->thread_id = $threadId;
            $conversation->turn = $latest->turn + 1;
            $conversation->save();

            return $conversation;
        });
    }

    /**
     * "Fluxo novo" só vale para o esqueleto de fábrica (`FlowFactory::create`): versão 1 em rascunho, exatamente as etapas
     * `inicio`, `etapa_1` e `fim`, formulário da `etapa_1` sem componentes, e quem pede é quem criou o fluxo.
     */
    private function assertBlankNewFlow(ProcessDefinitionVersion $version, User $user): void
    {
        $stages = Stage::where('definition_version_id', $version->id)->with('form')->get()->keyBy('stage_key');
        $keys = $stages->keys()->sort()->values()->all();
        $blank = $version->version === 1 && $version->isDraft() && $keys === ['etapa_1', 'fim', 'inicio']
            && (array) ($stages['etapa_1']->form?->schema['components'] ?? []) === []
            && $version->catalog->created_by === $user->id;
        if (! $blank) {
            throw ApiProblem::validation(['origin' => ['Esta opção só vale para um fluxo recém-criado e ainda em branco.']]);
        }
    }

    /** Trabalho da fila `ai`: chama o provedor, valida e grava a proposta (ou o motivo de não haver). */
    public function process(string $id): void
    {
        $conversation = Conversation::find($id);
        if (! $conversation || $conversation->status !== Conversation::PREPARING) {
            return;
        }
        $version = ProcessDefinitionVersion::find($conversation->definition_version_id);
        $user = User::find($conversation->user_id);
        if (! $version || ! $user) {
            return;
        }
        $marker = $conversation->provider === 'mock' ? MockProvider::marker($conversation->prompt) : null;
        if ($marker === 'preparing') {
            return; // o estado simulado "preparando" fica até alguém cancelar
        }
        $previous = null;
        $explain = $conversation->mode === 'explain';
        if ($conversation->adjustment_of && ($before = Conversation::where('user_id', $user->id)->where('definition_version_id', $version->id)->where('expires_at', '>=', now())->find($conversation->adjustment_of))) {
            $previous = ['summary' => $before->proposal['summary'] ?? $before->response_text, 'items' => array_map(fn ($i) => ['type' => $i['type'], 'label' => $i['label']], (array) ($before->proposal['items'] ?? []))];
            if (config('bpm.ai.block_personal_data') && PersonalDataDetector::scan((string) json_encode($previous, JSON_UNESCAPED_UNICODE)) !== []) {
                $previous = null;
            }
        }
        $threadHistory = AiThreadHistory::before($conversation);
        $revision = AiContextBuilder::revision($version);
        $config = $this->config();
        // medição (B01): só números e rótulos; o modelo vem da configuração e a resposta do driver pode confirmá-lo
        $metrics = ['model' => mb_substr((string) ($config['provider'] === 'mock' ? 'mock' : $config['model']), 0, 80), 'prompt_version' => AiPrompt::VERSION];
        $newFlow = $conversation->origin === 'new_flow';
        $maxTokens = $newFlow ? (int) config('bpm.ai.new_flow_max_output_tokens', 8000) : 4000;
        $maxOperations = $newFlow ? AiProposalValidator::MAX_OPERATIONS_NEW_FLOW : AiProposalValidator::MAX_OPERATIONS;
        $started = hrtime(true);
        $attempts = 1;
        $usedFallback = null;
        $active = $config;
        $reserve = false;
        $settled = null;
        try {
            $draft = $this->context->build($version, (string) $conversation->origin);
            $focus = null;
            try {
                $focus = AiFocus::resolve($conversation->focus ?? [], $draft);
            } catch (ApiProblem) {
                // O foco existia ao criar o pedido e foi removido antes de a fila processá-lo.
            }
            if ($focus !== null) {
                $draft['focus'] = $focus;
            }
            if ($explain) {
                $draft['mode'] = 'explain';
            }
            // O servidor valida contra o contexto completo; só o que vai ao provedor é compactado (B13).
            $focusStages = array_values(array_intersect_key($focus ?? [], array_flip(['stageKey', 'routeFrom', 'routeTo'])));
            ['context' => $sent, 'compacted' => $compacted] = $this->compactor->compact($draft, $conversation->prompt, $focusStages);
            $metrics['context_compacted'] = $compacted;
            try {
                $answer = $this->ask($config, false, $conversation->prompt, $draft, $sent, $previous, $maxTokens, $threadHistory);
            } catch (AiProviderException $primaryFailure) {
                $fallback = $this->usableFallback($config, $primaryFailure);
                if ($fallback === null) {
                    throw $primaryFailure;
                }
                // uma única tentativa na reserva; se ela também falhar, vale a última falha
                $attempts = 2;
                $active = $fallback;
                $reserve = true;
                $metrics['model'] = mb_substr((string) ($fallback['provider'] === 'mock' ? 'mock' : $fallback['model']), 0, 80);
                $started = hrtime(true);
                $answer = $this->ask($fallback, true, $conversation->prompt, $draft, $sent, $previous, $maxTokens, $threadHistory);
                $usedFallback = ['provider' => $fallback['provider'], 'primaryProvider' => $config['provider'], 'primaryCode' => $primaryFailure->errorCode];
            }
            // autocorreção (B11): no máximo uma segunda chamada, com a recusa do validador ou os erros novos da simulação
            $settled = $explain
                ? ['answer' => $answer, 'update' => $this->explanation($answer), 'correction' => null]
                : $this->settle($answer, $draft, $revision, $marker === 'stale', $maxOperations, $version, $user, fn (string $note) => $this->ask($active, $reserve, $conversation->prompt."\n\n".$note, $draft, $sent, $previous, $maxTokens, $threadHistory), $marker !== 'invalid');
            $update = $settled['update'];
            if ($conversation->turn > 1 && ($settled['answer']['model'] ?? null) === 'mock' && ! empty($update['response_text'])) {
                $update['response_text'] = "Turno {$conversation->turn}. ".$update['response_text'];
            }
            $metrics = $this->metricsOf($settled['answer'], $metrics, $started);
            if ($settled['correction'] !== null) {
                $update['corrected'] = (bool) $settled['correction']['succeeded'];
                $update['correction'] = $settled['correction'];
            }
            if ($usedFallback !== null) {
                $update['provider'] = $usedFallback['provider'];
                $update['used_fallback'] = true;
            }
        } catch (AiContextTooLarge) {
            // nem compactado ao máximo o rascunho cabe: nada foi enviado ao provedor e o pedido não consome a cota
            $update = ['status' => Conversation::INVALID, 'response_text' => 'O fluxo é grande demais para um único pedido. Aponte uma etapa ou peça por partes.', 'error_code' => 'context_too_large'];
        } catch (AiProviderException $e) {
            $metrics['latency_ms'] = $this->elapsedMs($started); // sem resposta: só modelo, versão do prompt e tempo
            $update = $e->errorCode === 'incomplete_response'
                // JSON cortado no limite de tokens: não é falha do provedor, é um pedido grande demais para uma resposta só
                ? ['status' => Conversation::INVALID, 'response_text' => 'A resposta veio incompleta. Peça um fluxo menor ou tente de novo.', 'error_code' => 'invalid_proposal']
                : ['status' => $e->errorCode === 'throttled' ? Conversation::LIMIT_REACHED : Conversation::PROVIDER_UNAVAILABLE, 'error_code' => $e->errorCode];
        }
        $update += $metrics + [];
        $update['attempts'] = $attempts;
        if (in_array($update['status'], self::COUNTED, true) && ($update['error_code'] ?? null) !== 'context_too_large') {
            $update['counted_at'] = now();
        }
        // cancelada enquanto o provedor respondia: o resultado é descartado
        $updated = DB::transaction(function () use ($id, $update, $version, $user): int {
            $saved = Conversation::whereKey($id)->where('status', Conversation::PREPARING)->update($this->encode($update));
            if ($saved && $update['status'] === Conversation::PROPOSAL) {
                $conversation = Conversation::findOrFail($id);
                $this->audit('ai.proposed', $version, $user, $conversation, ['items' => count($update['proposal']['items']), 'toolCalls' => (int) ($update['tool_calls'] ?? 0)]);
                $this->tryAutoApply($conversation, $version, $user);
            }

            return $saved;
        });
        if ($updated && $usedFallback !== null) {
            $this->audit('ai.fallback_used', $version, $user, $conversation, ['primaryProvider' => $usedFallback['primaryProvider'], 'primaryCode' => $usedFallback['primaryCode'], 'fallbackProvider' => $usedFallback['provider']]);
        }
        if ($updated && ($update['correction'] ?? null) !== null) {
            $this->audit('ai.self_corrected', $version, $user, $conversation, ['reason' => $update['correction']['reason'], 'result' => $update['correction']['succeeded'] ? 'ok' : 'failed']);
        }
    }

    private function tryAutoApply(Conversation $conversation, ProcessDefinitionVersion $version, User $user): void
    {
        $config = $this->config();
        $reason = match (true) {
            ! $config['enabled'] || ! self::canUse($user) || ($config['applyMode'] ?? 'confirm') !== 'auto_low_risk' => 'organization_off',
            $this->autoApplyPreference($user) === 'never' => 'person_opted_out',
            default => self::autoApplyItemsReason((array) $conversation->proposal['items']),
        };
        if ($reason !== null) {
            $conversation->update(['auto_apply_reason' => $reason]);

            return;
        }

        // Verificações de pré-aplicação
        DraftEditLock::whereKey($version->id)->lockForUpdate()->first();
        $version = ProcessDefinitionVersion::whereKey($version->id)->lockForUpdate()->firstOrFail();
        $lock = $this->locks->active($version);
        if (! $version->isDraft() || ($lock !== null && $lock->user_id !== $user->id)) {
            $conversation->update(['auto_apply_reason' => 'locked']);

            return;
        }
        if ($this->refresh($conversation, $version)->status === Conversation::STALE) {
            return;
        }
        $errors = $this->newErrors($version, $user, ['proposal' => $conversation->proposal], all: true);
        if ($errors !== []) {
            $conversation->update(['auto_apply_reason' => 'new_errors']);

            return;
        }
        // Elegível: aplicar automaticamente
        $this->applyProposal($version, $user, $conversation, array_column($conversation->proposal['items'], 'id'), automatic: true);
    }

    /** @param list<array<string,mixed>> $items */
    public static function autoApplyItemsReason(array $items): ?string
    {
        $hasChange = false;
        // primeiro o tipo das operações (estrutura é sempre revisão), depois as pendências
        foreach ($items as $item) {
            $op = $item['op'];
            if ($op['op'] === 'note') {
                continue;
            }
            $allowed = match ($op['op']) {
                'rename_stage' => ['op', 'stage', 'name', 'description'],
                'update_form_field' => ['op', 'stage', 'key', 'label', 'description', 'placeholder'],
                default => [],
            };
            if (array_diff(array_keys($op), $allowed) !== []) {
                return 'not_low_risk';
            }
            $hasChange = true;
        }
        foreach ($items as $item) {
            if (! empty($item['pending'])) {
                return 'has_pending';
            }
        }

        return $hasChange ? null : 'not_low_risk';
    }

    /** Erros do validador de rascunho que a correção tenta resolver: estrutura do fluxo e referências inválidas. O resto (grupo, contingência, formulário vazio…) é pendência de projeto, já avisada no item. */
    private const CORRECTABLE = [
        'no_outgoing', 'no_incoming', 'no_path_to_end', 'unreachable', 'end_with_outgoing', 'multiple_outgoing', 'multiple_defaults', 'start_count', 'end_missing',
        'condition_field', 'condition_field_type', 'condition_invalid', 'condition_value', 'condition_numeric', 'parallel_condition', 'timer_field', 'timer_duration', 'due_target',
    ];

    /**
     * Valida a resposta e, se o validador a recusa (`invalid`, nunca `unsupported`) ou se a proposta deixaria erro novo no fluxo, faz UMA
     * nova chamada com a mensagem do servidor (B11). Devolve a resposta (somando as duas chamadas), o estado da conversa e, se houve
     * tentativa, `correction` com motivo, frase curta e se deu certo.
     *
     * @param  array<string,mixed>  $answer
     * @param  array<string,mixed>  $draft
     * @param  callable(string):array<string,mixed>  $retry  chama o provedor de novo com a mensagem do servidor
     * @return array{answer:array<string,mixed>, update:array<string,mixed>, correction:?array{reason:string,summary:string,succeeded:bool}}
     */
    public function settle(array $answer, array $draft, int $revision, bool $stale, int $maxOperations, ProcessDefinitionVersion $version, User $user, callable $retry, bool $correct = true): array
    {
        $update = $this->interpretAndAssess($answer, $draft, $revision, $stale, $maxOperations, $version, $user);
        if (! $correct || ! (bool) config('bpm.ai.self_correction', true)) {
            return ['answer' => $answer, 'update' => $update, 'correction' => null];
        }
        $errors = [];
        $ask = false;
        if ($update['status'] === Conversation::INVALID && ($update['error_code'] ?? null) === 'invalid_proposal' && trim((string) ($update['response_text'] ?? '')) !== '') {
            $reason = 'rejected';
            $detail = trim((string) $update['response_text']);
            $ask = AiProposalValidator::isDesignChoice($detail);
            $note = $ask
                ? 'A proposta foi recusada: «'.$detail.'». Isso é uma escolha de desenho do fluxo, que só a pessoa pode fazer: NÃO devolva outra proposta nem repita a recusa. Responda com "operations": [] e, em "text", apenas explique em uma ou duas frases, pelos nomes das etapas do pedido, o que o BPM não aceita e por quê. NÃO liste caminhos nem alternativas e NÃO faça perguntas: a tela já mostra as opções para a pessoa escolher.'
                : 'A proposta foi recusada: «'.$detail.'». Devolva a proposta corrigida usando só chaves e valores que existem.';
        } elseif ($update['status'] === Conversation::PROPOSAL && ($errors = $this->newErrors($version, $user, $update)) !== []) {
            $reason = 'new_errors';
            $detail = $errors[0]['message'];
            $note = 'Ao ser aplicada, a proposta deixaria o fluxo com erro: '.implode(' ', array_map(fn ($e) => '«'.$e['message'].'»', $errors)).' Devolva a proposta corrigida.';
        } else {
            return ['answer' => $answer, 'update' => $update, 'correction' => null];
        }

        // o payload distingue a pergunta da correção; o fluxo abaixo continua tratando as duas como `rejected`
        $payloadReason = $ask ? 'asked' : $reason;
        $summary = match (true) {
            $ask => 'A primeira resposta foi recusada ('.rtrim(mb_substr($detail, 0, 160), '. ').'); o agente perguntou como seguir.',
            $reason === 'rejected' => 'A primeira resposta foi recusada ('.rtrim(mb_substr($detail, 0, 160), '. ').'); o agente corrigiu.',
            default => 'A primeira resposta deixaria o fluxo com erro ('.rtrim(mb_substr($detail, 0, 160), '. ').'); o agente corrigiu.',
        };
        try {
            $second = $retry($note);
        } catch (AiProviderException) {
            // a segunda chamada falhou: vale o resultado da primeira, sem derrubar o pedido
            return ['answer' => $answer, 'update' => $update, 'correction' => ['reason' => $payloadReason, 'summary' => $summary, 'succeeded' => false]];
        }
        $merged = $this->mergeAnswers($answer, $second);
        $again = $this->interpretAndAssess($second, $draft, $revision, $stale, $maxOperations, $version, $user);
        $newErrors = $again['status'] === Conversation::PROPOSAL ? $this->newErrors($version, $user, $again) : [];
        if ($again['status'] === Conversation::PROPOSAL && $newErrors === []) {
            return ['answer' => $merged, 'update' => $again, 'correction' => ['reason' => $payloadReason, 'summary' => $summary, 'succeeded' => true]];
        }
        if ($ask && $again['status'] === Conversation::TEXT_ONLY && trim((string) ($again['response_text'] ?? '')) !== '') {
            // a pergunta é o resultado esperado aqui: a pessoa escolhe como desenhar o fluxo e pede de novo
            return ['answer' => $merged, 'update' => $again, 'correction' => ['reason' => $payloadReason, 'summary' => $summary, 'succeeded' => true]];
        }
        $failed = ['reason' => $payloadReason, 'summary' => $summary, 'succeeded' => false];
        if ($reason === 'rejected') {
            // a segunda recusa (ou a resposta só em texto) é o que a pessoa vê
            return ['answer' => $merged, 'update' => $again, 'correction' => $failed];
        }

        // a correção também deixou erro novo: a proposta original chega, com os erros nos itens afetados (a pessoa decide)
        return ['answer' => $merged, 'update' => $this->withPendingErrors($update, $errors), 'correction' => $failed];
    }

    /**
     * @param  array<string,mixed>  $answer
     * @param  array<string,mixed>  $draft
     * @return array<string,mixed>
     */
    private function interpretAndAssess(array $answer, array $draft, int $revision, bool $stale, int $maxOperations, ProcessDefinitionVersion $version, User $user): array
    {
        $update = $this->interpret($answer, $draft, $revision, $stale, $maxOperations);

        return $update['status'] === Conversation::PROPOSAL ? $this->withImpact($update, $version, $user) : $update;
    }

    /**
     * Simula a proposta (itens marcados) no rascunho, numa transação desfeita, e devolve os erros NOVOS do validador de rascunho que a
     * correção sabe resolver (até 5). Nada persiste e nada é despachado: a mesma técnica da remoção (B07).
     *
     * @param  array<string,mixed>  $update
     * @return list<array{message:string,stageKey:?string}>
     */
    private function newErrors(ProcessDefinitionVersion $version, User $user, array $update, bool $all = false): array
    {
        $ops = array_values(array_map(fn ($i) => $i['op'], array_filter((array) $update['proposal']['items'], fn ($i) => ($i['selected'] ?? true) !== false && ($i['type'] ?? '') !== 'text')));
        if ($ops === []) {
            return [];
        }
        [$after, $failure] = $this->impact->simulate($version, $user, $ops);
        if ($failure !== null) {
            return [['message' => rtrim($failure, '. ').'.', 'stageKey' => null]];
        }
        // erro já existente conta pelo código e pela etapa, não pelo texto: o nome da etapa pode mudar na própria proposta
        $known = [];
        foreach ((new FlowValidator)->validate(FlowGraph::load($version)) as $p) {
            $key = $p['code'].'|'.($p['stageKey'] ?? '');
            $known[$key] = ($known[$key] ?? 0) + 1;
        }
        $out = [];
        $seen = [];
        foreach ((array) $after as $p) {
            if ($p['severity'] !== 'error' || ! ($all || in_array($p['code'], self::CORRECTABLE, true))) {
                continue;
            }
            $key = $p['code'].'|'.($p['stageKey'] ?? '');
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            if ($seen[$key] > ($known[$key] ?? 0)) {
                $out[] = ['message' => (string) $p['message'], 'stageKey' => $p['stageKey'] ?? null];
            }
        }

        return array_slice($out, 0, 5);
    }

    /**
     * @param  array<string,mixed>  $update
     * @param  list<array{message:string,stageKey:?string}>  $errors
     * @return array<string,mixed>
     */
    private function withPendingErrors(array $update, array $errors): array
    {
        $items = (array) $update['proposal']['items'];
        foreach ($errors as $e) {
            $target = 0;
            foreach ($items as $n => $item) {
                if ($e['stageKey'] !== null && (($item['preview']['stageKey'] ?? null) === $e['stageKey'] || ($item['op']['stage'] ?? null) === $e['stageKey'])) {
                    $target = $n;
                    break;
                }
            }
            $items[$target]['pending'][] = $e['message'];
        }
        $update['proposal']['items'] = $items;

        return $update;
    }

    /**
     * Soma as duas chamadas: tokens (inclusive de cache), latência, consultas de ferramenta; o modelo é o da última.
     *
     * @param  array<string,mixed>  $first
     * @param  array<string,mixed>  $second
     * @return array<string,mixed>
     */
    private function mergeAnswers(array $first, array $second): array
    {
        $usage = null;
        foreach ([$first['usage'] ?? null, $second['usage'] ?? null] as $u) {
            if (! is_array($u)) {
                continue;
            }
            $usage ??= ['inputTokens' => 0, 'outputTokens' => 0];
            foreach (['inputTokens', 'outputTokens', 'cacheRead', 'cacheWrite'] as $key) {
                if (isset($u[$key])) {
                    $usage[$key] = (int) ($usage[$key] ?? 0) + (int) $u[$key];
                }
            }
        }
        $names = (array) ($first['toolNames'] ?? []);
        foreach ((array) ($second['toolNames'] ?? []) as $name => $n) {
            $names[$name] = (int) ($names[$name] ?? 0) + (int) $n;
        }

        return [
            'usage' => $usage, 'model' => $second['model'] ?? $first['model'] ?? null,
            'latencyMs' => isset($first['latencyMs']) || isset($second['latencyMs']) ? (int) ($first['latencyMs'] ?? 0) + (int) ($second['latencyMs'] ?? 0) : null,
            'toolCalls' => (int) ($first['toolCalls'] ?? 0) + (int) ($second['toolCalls'] ?? 0), 'toolNames' => $names,
            'toolsFallback' => (bool) ($first['toolsFallback'] ?? false) || (bool) ($second['toolsFallback'] ?? false),
        ] + $second;
    }

    /**
     * Chama o provedor: com o laço de ferramentas de leitura (B10) quando o driver suporta e `BPM_AI_TOOL_MODE` é `auto`; senão, ou se o
     * provedor recusar as ferramentas (400/422 ou resposta vazia), em chamada única, como sempre. A recusa é lembrada por 1 hora para
     * aquele provedor e modelo, e o pedido nunca falha por causa disso.
     *
     * @param  array<string,mixed>  $config  configuração do provedor (principal ou reserva)
     * @param  array<string,mixed>  $draft
     * @param  array<string,mixed>|null  $previous
     * @param  list<array<string,mixed>>  $threadHistory
     * @return array<string,mixed> resposta do driver mais `toolCalls`, `toolNames` e `toolsFallback`
     */
    private function ask(array $config, bool $reserve, string $prompt, array $draft, array $sent, ?array $previous, int $maxTokens, array $threadHistory): array
    {
        $provider = $this->providers->make($config, $reserve);
        $fellBack = false;
        if ((string) config('bpm.ai.tool_mode', 'auto') === 'auto' && $provider->supportsTools($prompt)) {
            $remembered = TenantCache::prefix().'bpm:ai:tools-off:'.md5((string) ($config['provider'] ?? '').'|'.(string) ($config['model'] ?? ''));
            if (Cache::has($remembered)) {
                $fellBack = true;
            } else {
                try {
                    return $this->loop->run($provider, $prompt, $draft, $previous, $maxTokens, null, $sent, $threadHistory) + ['toolsFallback' => false];
                } catch (AiProviderException $e) {
                    if ($e->errorCode !== 'tools_unsupported') {
                        throw $e;
                    }
                    Cache::put($remembered, true, 3600);
                    $fellBack = true;
                }
            }
        }

        return $provider->complete($prompt, $sent, $previous, $maxTokens, $threadHistory) + ['toolCalls' => 0, 'toolNames' => [], 'toolsFallback' => $fellBack];
    }

    /** @param array<string,mixed> $answer
     * @return array{status:string,response_text:string}
     */
    public function explanation(array $answer): array
    {
        $text = trim((string) ($answer['text'] ?? ''));

        return ['status' => Conversation::TEXT_ONLY, 'response_text' => $text !== '' ? $text : 'O agente não retornou uma explicação. Tente pedir de outra forma.'];
    }

    /**
     * A reserva só entra para falha do provedor (provider_error, timeout, throttled), ligada, com teste vigente e, se for real,
     * com a trava BPM_AI_REAL_PROVIDERS liberada e chave cadastrada. Devolve a configuração dela ou null.
     *
     * @param  array<string,mixed>  $config
     * @return array<string,mixed>|null
     */
    private function usableFallback(array $config, AiProviderException $failure): ?array
    {
        $fallback = $config['fallback'] ?? null;
        if (! is_array($fallback) || empty($fallback['enabled']) || ! in_array($failure->errorCode, AiAgentSettings::FALLBACK_CODES, true) || ! AiAgentSettings::testIsCurrent($fallback)) {
            return null;
        }
        if (($fallback['provider'] ?? 'mock') !== 'mock' && (! (bool) config('bpm.ai.real_providers') || empty($fallback['secretRef']))) {
            return null;
        }

        return $fallback;
    }

    /**
     * Decide o estado de uma resposta do provedor (a mesma regra da produção e da avaliação `bpm:ai-eval`): só texto, não
     * suportado, recusada pelo validador ou proposta. Tudo ou nada: qualquer operação inválida recusa a resposta inteira.
     *
     * @param  array<string,mixed>  $answer  resposta do driver
     * @param  array<string,mixed>  $draft  AiContextBuilder::build
     * @return array<string,mixed> colunas de ai_conversation (status, response_text, proposal...)
     */
    public function interpret(array $answer, array $draft, int $revision, bool $stale = false, int $maxOperations = AiProposalValidator::MAX_OPERATIONS): array
    {
        try {
            if (! empty($answer['unsupported'])) {
                return ['status' => Conversation::UNSUPPORTED, 'response_text' => $answer['text'], 'error_code' => 'unsupported_operation'];
            }
            if ($answer['operations'] === []) {
                return ['status' => Conversation::TEXT_ONLY, 'response_text' => $answer['text']];
            }
            $items = $this->validator->validate($answer['operations'], $draft, $maxOperations);

            return ['status' => Conversation::PROPOSAL, 'response_text' => $answer['text'], 'base_revision' => $stale ? -1 : $revision,
                'proposal' => ['baseRevision' => $revision, 'summary' => $answer['text'], 'items' => $items]];
        } catch (AiProposalRejected $e) {
            return $e->kind === 'unsupported'
                ? ['status' => Conversation::UNSUPPORTED, 'response_text' => $e->getMessage(), 'error_code' => 'unsupported_operation']
                : ['status' => Conversation::INVALID, 'response_text' => $e->getMessage(), 'error_code' => 'invalid_proposal'];
        }
    }

    /**
     * Remoções (B07): calcula o impacto de cada uma contra o rascunho (simulação desfeita) e preenche `preview.references` e `pending`.
     * Se alguma deixaria o fluxo quebrado, a proposta inteira vira `invalid` com a lista do que quebraria.
     *
     * @param  array<string,mixed>  $update  colunas de ai_conversation (status proposal)
     * @return array<string,mixed>
     */
    public function withImpact(array $update, ProcessDefinitionVersion $version, User $user): array
    {
        try {
            $update['proposal']['items'] = $this->impact->assess($version, $user, (array) $update['proposal']['items']);

            return $update;
        } catch (AiProposalRejected $e) {
            return ['status' => Conversation::INVALID, 'response_text' => $e->getMessage(), 'error_code' => 'invalid_proposal'];
        }
    }

    /**
     * @param  array<string,mixed>  $answer  resposta do driver
     * @param  array<string,mixed>  $metrics
     * @return array<string,mixed>
     */
    private function metricsOf(array $answer, array $metrics, int|float $started): array
    {
        if (is_string($answer['model'] ?? null) && $answer['model'] !== '') {
            $metrics['model'] = mb_substr($answer['model'], 0, 80);
        }
        $metrics['latency_ms'] = isset($answer['latencyMs']) ? max(0, (int) $answer['latencyMs']) : $this->elapsedMs($started);
        if (is_array($answer['usage'] ?? null)) {
            $metrics['input_tokens'] = max(0, (int) ($answer['usage']['inputTokens'] ?? 0));
            $metrics['output_tokens'] = max(0, (int) ($answer['usage']['outputTokens'] ?? 0));
            $metrics['cache_read_tokens'] = isset($answer['usage']['cacheRead']) ? max(0, (int) $answer['usage']['cacheRead']) : null;
            $metrics['cache_write_tokens'] = isset($answer['usage']['cacheWrite']) ? max(0, (int) $answer['usage']['cacheWrite']) : null;
        }

        $metrics['tool_calls'] = max(0, (int) ($answer['toolCalls'] ?? 0));
        $metrics['tool_names'] = (array) ($answer['toolNames'] ?? []);
        $metrics['tools_fallback'] = (bool) ($answer['toolsFallback'] ?? false);

        return $metrics;
    }

    private function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }

    /**
     * @param  array<string,mixed>  $update
     * @return array<string,mixed>
     */
    private function encode(array $update): array
    {
        foreach (['proposal', 'stale_by', 'applied', 'tool_names', 'correction'] as $json) {
            if (array_key_exists($json, $update) && $update[$json] !== null) {
                $update[$json] = json_encode($update[$json], JSON_UNESCAPED_UNICODE);
            }
        }
        $update['updated_at'] = now();

        return $update;
    }

    public function find(ProcessDefinitionVersion $version, User $user, string $id): Conversation
    {
        $conversation = Conversation::where('definition_version_id', $version->id)->where('user_id', $user->id)->whereKey($id)->first()
            ?? throw ApiProblem::notFound('Conversa não encontrada.');

        return $this->refresh($conversation, $version);
    }

    /** @return list<Conversation> */
    public function list(ProcessDefinitionVersion $version, User $user): array
    {
        return Conversation::where('definition_version_id', $version->id)->where('user_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()
            ->map(fn (Conversation $c) => $this->refresh($c, $version))->all();
    }

    /** Proposta cuja revisão do rascunho mudou vira "desatualizada" (aplicar fica bloqueado). */
    private function refresh(Conversation $conversation, ProcessDefinitionVersion $version): Conversation
    {
        if ($conversation->status !== Conversation::PROPOSAL || $conversation->base_revision === AiContextBuilder::revision($version)) {
            return $conversation;
        }
        $last = Event::where('definition_version_id', $version->id)->where('area', '!=', Event::AREA_EDIT)->orderByDesc('seq')->first();
        $by = $last ? ['name' => User::whereKey($last->user_id)->value('name') ?? 'Usuário removido', 'changedAt' => $last->at->toIso8601String()] : ['name' => 'Outra pessoa', 'changedAt' => now()->toIso8601String()];
        $conversation->update(['status' => Conversation::STALE, 'stale_by' => $by]);

        return $conversation;
    }

    /** @return array<string,mixed> forma pública (AiConversation); `op` e `dependsOn` ficam no servidor */
    /**
     * Aspas curvas (“ ”) em todo texto que vai à tela, como no resto do produto: os textos do servidor são escritos com aspas retas e
     * trocados aqui, em pares (abre, fecha). Um número ímpar de aspas deixa a última como está.
     */
    public static function typographic(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => self::typographic($v), $value);
        }
        if (! is_string($value) || ! str_contains($value, '"')) {
            return $value;
        }
        $open = true;
        $count = substr_count($value, '"');
        $seen = 0;

        return (string) preg_replace_callback('/"/', function () use (&$open, &$seen, $count) {
            $seen++;
            if ($count % 2 === 1 && $seen === $count) {
                return '"';
            }
            $quote = $open ? '“' : '”';
            $open = ! $open;

            return $quote;
        }, $value);
    }

    public function present(Conversation $c): array
    {
        $proposal = $c->proposal ? [
            'baseRevision' => $c->proposal['baseRevision'], 'summary' => $c->proposal['summary'],
            'items' => array_map(fn ($i) => array_diff_key($i, ['op' => 1, 'dependsOn' => 1]), $c->proposal['items']),
        ] : null;
        if ($proposal && $c->status !== Conversation::PROPOSAL && $c->status !== Conversation::STALE && $c->status !== Conversation::APPLIED) {
            $proposal = null;
        }

        return [
            'id' => $c->id, 'status' => $c->status, 'origin' => $c->origin ?? 'editor', 'prompt' => $c->prompt, 'responseText' => self::typographic($c->response_text), 'proposal' => self::typographic($proposal),
            'threadId' => $c->thread_id ?? $c->id, 'turn' => $c->turn ?? 1, 'mode' => $c->mode ?? 'ask', 'focus' => $c->focus,
            'autoApplied' => (bool) (is_array($c->applied) && ($c->applied['automatic'] ?? false)), 'eligibleForAutoApply' => (bool) (is_array($c->applied) && ($c->applied['automatic'] ?? false)),
            'autoApplyReason' => $c->auto_apply_reason,
            'staleBy' => $c->stale_by, 'applied' => $c->applied, 'errorCode' => $c->error_code, 'usedFallback' => (bool) $c->used_fallback,
            'corrected' => (bool) $c->corrected, 'correction' => $c->corrected ? array_intersect_key((array) $c->correction, ['reason' => 1, 'summary' => 1]) : null,
            'createdAt' => $c->created_at->toIso8601String(), 'updatedAt' => $c->updated_at->toIso8601String(),
        ];
    }

    public function cancel(ProcessDefinitionVersion $version, User $user, string $id): void
    {
        $conversation = $this->find($version, $user, $id);
        $n = Conversation::whereKey($conversation->id)->where('status', Conversation::PREPARING)->update(['status' => Conversation::CANCELLED, 'updated_at' => now()]);
        if (! $n) {
            throw ApiProblem::conflict('Só dá para cancelar um pedido que ainda está sendo preparado.', 'ai_not_cancellable');
        }
    }

    public function discard(ProcessDefinitionVersion $version, User $user, string $id): void
    {
        $conversation = $this->find($version, $user, $id);
        if (! in_array($conversation->status, self::DISCARDABLE, true)) {
            throw ApiProblem::conflict('Esta conversa não pode ser descartada agora.', 'ai_not_discardable');
        }
        $conversation->update(['status' => Conversation::DISCARDED]);
        $this->audit('ai.discarded', $version, $user, $conversation, []);
    }

    /**
     * @param  list<string>  $selected
     * @return array{conversation:array<string,mixed>,validation:array{valid:bool,problems:list<array<string,mixed>>}}
     */
    public function apply(ProcessDefinitionVersion $version, User $user, ?string $sessionId, string $id, array $selected): array
    {
        $conversation = $this->find($version, $user, $id);
        if ($conversation->status === Conversation::STALE) {
            throw ApiProblem::conflict('O rascunho mudou depois da proposta. Gere a proposta de novo.', 'ai_proposal_stale', ['staleBy' => $conversation->stale_by]);
        }
        if ($conversation->status !== Conversation::PROPOSAL) {
            throw ApiProblem::conflict('Esta conversa não tem uma proposta para aplicar.', 'ai_not_applicable');
        }
        if (! $version->isDraft()) {
            throw ApiProblem::conflict('Esta versão já foi publicada e não pode ser alterada.', 'version_not_draft');
        }
        $this->locks->assertHolder($version, $user, $sessionId);

        return DB::transaction(function () use ($version, $user, $id, $selected, $sessionId): array {
            $conversation = Conversation::whereKey($id)->lockForUpdate()->firstOrFail();
            DraftEditLock::whereKey($version->id)->lockForUpdate()->first();
            $version = ProcessDefinitionVersion::whereKey($version->id)->lockForUpdate()->firstOrFail();
            if (! $version->isDraft()) {
                throw ApiProblem::conflict('Esta versão já foi publicada e não pode ser alterada.', 'version_not_draft');
            }
            $this->locks->assertHolder($version, $user, $sessionId);
            if ($conversation->status === Conversation::STALE || ($conversation->status === Conversation::PROPOSAL && $conversation->base_revision !== AiContextBuilder::revision($version))) {
                throw ApiProblem::conflict('O rascunho mudou depois da proposta. Gere a proposta de novo.', 'ai_proposal_stale');
            }
            if ($conversation->status !== Conversation::PROPOSAL) {
                throw ApiProblem::conflict('Esta conversa não tem uma proposta para aplicar.', 'ai_not_applicable');
            }

            return $this->applyProposal($version, $user, $conversation, $selected);
        });
    }

    /**
     * @param  list<string>  $selected
     * @return array{conversation:array<string,mixed>,validation:array{valid:bool,problems:list<array<string,mixed>>}}
     */
    private function applyProposal(ProcessDefinitionVersion $version, User $user, Conversation $conversation, array $selected, bool $automatic = false): array
    {
        $items = collect((array) $conversation->proposal['items'])->keyBy('id');
        if (array_diff($selected, $items->keys()->all()) !== []) {
            throw ApiProblem::validation(['selectedItemIds' => ['Há itens que não fazem parte da proposta.']]);
        }
        $chosen = $items->only($selected);
        foreach ($chosen as $item) {
            if (array_diff($item['dependsOn'], $selected) !== []) {
                throw ApiProblem::validation(['selectedItemIds' => ['O item "'.$item['label'].'" depende de uma etapa nova que não foi selecionada.']]);
            }
        }
        $changes = $chosen->filter(fn ($i) => $i['type'] !== 'text');
        if ($changes->isEmpty()) {
            throw ApiProblem::validation(['selectedItemIds' => ['Selecione ao menos uma mudança para aplicar.']]);
        }
        $skipped = [];
        foreach ($items->values() as $n => $item) {
            if (! in_array($item['id'], $selected, true)) {
                $skipped[] = ['number' => $n + 1, 'title' => $item['label'], 'reason' => 'not_selected'];
            }
        }
        $count = $changes->count();
        $summary = 'Agente: aplicou '.$count.' '.($count === 1 ? 'mudança proposta' : 'mudanças propostas').'.';
        $auto = $automatic ? ['automatic' => true] : [];
        $meta = ['agent' => ['itemCount' => $count, 'itemTitles' => $changes->pluck('label')->values()->all(), 'requestSummary' => mb_strimwidth($conversation->prompt, 0, 160, '…'), 'skippedItems' => $skipped] + $auto];
        if ($automatic) {
            $summary = 'Agente aplicou automaticamente: '.implode(', ', $meta['agent']['itemTitles']).'.';
        }
        $ops = $items->filter(fn ($i, $k) => in_array($k, $selected, true))->pluck('op')->values()->all();
        $lastSeq = (int) Event::where('definition_version_id', $version->id)->max('seq');
        $createdTables = $this->history->capture($version, $user, Event::AREA_AGENT, 'ai_applied', fn () => $this->applier->apply($version, $user, $ops), $summary, $meta);
        $event = Event::where('definition_version_id', $version->id)->where('seq', '>', $lastSeq)->where('kind', 'ai_applied')->first();
        if (! $event && ! $changes->contains(fn ($i) => in_array($i['type'], ['flow_info', 'decision_table'], true))) {
            throw ApiProblem::conflict('A proposta não mudou nada no rascunho.', 'ai_nothing_to_apply');
        }
        $problems = (new FlowValidator)->validate(FlowGraph::load($version->fresh()));
        $validation = ['valid' => ! FlowValidator::hasErrors($problems), 'problems' => $problems];
        $conversation->update([
            'status' => Conversation::APPLIED,
            'applied' => ['at' => now()->toIso8601String(), 'itemIds' => $selected, 'skippedItemIds' => array_values(array_diff($items->keys()->all(), $selected)), 'historyEntryId' => $event?->id, 'validation' => $validation] + $auto + (! empty($createdTables) ? ['createdDecisionTables' => $createdTables] : []),
        ]);
        $this->audit('ai.applied', $version, $user, $conversation, ['items' => $count, 'skipped' => count($skipped), 'historyEntryId' => $event?->id] + $auto);

        return ['conversation' => $this->present($conversation->fresh()), 'validation' => $validation];
    }

    /** Apaga conversas vencidas pela guarda e encerra pedidos presos em "preparando" além do tempo do provedor (BPM_AI_REQUEST_TIMEOUT) e uma folga de 5 minutos. O histórico e a auditoria continuam. */
    public function purge(): int
    {
        Conversation::where('status', Conversation::PREPARING)->where('created_at', '<', now()->subSeconds((int) config('bpm.ai.request_timeout_seconds') + 300))
            ->update(['status' => Conversation::PROVIDER_UNAVAILABLE, 'error_code' => 'timeout', 'updated_at' => now()]);

        $deleted = 0;
        $usage = app(AiUsageMetrics::class);
        // acumula e apaga na mesma transação: rodar duas vezes nunca conta duas vezes
        Conversation::where('expires_at', '<', now())->select('id')->orderBy('id')->chunkById(200, function ($chunk) use (&$deleted, $usage) {
            DB::transaction(function () use ($chunk, &$deleted, $usage) {
                $rows = Conversation::whereIn('id', $chunk->pluck('id'))->lockForUpdate()->get();
                $usage->accumulate($rows);
                $deleted += Conversation::whereIn('id', $rows->pluck('id'))->delete();
            });
        });
        $usage->prune();

        return $deleted;
    }

    /** @param array<string,mixed> $data sem o texto do pedido (auditoria só com resumo) */
    private function audit(string $action, ProcessDefinitionVersion $version, User $user, Conversation $c, array $data): void
    {
        AuditLogger::record($action, 'ai_conversation', $c->id, $data + ['provider' => $c->provider], null, $user,
            context: ['flow_key' => $version->catalog->key ?? null, 'object_name' => $version->catalog->name ?? null, 'definition_version' => $version->version]);
    }
}
