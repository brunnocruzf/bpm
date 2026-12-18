<?php

use App\Ai\AiAgentService;
use App\Audit\AuditRetentionService;
use App\Auth\AuthMethods;
use App\Backup\BackupAgent;
use App\Backup\BackupFailure;
use App\Backup\BackupScheduler;
use App\Backup\RestoreRunner;
use App\Backup\RuntimeState;
use App\Engine\EngineCommandProcessor;
use App\Engine\ExternalJobWorker;
use App\Engine\ProjectionSync;
use App\Flow\DraftEditLocks;
use App\Flow\DraftTestService;
use App\Identity\DirectorySyncService;
use App\Identity\Google\GoogleDirectorySyncService;
use App\Identity\UserPhotoService;
use App\Integrations\Rest\OpenApiImporter;
use App\Migration\InstanceMigrations;
use App\Models\Attachment;
use App\Models\BrandingAsset;
use App\Models\IntegrationConnection;
use App\Models\ProcessInstance;
use App\Models\StartDraft;
use App\Models\User;
use App\Models\UserNotification;
use App\Notifications\NotificationSender;
use App\Notifications\Notifier;
use App\PublicApi\WebhookOutbox;
use App\PublicApi\WebhookSender;
use App\Reports\ReportScheduler;
use App\Reports\ReportService;
use App\Runtime\SlaWatch;
use App\Runtime\VirusScanner;
use App\Settings\SecretStore;
use App\Settings\SettingsRepository;
use App\Settings\Types\AttachmentStorageSettings;
use App\Storage\AttachmentStorage;
use App\Storage\Azure\AzureBlobClient;
use App\Support\AuditLogger;
use App\Support\Masker;
use App\Tenancy\TenantSchedule;
use App\Tour\TourExampleService;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

/*
| Jobs periódicos (container "scheduler" executa `php artisan schedule:work`).
| Em múltiplas réplicas, onOneServer() garante execução singleton via lock de cache.
*/

Artisan::command('bpm:outbox', function (EngineCommandProcessor $processor) {
    $n = $processor->dispatchDue();
    if ($n) {
        $this->info("Comandos processados: $n");
    }
})->purpose('Processa comandos pendentes/reconciliáveis do outbox do engine');

Artisan::command('bpm:reconcile {--all}', function (ProjectionSync $sync, RuntimeState $state) {
    if ($state->holdsEngine()) {
        return;
    }
    // Instâncias em execução sem sincronização recente (timers, integrações, divergências).
    $query = ProcessInstance::where('status', ProcessInstance::RUNNING)->whereNotNull('engine_process_instance_id');
    if (! $this->option('all')) {
        $query->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<', now()->subSeconds(60)));
    }
    $count = 0;
    foreach ($query->orderBy('synced_at')->limit(200)->get() as $instance) {
        try {
            $sync->syncInstance($instance);
            $count++;
        } catch (Throwable $e) {
            $this->warn("Falha ao reconciliar {$instance->number}: ".Masker::error($e));
        }
    }
    if ($count) {
        $this->info("Instâncias reconciliadas: $count");
    }
})->purpose('Reconcilia projeções de tarefas/instâncias com o engine');

Artisan::command('bpm:external-jobs', function (ExternalJobWorker $worker) {
    try {
        $n = $worker->run();
        if ($n) {
            $this->info("Jobs de integração executados: $n");
        }
    } catch (Throwable $e) {
        $this->warn('Worker de integração: '.Masker::error($e));
    }
})->purpose('Executa service tasks (external worker) do Flowable');

Artisan::command('bpm:migrations', function (InstanceMigrations $migrations) {
    try {
        $n = $migrations->runPending();
        if ($n) {
            $this->info("Solicitações migradas (N14): $n");
        }
    } catch (Throwable $e) {
        $this->warn('Migração de solicitações: '.Masker::error($e));
    }
})->purpose('Migra solicitações em andamento para a versão publicada (N14)');

