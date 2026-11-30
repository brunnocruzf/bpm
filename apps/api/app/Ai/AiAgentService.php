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
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Settings\SettingsRepository;
use App\Settings\Types\AiAgentSettings;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Support\Carbon;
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
    ) {}

    public static function demo(): bool
    {
        return AuthMethods::demoInstance();
    }

    /** @return array<string,mixed> valor efetivo de ai.agent */
    public function config(): array
    {
        return $this->settings->value(app(AiAgentSettings::class));
    }

    public static function canUse(User $user): bool
    {
        return $user->hasRole('designer', 'admin');
    }

    // ------------------------------------------------------------------ F1: teste e uso

    /** @return array{ok:bool,provider:string,model:string,responseTimeMs:int,code:?string,testedAt:string} */
    public function testConnection(User $by): array
    {
        if (self::demo()) {
            throw ApiProblem::conflict('O agente não está disponível na instância de demonstração.', 'ai_demo_unavailable');
        }
        $type = app(AiAgentSettings::class);
        $row = $this->settings->get($type->key());
        if (! $row->exists) {
            throw ApiProblem::conflict('Salve a configuração antes de testar a conexão.', 'ai_not_saved');
        }
        $value = array_replace_recursive($type->defaults(), $row->value ?? []);
        $provider = $this->providers->make($value);
        $started = microtime(true);
        $code = null;
        try {
            $provider->ping();
        } catch (AiProviderException $e) {
            $code = $e->errorCode;
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        $result = ['ok' => $code === null, 'provider' => (string) $value['provider'], 'model' => (string) $value['model'], 'responseTimeMs' => $ms, 'code' => $code, 'testedAt' => now()->toIso8601String()];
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
        $config = $this->config();
        $limit = (int) $config['requestsPerUserPerDay'];
        $used = $this->usedToday($user);
        $lock = $this->locks->active($version);
        $reason = match (true) {
            ! self::canUse($user) => 'forbidden',
            self::demo() => 'demo_unavailable',
            ! $config['enabled'] => 'organization_disabled',
            ! $version->isDraft() => 'published_read_only',
            $lock !== null && $lock->user_id !== $user->id => 'edit_locked',
            $used >= $limit => 'daily_limit_reached',
            default => null,
        };

        return [
            'available' => $reason === null, 'reason' => $reason ?? 'available', 'usedToday' => $used, 'dailyLimit' => $limit, 'remainingToday' => max(0, $limit - $used),
            'resetsAt' => $this->dayStart()->addDay()->toIso8601String(), 'provider' => $config['provider'], 'maxPromptCharacters' => (int) $config['maxPromptCharacters'],
            'consentRequired' => ! $this->consented($user),
        ];
    }

    public function consented(User $user): bool
    {
        return DB::table('ai_consent')->where('user_id', $user->id)->exists();
    }

    public function consentAt(User $user): ?string
    {
        $at = DB::table('ai_consent')->where('user_id', $user->id)->value('accepted_at');

        return $at ? Carbon::parse($at)->toIso8601String() : null;
    }

    public function accept(User $user): void
    {
        DB::table('ai_consent')->insertOrIgnore(['user_id' => $user->id, 'accepted_at' => now()]);
    }

    // ------------------------------------------------------------------ F2: conversa

    public function create(ProcessDefinitionVersion $version, User $user, ?string $sessionId, string $prompt, ?string $adjustmentOf, ?string $regenerateOf): Conversation
    {
        $availability = $this->availability($version, $user);
        if (! $availability['available']) {
            match ($availability['reason']) {
                'forbidden' => throw ApiProblem::forbidden(),
                'edit_locked' => throw ApiProblem::conflict('Outra pessoa está editando este rascunho.', 'edit_locked'),
                'daily_limit_reached' => throw new ApiProblem(429, 'Limite do dia atingido', 'Você já usou os pedidos de hoje ao agente. O limite zera à meia-noite.', 'ai_daily_limit'),
                'published_read_only' => throw ApiProblem::conflict('Esta versão já foi publicada e não pode ser alterada.', 'version_not_draft'),
                default => throw ApiProblem::conflict('O agente não está disponível ('.$availability['reason'].').', 'ai_unavailable'),
            };
        }
        $this->locks->assertHolderOrFree($version, $user, $sessionId);
        if ($availability['consentRequired']) {
            throw ApiProblem::conflict('Registre a ciência sobre os dados enviados ao provedor antes do primeiro uso.', 'ai_consent_required');
        }
        $prompt = trim($prompt);
        $max = (int) $availability['maxPromptCharacters'];
        if ($prompt === '' || mb_strlen($prompt) > $max) {
            throw ApiProblem::validation(['prompt' => ["Escreva o pedido com até $max caracteres."]]);
        }
        if ($adjustmentOf && $regenerateOf) {
            throw ApiProblem::validation(['adjustmentToConversationId' => ['Informe só um: ajuste ou gerar de novo.']]);
        }
        foreach ([$adjustmentOf, $regenerateOf] as $id) {
            if ($id) {
                $this->find($version, $user, $id);
            }
        }
        $config = $this->config();
        $conversation = Conversation::create([
            'definition_version_id' => $version->id, 'user_id' => $user->id, 'status' => Conversation::PREPARING, 'provider' => $config['provider'], 'prompt' => $prompt,
            'adjustment_of' => $adjustmentOf, 'regenerated_of' => $regenerateOf, 'expires_at' => now()->addDays((int) $config['retentionDays']),
        ]);
        $this->audit('ai.requested', $version, $user, $conversation, ['adjustment' => (bool) $adjustmentOf, 'regenerate' => (bool) $regenerateOf]);
        ProcessAiConversation::dispatch($conversation->id)->onConnection(config('bpm.ai.queue_connection'))->onQueue('ai');

        return $conversation;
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
        if ($conversation->adjustment_of && ($before = Conversation::find($conversation->adjustment_of))) {
            $previous = ['summary' => $before->proposal['summary'] ?? $before->response_text, 'items' => array_map(fn ($i) => ['type' => $i['type'], 'label' => $i['label']], (array) ($before->proposal['items'] ?? []))];
        }
        $revision = AiContextBuilder::revision($version);
        try {
            $draft = $this->context->build($version);
            $answer = $this->providers->make($this->config())->complete($conversation->prompt, $draft, $previous);
            if (! empty($answer['unsupported'])) {
                $update = ['status' => Conversation::UNSUPPORTED, 'response_text' => $answer['text'], 'error_code' => 'unsupported_operation'];
            } elseif ($answer['operations'] === []) {
                $update = ['status' => Conversation::TEXT_ONLY, 'response_text' => $answer['text']];
            } else {
                $items = $this->validator->validate($answer['operations'], $draft);
                $update = ['status' => Conversation::PROPOSAL, 'response_text' => $answer['text'], 'base_revision' => $marker === 'stale' ? -1 : $revision,
                    'proposal' => ['baseRevision' => $revision, 'summary' => $answer['text'], 'items' => $items]];
            }
        } catch (AiProposalRejected $e) {
            $update = $e->kind === 'unsupported'
                ? ['status' => Conversation::UNSUPPORTED, 'response_text' => $e->getMessage(), 'error_code' => 'unsupported_operation']
                : ['status' => Conversation::INVALID, 'response_text' => $e->getMessage(), 'error_code' => 'invalid_proposal'];
        } catch (AiProviderException $e) {
            $update = ['status' => $e->errorCode === 'throttled' ? Conversation::LIMIT_REACHED : Conversation::PROVIDER_UNAVAILABLE, 'error_code' => $e->errorCode];
        }
        if (in_array($update['status'], self::COUNTED, true)) {
            $update['counted_at'] = now();
        }
        // cancelada enquanto o provedor respondia: o resultado é descartado
        $updated = Conversation::whereKey($id)->where('status', Conversation::PREPARING)->update($this->encode($update));
        if ($updated && $update['status'] === Conversation::PROPOSAL) {
            $this->audit('ai.proposed', $version, $user, $conversation, ['items' => count($update['proposal']['items'])]);
        }
    }

    /**
     * @param  array<string,mixed>  $update
     * @return array<string,mixed>
     */
    private function encode(array $update): array
    {
        foreach (['proposal', 'stale_by', 'applied'] as $json) {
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
        return Conversation::where('definition_version_id', $version->id)->where('user_id', $user->id)->orderByDesc('created_at')->limit(50)->get()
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
            'id' => $c->id, 'status' => $c->status, 'prompt' => $c->prompt, 'responseText' => $c->response_text, 'proposal' => $proposal,
            'staleBy' => $c->stale_by, 'applied' => $c->applied, 'errorCode' => $c->error_code,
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
        $meta = ['agent' => ['itemCount' => $count, 'itemTitles' => $changes->pluck('label')->values()->all(), 'requestSummary' => mb_strimwidth($conversation->prompt, 0, 160, '…'), 'skippedItems' => $skipped]];
        $ops = $items->filter(fn ($i, $k) => in_array($k, $selected, true))->pluck('op')->values()->all();
        $lastSeq = (int) Event::where('definition_version_id', $version->id)->max('seq');
        $this->history->capture($version, $user, Event::AREA_AGENT, 'ai_applied', fn () => $this->applier->apply($version, $user, $ops), $summary, $meta);
        $event = Event::where('definition_version_id', $version->id)->where('seq', '>', $lastSeq)->where('kind', 'ai_applied')->first();
        if (! $event) {
            throw ApiProblem::conflict('A proposta não mudou nada no rascunho.', 'ai_nothing_to_apply');
        }
        $problems = (new FlowValidator)->validate(FlowGraph::load($version->fresh()));
        $validation = ['valid' => ! FlowValidator::hasErrors($problems), 'problems' => $problems];
        $conversation->update([
            'status' => Conversation::APPLIED,
            'applied' => ['at' => now()->toIso8601String(), 'itemIds' => $selected, 'skippedItemIds' => array_values(array_diff($items->keys()->all(), $selected)), 'historyEntryId' => $event->id, 'validation' => $validation],
        ]);
        $this->audit('ai.applied', $version, $user, $conversation, ['items' => $count, 'skipped' => count($skipped), 'historyEntryId' => $event->id]);

        return ['conversation' => $this->present($conversation->fresh()), 'validation' => $validation];
    }

    /** Apaga conversas vencidas pela guarda e encerra pedidos presos em "preparando" além do tempo do provedor (BPM_AI_REQUEST_TIMEOUT) e uma folga de 5 minutos. O histórico e a auditoria continuam. */
    public function purge(): int
    {
        Conversation::where('status', Conversation::PREPARING)->where('created_at', '<', now()->subSeconds((int) config('bpm.ai.request_timeout_seconds') + 300))
            ->update(['status' => Conversation::PROVIDER_UNAVAILABLE, 'error_code' => 'timeout', 'updated_at' => now()]);

        return Conversation::where('expires_at', '<', now())->delete();
    }

    /** @param array<string,mixed> $data sem o texto do pedido (auditoria só com resumo) */
    private function audit(string $action, ProcessDefinitionVersion $version, User $user, Conversation $c, array $data): void
    {
        AuditLogger::record($action, 'ai_conversation', $c->id, $data + ['provider' => $c->provider], null, $user,
            context: ['flow_key' => $version->catalog->key ?? null, 'object_name' => $version->catalog->name ?? null, 'definition_version' => $version->version]);
    }
}
