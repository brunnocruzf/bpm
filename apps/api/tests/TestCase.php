<?php

namespace Tests;

use App\Engine\EngineCommandProcessor;
use App\Flow\DraftEditLocks;
use App\Flow\FlowBlueprint;
use App\Forms\FormioBuilder;
use App\Models\DraftEditLock;
use App\Models\EngineCommand;
use App\Models\NotificationMessage;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\ProcessStageVersion;
use App\Models\ReportJob;
use App\Models\User;
use App\Notifications\NotificationSender;
use App\Reports\ReportService;
use App\Tenancy\TenantDB;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevUserSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    /** Grupos/raias + usuários dev (sem fluxos seed). */
    protected function seedIdentity(): void
    {
        foreach (DatabaseSeeder::GROUPS as $key => [$name, $description]) {
            DB::table('bpm_groups')->insert(TenantDB::stamp(['id' => (string) Str::uuid(), 'key' => $key, 'name' => $name, 'description' => $description, 'email' => strtolower($key).'@bpm.btech.local', 'created_at' => now(), 'updated_at' => now()]));
        }
        $this->seed(DevUserSeeder::class);
    }

    protected function dev(string $username): User
    {
        return User::where('username', $username)->firstOrFail();
    }

    /** @return $this */
    protected function as(string $username): static
    {
        // o guard guarda o usuário resolvido; em testes a aplicação é reaproveitada entre requisições
        $this->app['auth']->forgetGuards();
        $this->flushHeaders(); // cabeçalhos (ex.: Idempotency-Key) persistem entre requisições do mesmo teste

        // a aba de teste: quem chama takeEdit() tem a edição do rascunho (ADR-0024)
        return $this->withHeader('Authorization', 'Bearer dev:'.$username)->withHeader('X-Edit-Session', self::EDIT_SESSION);
    }

    protected const EDIT_SESSION = 'test-edit-session';

    /** Toma a edição exclusiva do rascunho para a aba de teste do usuário (as mutações do rascunho exigem). */
    protected function takeEdit(string $flowKey, int $version, string $username = 'designer', string $session = self::EDIT_SESSION, bool $handOver = false): void
    {
        $v = ProcessDefinitionVersion::whereHas('catalog', fn ($q) => $q->where('key', $flowKey))->where('version', $version)->firstOrFail();
        if ($handOver) {
            DraftEditLock::whereKey($v->id)->delete(); // quem editava saiu do editor
        }
        app(DraftEditLocks::class)->acquire($v, $this->dev($username), $session);
    }

    /**
     * Rascunho de fluxo cujo formulário usa a fonte de consulta: devolve o contexto para GET /lookups de quem lê
     * definições (M19: a consulta exige o formulário que a usa). Exige seedIdentity().
     */
    protected function lookupContext(string $source, string $flowKey = 'consulta_ctx'): string
    {
        ProcessCatalog::where('key', $flowKey)->exists() || FlowBlueprint::create([
            'key' => $flowKey, 'name' => 'Consulta', 'category' => 'Teste', 'prefix' => 'CON',
            'stages' => [
                ['key' => 'inicio', 'name' => 'Início', 'type' => ProcessStageVersion::START, 'lane' => 'CQ'],
                ['key' => 'abrir', 'name' => 'Abrir', 'type' => ProcessStageVersion::USER_TASK, 'lane' => 'CQ', 'form' => ['components' => [FormioBuilder::lookup('valor', 'Valor', $source, [])]]],
                ['key' => 'fim', 'name' => 'Fim', 'type' => ProcessStageVersion::END],
            ],
            'transitions' => [['inicio', 'abrir'], ['abrir', 'fim']],
        ], $this->dev('designer'));

        return "&flowKey={$flowKey}&version=1";
    }

    /** Envia as notificações vencidas do outbox de e-mail (jobs são descartados pela fila "null"). */
    protected function drainNotifications(): int
    {
        NotificationMessage::whereIn('state', [NotificationMessage::QUEUED, NotificationMessage::RETRYING])->update(['available_at' => now()->subSecond()]);

        return app(NotificationSender::class)->dispatchDue(500);
    }

    /** Gera os relatórios pendentes (equivalente ao worker da fila "reports"). */
    protected function drainReports(): void
    {
        foreach (ReportJob::where('status', ReportJob::QUEUED)->pluck('id') as $id) {
            app(ReportService::class)->generate((string) $id);
        }
    }

    /** Processa o outbox até esvaziar (o driver de fila "null" descarta os jobs nos testes). */
    protected function drainOutbox(int $rounds = 20): void
    {
        $processor = app(EngineCommandProcessor::class);
        for ($i = 0; $i < $rounds; $i++) {
            EngineCommand::whereIn('state', [EngineCommand::PENDING, EngineCommand::RECONCILIATION_REQUIRED])->update(['available_at' => now()->subSecond()]);
            if ($processor->dispatchDue() === 0) {
                return;
            }
        }
    }
}