Artisan::command('bpm:notifications', function (NotificationSender $sender) {
    // varredura de segurança: o envio normal é feito pelos jobs da fila "notifications"
    $n = $sender->dispatchDue();
    if ($n) {
        $this->info("Notificações processadas: $n");
    }
})->purpose('Processa notificações vencidas do outbox (retry/backoff)');

Artisan::command('bpm:sla-watch', function (SlaWatch $watch) {
    $count = $watch->run();
    if ($count) {
        $this->info("Avisos de prazo registrados: $count");
    }
})->purpose('Enfileira lembretes, avisos de vencimento e escalonamentos das tarefas (N02/N03)');

Artisan::command('bpm:directory-sync {--now : Solicita execução imediata (delta)} {--full}', function (DirectorySyncService $sync) {
    // Google Workspace (ADR-0044): não há delta, toda rodada é a enumeração completa; --now e --full são o mesmo pedido
    if (AuthMethods::identityProvider() === AuthMethods::GOOGLE) {
        $google = app(GoogleDirectorySyncService::class);
        if ($this->option('now') || $this->option('full')) {
            $run = $google->request('full', 'manual', null);
            $this->info("Execução {$run->id} ({$run->status}).");

            return;
        }
        if ($run = $google->runIfDue()) {
            $this->info("Importação agendada solicitada: {$run->id}");
        }
        foreach ($google->overview()['alerts'] as $alert) {
            if (Cache::add('bpm:google-directory-alert:'.$alert['code'], 1, 86400)) {
                app(Notifier::class)->adminAlert('google-directory:'.$alert['code'].':'.now()->format('Ymd'), '[BPM Btech] Diretório Google: '.$alert['code'], $alert['message']."\n\nConfigurações → Autenticação — usuários e grupos.");
                $this->warn($alert['message']);
            }
        }

        return;
    }
    if ($this->option('now') || $this->option('full')) {
        $run = $sync->request($this->option('full') ? 'full' : 'delta', 'manual', null);
        $this->info("Execução {$run->id} ({$run->status}).");

        return;
    }
    if ($run = $sync->runIfDue()) {
        $this->info("Sincronização agendada solicitada: {$run->id}");
    }
    foreach ($sync->overview()['alerts'] as $alert) {
        if (Cache::add('bpm:directory-alert:'.$alert['code'], 1, 86400)) {
            app(Notifier::class)->adminAlert('directory:'.$alert['code'].':'.now()->format('Ymd'), '[BPM Btech] Diretório: '.$alert['code'], $alert['message']."\n\nConfigurações → Entra ID — usuários e grupos.");
            $this->warn($alert['message']);
        }
    }
})->purpose('Dispara a sincronização do diretório quando a periodicidade vence e alerta inconsistências');

Artisan::command('bpm:directory-photos {--force : Ignora os filtros de atividade recente e de verificação vencida, revisitando todos os usuários Entra ativos} {--limit= : Máximo de usuários verificados nesta execução}', function (UserPhotoService $photos) {
    $purged = $photos->purgeUnneeded();
    $limit = $this->option('limit') !== null ? (int) $this->option('limit') : ($this->option('force') ? 100000 : null);
    $t = $photos->refreshBatch($limit, force: (bool) $this->option('force'));
    $this->info("Fotos: {$t['checked']} verificada(s), {$t['updated']} atualizada(s), {$t['unchanged']} sem mudança, {$t['skipped']} ignorada(s), {$t['errors']} erro(s); {$purged} removida(s) por política.");
})->purpose('Atualiza as fotos do Entra ID (por etag) dos usuários ativos e apaga as de quem não precisa mais (--force para revisitar todos, ignorando atividade recente)');

Artisan::command('bpm:reports-schedule', function (ReportScheduler $scheduler) {
    $n = $scheduler->runDue();
    if ($n > 0) {
        $this->info("$n agendamento(s) de relatório enviado(s).");
    }
})->purpose('Envia os relatórios agendados vencidos (M16)');

Artisan::command('bpm:reports-expire', function (ReportService $reports) {
    $n = $reports->expire();
    if ($n) {
        $this->info("Arquivos de relatório expirados: $n");
    }
})->purpose('Remove artefatos de relatório vencidos (retenção configurável)');

Artisan::command('bpm:draft-locks-expire', function (DraftEditLocks $locks) {
    $n = $locks->expireStale();
    if ($n) {
        $this->info("Edições de rascunho expiradas: $n");
    }
})->purpose('Libera e audita as edições exclusivas de rascunho sem atividade (BPM_DRAFT_EDIT_IDLE_MINUTES)');

Artisan::command('bpm:draft-tests-cleanup', function (DraftTestService $tests) {
    $r = $tests->cleanup();
    if ($r['expired'] || $r['removed']) {
        $this->info("Testes de rascunho: {$r['expired']} expirado(s), {$r['removed']} removido(s)");
    }
})->purpose('Encerra e apaga os testes de rascunho vencidos (BPM_DRAFT_TEST_RETENTION_DAYS) e as implantações de teste sem uso');

Artisan::command('bpm:tour-cleanup', function (TourExampleService $examples) {
    $n = $examples->cleanup();
    if ($n) {
        $this->info("Tour guiado: $n exemplo(s) sem uso apagado(s)");
    }
})->purpose('Apaga os exemplos do tour guiado sem uso há BPM_TOUR_EXAMPLE_RETENTION_DAYS dias (e as solicitações deles); a auditoria continua');

Artisan::command('bpm:ai-purge', function (AiAgentService $agent) {
    $n = $agent->purge();
    if ($n) {
        $this->info("Agente de BPMN: $n conversa(s) vencida(s) apagada(s)");
    }
})->purpose('Apaga as conversas do agente de BPMN vencidas pela guarda (ai.agent.retentionDays); histórico e auditoria continuam');

Artisan::command('bpm:notification-center-expire', function () {
    $n = UserNotification::where('expires_at', '<=', now('UTC'))->delete();
    if ($n) {
        $this->info("Notificações do sino apagadas por expiração: $n");
    }
})->purpose('Apaga as notificações do sino com mais de BPM_NOTIFICATION_CENTER_DAYS dias (N08)');

Artisan::command('bpm:audit-retention', function (AuditRetentionService $retention) {
    $r = $retention->run();
    $this->info("Auditoria expurgada (após arquivo): {$r['events']} · notificações: {$r['notifications']} · execuções de sincronização: {$r['syncRuns']}");
})->purpose('Aplica a retenção aprovada: arquiva e expurga eventos antigos');

Artisan::command('bpm:openapi-check', function (OpenApiImporter $importer) {
    // compara o OpenAPI publicado com o importado e MARCA endpoints com contrato alterado/removido (nada é aplicado)
    foreach (IntegrationConnection::whereNotNull('openapi_url')->where('enabled', true)->get() as $c) {
        try {
            $parsed = $importer->fetch((string) $c->openapi_url);
            if ($parsed['hash'] === $c->openapi_hash) {
                $c->forceFill(['openapi_checked_at' => now()])->save();
                $this->info("{$c->key}: contrato sem mudanças.");

                continue;
            }
            $r = $importer->markDrift($parsed['doc'], $c);
            $this->warn("{$c->key}: documento mudou — {$r['changed']} endpoint(s) com contrato alterado, {$r['removed']} removido(s). Reimporte em Integrações → Importar do Swagger.");
        } catch (Throwable $e) {
            $this->warn("{$c->key}: verificação falhou — ".Masker::error($e));
        }
    }
})->purpose('Verifica mudanças no OpenAPI/Swagger das conexões e marca endpoints afetados');

Artisan::command('bpm:secrets-rotate', function (SecretStore $secrets) {
    $this->info('Segredos recriptografados com a chave atual: '.$secrets->rotate());
})->purpose('Recriptografa o cofre após rotação de BPM_SECRETS_KEY (mantenha a anterior em BPM_SECRETS_PREVIOUS_KEYS)');

Artisan::command('bpm:cleanup-orphans', function () {
    $ttl = (int) config('bpm.attachments.orphan_ttl_hours', 24);
    StartDraft::where('expires_at', '<=', now())->delete();
    $orphans = Attachment::whereNull('process_instance_id')->whereNull('task_projection_id')->whereNull('start_draft_id')->where('created_at', '<', now()->subHours($ttl))->get();
    $removed = 0;
    foreach ($orphans as $a) {
        try {
            app(AttachmentStorage::class)->disk($a->disk)->delete($a->object_key);
            $a->delete();
            $removed++;
        } catch (Throwable $e) {
            $this->warn("Anexo {$a->id}: não removido do armazenamento — ".Masker::error($e));
        }
    }
    $this->info("Anexos órfãos removidos: $removed de ".$orphans->count());
})->purpose('Remove anexos enviados e nunca vinculados a uma solicitação');

Artisan::command('bpm:attachments-rescan', function (VirusScanner $scanner, AttachmentStorage $storage) {
    if (config('bpm.attachments.scan_policy', 'optional') === 'optional') {
        return;
    }
    $scanned = 0;
    foreach (Attachment::whereIn('av_status', ['pending', 'not_scanned'])->orderBy('created_at')->limit(100)->get() as $attachment) {
        $tempPath = tempnam(sys_get_temp_dir(), 'bpm-av-');
        try {
            $source = $storage->disk($attachment->disk)->readStream($attachment->object_key);
            if (! is_resource($source)) {
                throw new RuntimeException('Falha ao abrir arquivo para verificacao.');
            }
            $target = fopen($tempPath, 'wb');
            stream_copy_to_stream($source, $target);
            fclose($source);
            fclose($target);
            $result = $scanner->scan($tempPath);
            if ($result === 'not_scanned') {
                Log::critical('Scanner obrigatorio indisponivel; arquivo permanece bloqueado.', ['attachment_id' => $attachment->id]);
                if (Cache::add('bpm:attachment-scan-alert', true, 3600)) {
                    app(Notifier::class)->adminAlert('attachment-scan-required', 'Antivírus obrigatório indisponível', 'O antivírus não respondeu. Os anexos continuam bloqueados; verifique o serviço e aguarde a próxima verificação automática.');
                }

                continue;
            }
            $attachment->update(['av_status' => $result]);
            if ($result === 'infected') {
                $quarantine = 'quarantine/'.$attachment->id.'/'.basename($attachment->object_key);
                try {
                    $storage->disk($attachment->disk)->move($attachment->object_key, $quarantine);
                    $attachment->update(['object_key' => $quarantine]);
                } catch (Throwable $e) {
                    Log::critical('Falha ao isolar anexo infectado.', ['attachment_id' => $attachment->id, 'reason' => Masker::error($e)]);
                }
                AuditLogger::record('attachment.rejected_infected', 'attachment', $attachment->id, ['source' => 'rescan'], $attachment->process_instance_id);
            }
            $scanned++;
        } catch (Throwable $e) {
            Log::critical('Falha ao verificar arquivo sob politica obrigatoria.', ['attachment_id' => $attachment->id, 'reason' => Masker::error($e)]);
        } finally {
            @unlink($tempPath);
        }
    }
    if ($scanned) {
        $this->info("Anexos verificados: $scanned");
    }
    foreach (BrandingAsset::whereIn('av_status', ['pending', 'not_scanned'])->limit(100)->get() as $asset) {
        $tempPath = tempnam(sys_get_temp_dir(), 'bpm-av-');
        try {
            $source = $storage->disk($asset->disk)->readStream($asset->object_key);
            if (! is_resource($source)) {
                throw new RuntimeException('Falha ao abrir arquivo para verificacao.');
            }
            $target = fopen($tempPath, 'wb');
            stream_copy_to_stream($source, $target);
            fclose($source);
            fclose($target);
            $result = $scanner->scan($tempPath);
            if ($result === 'not_scanned') {
                Log::critical('Scanner obrigatorio indisponivel; marca permanece bloqueada.', ['branding_asset_id' => $asset->id]);
                if (Cache::add('bpm:attachment-scan-alert', true, 3600)) {
                    app(Notifier::class)->adminAlert('attachment-scan-required', 'Antivírus obrigatório indisponível', 'O antivírus não respondeu. Os anexos e as imagens da marca continuam bloqueados; verifique o serviço.');
                }

                continue;
            }
            $asset->update(['av_status' => $result]);
            if ($result === 'infected') {
                $quarantine = 'quarantine/'.$asset->id.'/'.basename($asset->object_key);
                try {
                    $storage->disk($asset->disk)->move($asset->object_key, $quarantine);
                    $asset->update(['object_key' => $quarantine]);
                } catch (Throwable $e) {
                    Log::critical('Falha ao isolar imagem infectada.', ['branding_asset_id' => $asset->id, 'reason' => Masker::error($e)]);
                }
            }
            $scanned++;
        } catch (Throwable $e) {
            Log::critical('Falha ao verificar imagem sob politica obrigatoria.', ['branding_asset_id' => $asset->id, 'reason' => Masker::error($e)]);
        } finally {
            @unlink($tempPath);
        }
    }
})->purpose('Verifica arquivos pendentes quando a politica de antivirus e obrigatoria');

Artisan::command('bpm:storage-azure-init', function (SettingsRepository $settings, SecretStore $secrets) {
    if (app()->environment('production')) {
        $this->error('Comando recusado em produção: o contêiner é criado no portal do Azure.');

        return 1;
    }
    $cfg = $settings->value(app(AttachmentStorageSettings::class));
    $a = (array) $cfg['azure'];
    if (($a['endpointMode'] ?? '') !== 'emulator' || ! AttachmentStorageSettings::emulatorAvailable()) {
        $this->error('Salve o destino com o endpoint "emulador" em Configurações → Armazenamento de anexos (BPM_AZURITE_BLOB_ENDPOINT).');

        return 1;
    }
    $key = $secrets->get($a['credentialRef'] ?? null);
    if ($key === null || ($a['container'] ?? '') === '') {
        $this->error('Informe contêiner e chave do emulador na configuração antes de criar o contêiner.');

        return 1;
    }
    (new AzureBlobClient(AttachmentStorageSettings::account($cfg), $key, AttachmentStorageSettings::endpoint($cfg), (string) $a['container'], (string) config('bpm.storage.azure.api_version')))->createContainerIfMissing();
    $this->info("Contêiner {$a['container']} pronto no emulador.");

    return 0;
})->purpose('Cria o contêiner privado no emulador Azurite (somente desenvolvimento/teste)');

Artisan::command('bpm:storage-init', function () {
    $disk = (string) config('bpm.attachments.disk');
    if (config("filesystems.disks.$disk.driver") !== 's3') {
        $this->info("Disco $disk não é S3; nada a fazer.");

        return;
    }
    $adapter = Storage::disk($disk);
    if (! $adapter instanceof AwsS3V3Adapter) {
        $this->error("Disco $disk não é um adaptador S3.");

        return;
    }
    $client = $adapter->getClient();
    $bucket = config("filesystems.disks.$disk.bucket");
    if (! $client->doesBucketExist($bucket)) {
        $client->createBucket(['Bucket' => $bucket]);
        $this->info("Bucket $bucket criado (privado).");
    } else {
        $this->info("Bucket $bucket já existe.");
    }
})->purpose('Cria o bucket privado de anexos no storage S3-compatível');

Artisan::command('bpm:backup-agent', function (BackupAgent $agent) {
    $agent->run();
})->purpose('Serviço backup-agent: executa os pedidos de backup e restauração (ADR-0021)');

Artisan::command('bpm:backup-tick', function (BackupScheduler $scheduler) {
    $n = $scheduler->tick();
    if ($n) {
        $this->info("Backups agendados: $n");
    }
})->purpose('Cria os pedidos dos agendamentos de backup vencidos');

Artisan::command('bpm:backup-import {--dir= : Pasta com o manifest.json e as partes do backup} {--key-file= : Arquivo com a chave de recuperação}', function (RestoreRunner $restores) {
    try {
        $restores->import((string) $this->option('dir'), (string) $this->option('key-file'), fn (string $stage, int $percent) => $this->line("$percent% $stage"));
        $this->info('Backup importado. A aplicação sobe em modo seguro.');
    } catch (BackupFailure $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Recuperação de desastre: importa um backup em uma stack nova');

Artisan::command('bpm:backup-recover', function (RestoreRunner $restores) {
    $restores->recover();
    $this->info('Estado atual: '.app(RuntimeState::class)->mode());
})->purpose('Retoma pelo diário uma restauração interrompida');

Artisan::command('bpm:webhooks', function (WebhookOutbox $outbox, WebhookSender $sender, RuntimeState $state) {
    if (! $state->holdsIntegrations()) {
        $outbox->recordOverdue();
        $sender->run();
    }
})->purpose('Detecta tarefas vencidas e processa a fila de webhooks públicos');

TenantSchedule::command('bpm:outbox')->everyTenSeconds()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:external-jobs')->everyFifteenSeconds()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:migrations')->everyFifteenSeconds()->withoutOverlapping()->onOneServer();
// Cadastro de uma conta do Google Workspace (ADR-0042). O Google não entrega papéis nem grupos: a pessoa só entra se já
// tiver conta aqui (ou se BPM_GOOGLE_AUTO_PROVISION estiver ligado). Concessões além dos papéis padrão: telas de administração.
Artisan::command('bpm:google-user {email : E-mail do Workspace} {--name= : Nome (opcional; vem do Google no primeiro acesso)}', function () {
    if (AuthMethods::identityProvider() !== AuthMethods::GOOGLE) {
        $this->error('BPM_IDENTITY_PROVIDER não é "google" nesta instância.');

        return 1;
    }
    $email = mb_strtolower(trim((string) $this->argument('email')));
    $domain = substr(strrchr($email, '@') ?: '', 1);
    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! in_array($domain, AuthMethods::googleAllowedDomains(), true)) {
        $this->error('E-mail inválido ou fora de BPM_GOOGLE_ALLOWED_DOMAINS.');

        return 1;
    }
    if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
        $this->error('Já existe uma conta com este e-mail.');

        return 1;
    }
    $user = new User(['auth_source' => User::SOURCE_GOOGLE, 'name' => trim((string) $this->option('name')) ?: $email, 'email' => $email, 'upn' => $email, 'is_active' => true,
        'token_roles' => [], 'token_groups' => [], 'directory_roles' => [], 'directory_groups' => [], 'manual_roles' => User::defaultManualRoles()]);
    $user->recomputeEffectiveAccess();
    $user->save();
    AuditLogger::record('identity.google_user_created', 'user', $user->id, ['method' => AuthMethods::GOOGLE, 'channel' => 'cli'], null, null, context: ['object_name' => $user->name]);
    $this->info("Conta cadastrada: {$email}. O vínculo com a conta Google acontece no primeiro acesso.");
})->purpose('Cadastra uma conta do Google Workspace para o login Google (D4: quem não está cadastrado não entra)');

// Webhooks públicos (N07): a fila, os endpoints e as contas de serviço pertencem a um tenant, então o comando roda por tenant.
TenantSchedule::command('bpm:webhooks')->everyThirtySeconds()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:reconcile')->everyThirtySeconds()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:notifications')->everyThirtySeconds()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:sla-watch')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:cleanup-orphans')->hourly()->onOneServer();
TenantSchedule::command('bpm:attachments-rescan')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:directory-photos')->hourly()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:directory-sync')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:reports-expire')->everyFifteenMinutes()->onOneServer();
TenantSchedule::command('bpm:reports-schedule')->everyMinute()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:draft-locks-expire')->everyMinute()->onOneServer();
TenantSchedule::command('bpm:draft-tests-cleanup')->dailyAt('03:45')->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:notification-center-expire')->dailyAt('03:50')->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:tour-cleanup')->dailyAt('03:55')->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:ai-purge')->hourly()->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:audit-retention')->dailyAt('03:30')->withoutOverlapping()->onOneServer();
TenantSchedule::command('bpm:openapi-check')->dailyAt('06:10')->withoutOverlapping()->onOneServer();
Schedule::command('bpm:backup-tick')->everyMinute()->withoutOverlapping()->onOneServer();
