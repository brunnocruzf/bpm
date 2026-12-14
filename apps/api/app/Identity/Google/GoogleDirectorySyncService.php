<?php

namespace App\Identity\Google;

use App\Audit\AuditContext;
use App\Audit\AuditDiff;
use App\Auth\AuthMethods;
use App\Jobs\RunGoogleDirectorySync;
use App\Models\BpmGroup;
use App\Models\DirectoryGroup;
use App\Models\DirectoryMembership;
use App\Models\DirectoryRoleMapping;
use App\Models\DirectorySyncRun;
use App\Models\User;
use App\Notifications\Notifier;
use App\Settings\SecretStore;
use App\Settings\SettingsRepository;
use App\Settings\Types\GoogleDirectorySettings;
use App\Support\AuditLogger;
use App\Support\Correlation;
use App\Support\Masker;
use App\Tenancy\TenantCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Importação de usuários e grupos do Google Workspace (Admin SDK Directory API, somente leitura; ADR-0044).
 *
 * O Google NÃO tem delta: toda rodada é uma enumeração completa. Por isso:
 *  - a rodada só começa a gravar depois de ler TUDO (usuários, grupos e membros); falha na leitura = nada é gravado;
 *  - a gravação é uma única transação: tudo ou nada (a prévia é a mesma lógica, desfeita ao final);
 *  - a trava de percentual de remoção vale em TODA rodada (BPM_DIRECTORY_MAX_REMOVAL_RATIO), e um diretório vazio
 *    devolvido pelo Google bloqueia a rodada em vez de desativar todo mundo;
 *  - chave estável = id do usuário no Google (idp_subject), nunca o e-mail; nunca funde com conta de outra origem;
 *  - grupo importado não concede nada sem mapeamento explícito; papel privilegiado exige mapeamento marcado;
 *  - nada é apagado: exclusão/suspensão desativa o login e preserva autoria e histórico.
 */
class GoogleDirectorySyncService
{
    private const LOCK = 'bpm:google-directory-sync';

    /** Transportes desta importação em directory_sync_run.transport (o Entra usa graph/mock). */
    public const TRANSPORTS = ['google', 'gmock'];

    /** @var array<string,mixed> */
    private array $s = [];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly GoogleServiceAccountTokens $tokens,
        private readonly SecretStore $secrets,
        private readonly Notifier $notifier,
    ) {}

    public function type(): GoogleDirectorySettings
    {
        return app(GoogleDirectorySettings::class);
    }

    /** @return array<string,mixed> */
    public function config(): array
    {
        return $this->settings->value($this->type());
    }

    public function transportOf(array $cfg): string
    {
        return $cfg['transport'] === 'mock' ? 'gmock' : 'google';
    }

    /** Chave do "tenant externo" em directory_group.entra_tenant_id (a coluna guarda a origem externa, seja ela qual for). */
    public function tenantKey(array $cfg): string
    {
        return 'google:'.($cfg['transport'] === 'mock' ? MockGoogleDirectoryClient::DOMAIN : (string) $cfg['customerId']);
    }

    /** Solicita execução (idempotente: devolve a execução ativa desta importação, se houver). */
    public function request(string $mode, string $trigger, ?User $by): DirectorySyncRun
    {
        return DB::transaction(function () use ($mode, $trigger, $by) {
            $active = DirectorySyncRun::whereIn('transport', self::TRANSPORTS)->whereIn('status', [DirectorySyncRun::QUEUED, DirectorySyncRun::RUNNING])
                ->where('created_at', '>', now()->subHours(2))->lockForUpdate()->first();
            if ($active) {
                return $active;
            }
            $cfg = $this->config();
            $run = DirectorySyncRun::create([
                'mode' => $mode === 'preview' ? 'preview' : 'full',
                'trigger' => $trigger,
                'transport' => $this->transportOf($cfg),
                'requested_by' => $by?->id,
                'requested_by_name' => $by->name ?? 'agendador',
                'correlation_id' => Correlation::id(),
            ]);
            AuditLogger::record('directory.sync_requested', 'directory_sync_run', $run->id, ['mode' => $run->mode, 'trigger' => $trigger, 'transport' => $run->transport, 'provider' => AuthMethods::GOOGLE], null, $by);
            RunGoogleDirectorySync::dispatch($run->id)->onQueue('directory')->afterCommit();

            return $run;
        });
    }

    /**
     * Teste de conexão real: troca da credencial, delegação e uma leitura por escopo.
     *
     * @param  array<string,mixed>  $cfg
     * @return array<string,mixed>
     */
    public function testConnection(array $cfg): array
    {
        $started = microtime(true);
        $checks = [];
        try {
            $client = $this->client($cfg);
            if ($cfg['transport'] === 'google') {
                $this->token($cfg); // troca a credencial agora, para o erro vir com o código certo
                $checks[] = ['name' => 'Credencial e delegação em todo o domínio', 'ok' => true, 'detail' => 'O Google aceitou a conta de serviço impersonando o administrador informado.'];
            }
            foreach ($client->probe() as $c) {
                $checks[] = $c;
            }
        } catch (GoogleDirectoryException $e) {
            $checks[] = ['name' => 'Credencial e delegação em todo o domínio', 'ok' => false, 'message' => $e->getMessage(), 'detail' => 'Código '.$e->errorCode.'.'];

            return ['ok' => false, 'step' => 'connection', 'code' => $e->errorCode, 'message' => $e->getMessage(), 'checks' => $checks, 'transport' => $cfg['transport'], 'durationMs' => (int) round((microtime(true) - $started) * 1000)];
        }
        $failed = array_values(array_filter($checks, fn ($c) => ! $c['ok']));
        $ok = $failed === [];

        return [
            'ok' => $ok, 'step' => 'connection', 'code' => $ok ? 'connection_ok' : 'permission_missing', 'checks' => $checks, 'transport' => $cfg['transport'],
            'message' => $ok ? 'Conexão e leituras mínimas concluídas.' : 'Falhou: '.implode('; ', array_column($failed, 'name')).'.',
            'complete' => false, 'detail' => $ok ? 'Conexão ok. Execute uma prévia antes da primeira importação.' : null,
            'durationMs' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /** @param array<string,mixed> $cfg */
    public function client(array $cfg): GoogleDirectoryClient
    {
        if ($cfg['transport'] === 'mock') {
            if (app()->environment('production')) {
                throw new GoogleDirectoryException('mock_forbidden', 'Diretório fictício proibido em produção.');
            }

            return new MockGoogleDirectoryClient;
        }

        return new HttpGoogleDirectoryClient(fn () => $this->token($cfg), (string) $cfg['customerId']);
    }

    /** @param array<string,mixed> $cfg */
    private function token(array $cfg): string
    {
        $pem = $this->secrets->get($cfg['credentialRef'] ?? null);
        if (! $pem || empty($cfg['serviceAccount']['clientEmail'])) {
            throw new GoogleDirectoryException('credential_missing', 'A chave da conta de serviço não está configurada.');
        }

        return $this->tokens->token((string) $cfg['serviceAccount']['clientEmail'], $pem, (string) $cfg['adminEmail']);
    }

    // ------------------------------------------------------------------ execução

    public function execute(string $runId): void
    {
        $run = DirectorySyncRun::find($runId);
        if (! $run || $run->status !== DirectorySyncRun::QUEUED) {
            return;
        }
        $lock = Cache::lock(TenantCache::prefix().self::LOCK, 3600);
        if (! $lock->get()) {
            $run->update(['status' => DirectorySyncRun::FAILED, 'error_code' => 'concurrent_run', 'error_message' => 'Outra importação está em andamento.', 'finished_at' => now()]);

            return;
        }
        try {
            Correlation::set($run->correlation_id);
            AuditContext::as('worker:importação do diretório Google', fn () => $this->executeLocked($run), $run->id);
        } finally {
            $lock->release();
        }
    }

    private function executeLocked(DirectorySyncRun $run): void
    {
        $started = microtime(true);
        $run->update(['status' => DirectorySyncRun::RUNNING, 'started_at' => now()]);
        $cfg = $this->config();
        $preview = $run->mode === 'preview';
        $this->s = [
            'preview' => $preview, 'cfg' => $cfg, 'tenant' => $this->tenantKey($cfg), 'started' => $started,
            'totals' => array_fill_keys(['created', 'updated', 'disabled', 'reenabled', 'unchanged', 'skipped', 'excluded', 'groups', 'groups_removed', 'memberships_added', 'memberships_removed', 'roles_changed', 'pages', 'fetched', 'errors'], 0),
            'errors' => [], 'sample' => [], 'blocked' => null, 'log' => [],
        ];
        $status = DirectorySyncRun::FAILED;
        $errorCode = null;
        $errorMessage = null;
        $all = GoogleDirectorySettings::allDirectory($cfg);
        $this->log('info', 'start', 'Execução iniciada ('.($preview ? 'prévia' : 'enumeração completa').') · gatilho: '.$run->trigger.' · transporte: '.($cfg['transport'] === 'mock' ? 'diretório fictício' : 'Google Admin SDK'),
            ['scope' => $all ? 'all' : 'groups', 'groups' => $all ? 'todos' : count($cfg['groups'] ?? [])]);
        $this->log('info', 'mode', $preview ? 'Prévia: as alterações são calculadas e revertidas ao final — nada é gravado.' : 'O Google não tem delta: lê o domínio inteiro e só grava depois de ler tudo.');

        try {
            if (! $cfg['enabled'] && ! $preview) {
                throw new GoogleDirectoryException('not_enabled', 'Importação desabilitada nas configurações.');
            }
            if ($missing = $this->type()->missing($cfg)) {
                throw new GoogleDirectoryException('not_configured', 'Configuração incompleta: '.implode(', ', $missing).'.');
            }
            $fetched = $this->fetch($this->client($cfg), $cfg);
            DB::beginTransaction();
            try {
                $this->apply($fetched, $cfg);
                if ($preview) {
                    DB::rollBack();
                } else {
                    DB::commit();
                }
            } catch (Throwable $e) {
                DB::rollBack();
                throw $e;
            }
            $status = $this->s['blocked'] ? DirectorySyncRun::BLOCKED : ($this->s['errors'] ? DirectorySyncRun::PARTIAL : DirectorySyncRun::COMPLETED);
            if ($this->s['blocked']) {
                [$errorCode, $errorMessage] = ['removal_threshold', $this->s['blocked']];
            }
        } catch (GoogleDirectoryException $e) {
            [$errorCode, $errorMessage] = [$e->errorCode, $e->getMessage()];
            $this->log('error', 'error', $e->getMessage(), array_filter(['code' => $e->errorCode, 'http' => $e->status, 'transient' => $e->transient ?: null]));
        } catch (Throwable $e) {
            Log::error('Falha na importação do diretório Google', ['run' => $run->id, 'error' => Masker::error($e)]);
            [$errorCode, $errorMessage] = ['internal_error', 'Erro interno durante a importação (consulte o correlation ID).'];
            $this->log('error', 'error', $errorMessage, ['code' => 'internal_error']);
        }

        $t = $this->s['totals'];
        $this->log(match ($status) {
            DirectorySyncRun::COMPLETED => 'success', DirectorySyncRun::PARTIAL, DirectorySyncRun::BLOCKED => 'warning', default => 'error'
        }, 'finish',
            sprintf('Execução %s em %.1f s — usuários: %d criado(s), %d atualizado(s), %d desativado(s), %d inalterado(s), %d ignorado(s); grupos: %d; vínculos +%d/−%d; erros: %d.',
                ['completed' => 'concluída', 'partial' => 'concluída com erros', 'blocked' => 'bloqueada pela trava', 'failed' => 'falhou'][$status],
                microtime(true) - $started, $t['created'], $t['updated'], $t['disabled'], $t['unchanged'], $t['excluded'], $t['groups'], $t['memberships_added'], $t['memberships_removed'], $t['errors']));

        $run->update([
            'status' => $status,
            'finished_at' => now(),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'totals' => $this->s['totals'],
            'errors' => array_slice($this->s['errors'], 0, 200),
            'plan' => $preview ? ['changes' => $this->s['sample'], 'note' => 'Prévia: nenhuma alteração foi gravada.'] : null,
            'log' => $this->s['log'],
            'error_code' => $errorCode,
            'error_message' => $errorMessage ? mb_substr($errorMessage, 0, 500) : null,
            'cursor_advanced' => ! $preview && $status === DirectorySyncRun::COMPLETED, // aqui: "última rodada completa sem erro"
        ]);
        $this->afterRun($run->fresh());
    }

    private function afterRun(DirectorySyncRun $run): void
    {
        $action = match ($run->status) {
            DirectorySyncRun::COMPLETED, DirectorySyncRun::PARTIAL => 'directory.sync_completed',
            DirectorySyncRun::BLOCKED => 'directory.sync_blocked',
            default => 'directory.sync_failed',
        };
        AuditLogger::record($action, 'directory_sync_run', $run->id, ['mode' => $run->mode, 'status' => $run->status, 'totals' => $run->totals, 'code' => $run->error_code, 'provider' => AuthMethods::GOOGLE],
            outcome: in_array($run->status, [DirectorySyncRun::COMPLETED, DirectorySyncRun::PARTIAL], true) ? 'success' : ($run->status === DirectorySyncRun::BLOCKED ? 'blocked' : 'failure'));

        $alertCodes = ['credential_invalid', 'credential_missing', 'delegation_missing', 'admin_invalid', 'scope_missing', 'not_authorized', 'api_disabled', 'removal_threshold'];
        if ($run->mode !== 'preview' && in_array($run->error_code, $alertCodes, true)) {
            $admin = User::where('is_active', true)->whereNotNull('email')->get()->first(fn (User $u) => $u->isAdmin());
            if ($admin) {
                $this->settings->recordValidation($this->type(), false, ['step' => 'sync', 'code' => $run->error_code, 'message' => $run->error_message], $admin);
            }
            $this->notifier->adminAlert('google-directory:'.$run->id, '['.config('app.name').'] Importação do Google: '.$run->error_code, "A importação do diretório do Google terminou com '{$run->status}' ({$run->error_code}): {$run->error_message}\n\nConfigurações → Autenticação — usuários e grupos.");
        }
    }

    // ------------------------------------------------------------------ leitura (sem gravar nada)

    /**
     * Lê o diretório inteiro: grupos do escopo, membros de cada um e todos os usuários. Qualquer falha de leitura interrompe a
     * rodada ANTES de gravar (leitura incompleta nunca vira remoção).
     *
     * @param  array<string,mixed>  $cfg
     * @return array{groups:array<string,array<string,mixed>>, members:array<string,array<string,string>>, missingGroups:list<string>, users:array<string,array<string,mixed>>}
     */
    private function fetch(GoogleDirectoryClient $client, array $cfg): array
    {
        $groups = [];
        $missing = [];
        if (GoogleDirectorySettings::allDirectory($cfg)) {
            foreach ($client->groupsPages() as $page) {
                $this->s['totals']['pages']++;
                foreach ($page as $g) {
                    $groups[mb_strtolower((string) $g['id'])] = $g;
                }
            }
            $this->log('info', 'groups', count($groups).' grupo(s) lido(s) do domínio.');
        } else {
            foreach ((array) $cfg['groups'] as $entry) {
                try {
                    $g = $client->group((string) $entry['id']);
                    $groups[mb_strtolower((string) $g['id'])] = $g;
                } catch (GoogleDirectoryException $e) {
                    if ($e->errorCode !== 'not_found') {
                        throw $e;
                    }
                    $missing[] = (string) $entry['id'];
                    $this->recordError('group', (string) $entry['id'], 'group_not_found', 'Grupo não encontrado no Google Workspace: '.$entry['id']);
                }
            }
            $this->log('info', 'groups', count($groups).' de '.count((array) $cfg['groups']).' grupo(s) selecionado(s) encontrado(s).');
        }

        $members = [];
        foreach (array_keys($groups) as $gid) {
            $members[$gid] = [];
            foreach ($client->membersPages($gid) as $page) {
                $this->s['totals']['pages']++;
                foreach ($page as $m) {
                    if (mb_strtoupper((string) ($m['type'] ?? 'USER')) === 'USER' && ! empty($m['id'])) {
                        $members[$gid][(string) $m['id']] = mb_strtolower((string) ($m['email'] ?? ''));
                    }
                }
            }
        }
        $this->log('info', 'members', 'Membros lidos de '.count($members).' grupo(s) (inclui aninhados).');

        $users = [];
        foreach ($client->usersPages() as $page) {
            $this->s['totals']['pages']++;
            foreach ($page as $u) {
                if (! empty($u['id'])) {
                    $users[(string) $u['id']] = $u;
                }
            }
        }
        $this->s['totals']['fetched'] = count($users);
        $this->log('info', 'users', count($users).' usuário(s) lido(s) do domínio.');

        return ['groups' => $groups, 'members' => $members, 'missingGroups' => $missing, 'users' => $users];
    }

    // ------------------------------------------------------------------ gravação (uma transação)

    /**
     * @param  array{groups:array<string,array<string,mixed>>, members:array<string,array<string,string>>, missingGroups:list<string>, users:array<string,array<string,mixed>>}  $f
     * @param  array<string,mixed>  $cfg
     */
    private function apply(array $f, array $cfg): void
    {
        $tenant = $this->s['tenant'];
        $all = GoogleDirectorySettings::allDirectory($cfg);
        $candidates = $all ? array_keys($f['users']) : array_keys(array_replace(...array_values($f['members'] ?: [[]])));

        // usuários locais desta origem: por id do Google e, para ativar contas cadastradas à mão, por e-mail (somente origem google)
        $bySubject = User::where('auth_source', User::SOURCE_GOOGLE)->whereNotNull('idp_subject')->get()->keyBy('idp_subject');
        $pendingByEmail = User::where('auth_source', User::SOURCE_GOOGLE)->whereNull('idp_subject')->get()->keyBy(fn (User $u) => mb_strtolower((string) $u->email));
        $localIds = []; // id do Google => id local
        $emailToId = [];
        $disable = [];
        $affected = [];

        foreach ($candidates as $gid) {
            $u = $f['users'][$gid] ?? null;
            if ($u === null) {
                $this->s['totals']['excluded']++; // membro de outro domínio/organização: fora da importação

                continue;
            }
            $this->upsertUser((string) $gid, $u, $bySubject, $pendingByEmail, $localIds, $disable, $affected);
        }
        foreach ($f['users'] as $gid => $u) {
            if (isset($bySubject[(string) $gid]) && ! isset($localIds[(string) $gid])) {
                $localIds[(string) $gid] = $bySubject[(string) $gid]->id; // fora do escopo, mas existe: serve de gestor/vínculo
            }
        }
        foreach ($localIds as $gid => $id) {
            if (isset($f['users'][$gid]['primaryEmail'])) {
                $emailToId[mb_strtolower((string) $f['users'][$gid]['primaryEmail'])] = $id;
            }
        }
        $this->resolveManagers($candidates, $f['users'], $localIds, $emailToId);

        // grupos e vínculos
        $presentGroupIds = [];
        foreach ($f['groups'] as $gid => $g) {
            $presentGroupIds[] = $gid;
            $group = DirectoryGroup::firstOrNew(['entra_tenant_id' => $tenant, 'object_id' => $gid]);
            $isNew = ! $group->exists;
            $group->fill(['display_name' => mb_substr((string) ($g['name'] ?? $g['email'] ?? $gid), 0, 256), 'mail' => mb_substr((string) ($g['email'] ?? ''), 0, 256), 'description' => mb_substr((string) ($g['description'] ?? ''), 0, 1024), 'security_enabled' => null, 'removed_at' => null, 'synced_at' => now()]);
            $group->save();
            $this->s['totals']['groups']++;
            if ($isNew) {
                $this->sample('create', 'group', (string) $group->display_name, null);
            }
            $desired = [];
            foreach ($f['members'][$gid] ?? [] as $memberGid => $email) {
                if (isset($localIds[(string) $memberGid])) {
                    $desired[$localIds[(string) $memberGid]] = true;
                }
            }
            $this->syncMemberships($group, $desired, $affected);
        }
        // grupos que saíram do escopo ou foram apagados no Google: ficam registrados como removidos (não concedem mais nada)
        $gone = DirectoryGroup::where('entra_tenant_id', $tenant)->whereNull('removed_at')->when($presentGroupIds, fn ($q) => $q->whereNotIn('object_id', $presentGroupIds))->get();
        foreach ($gone as $group) {
            $group->forceFill(['removed_at' => now(), 'synced_at' => now()])->save();
            $this->s['totals']['groups_removed']++;
            foreach (DirectoryMembership::where('directory_group_id', $group->id)->whereNull('removed_at')->pluck('user_id') as $uid) {
                $affected[$uid] = true;
            }
        }

        // desativações: usuário que sumiu do Google (excluído), com trava contra remoção em massa
        $known = User::where('auth_source', User::SOURCE_GOOGLE)->whereNotNull('idp_subject')->whereNotNull('directory_synced_at')->where('is_active', true)->get();
        foreach ($known as $user) {
            if (! isset($f['users'][(string) $user->idp_subject]) && ! isset($disable[(string) $user->idp_subject])) {
                $disable[(string) $user->idp_subject] = 'directory_deleted';
            }
        }
        $base = $known->count();
        if ($base > 0 && $f['users'] === []) {
            $this->s['blocked'] = 'O Google devolveu um diretório vazio e existem '.$base.' conta(s) importada(s) ativa(s); nenhuma conta foi desativada.';
        } elseif ($this->exceedsThreshold(count($disable), $base)) {
            $this->s['blocked'] = 'Desativação de '.count($disable)." de $base usuários ultrapassa a trava de segurança; nenhuma conta foi desativada.";
        }
        if ($this->s['blocked']) {
            $this->log('warning', 'safety', $this->s['blocked'], ['code' => 'removal_threshold', 'limit' => (float) config('bpm.directory.max_removal_ratio', 0.3)]);
        } else {
            $this->log('info', 'disable', $disable ? count($disable).' conta(s) a desativar por sinal do diretório (excluída/suspensa no Google).' : 'Nenhuma conta a desativar.');
            foreach ($disable as $subject => $reason) {
                $user = $bySubject[(string) $subject] ?? User::where('auth_source', User::SOURCE_GOOGLE)->where('idp_subject', (string) $subject)->first();
                if ($user && $user->is_active !== false) {
                    $user->forceFill(['is_active' => false, 'account_enabled' => $reason === 'directory_disabled' ? false : $user->account_enabled, 'disabled_reason' => $reason, 'disabled_at' => now()])->save();
                    $this->s['totals']['disabled']++;
                    $this->sample('disable', 'user', $user->name, $user->email);
                    AuditLogger::record('directory.user_disabled', 'user', $user->id, ['reason' => $reason, 'provider' => AuthMethods::GOOGLE], context: ['object_name' => $user->name]);
                    $affected[$user->id] = true;
                }
            }
        }

        $changed = $this->recomputeRolesFor(array_keys($affected));
        $this->log('info', 'roles', count($affected).' usuário(s) com vínculos alterados; papéis/raias recalculados pelos mapeamentos — '.$changed.' acesso(s) efetivo(s) mudaram.');
    }

    /**
     * @param  array<string,mixed>  $u
     * @param  Collection<string,User>  $bySubject
     * @param  Collection<string,User>  $pendingByEmail
     * @param  array<string,string>  $localIds
     * @param  array<string,string>  $disable
     * @param  array<string,bool>  $affected
     */
    private function upsertUser(string $gid, array $u, $bySubject, $pendingByEmail, array &$localIds, array &$disable, array &$affected): void
    {
        $cfg = $this->s['cfg'];
        $email = mb_strtolower(trim((string) ($u['primaryEmail'] ?? '')));
        $suspended = (bool) ($u['suspended'] ?? false) || (bool) ($u['archived'] ?? false);
        $name = mb_substr(trim((string) ($u['name']['fullName'] ?? '')) ?: $email, 0, 200);
        $department = $this->primaryOrg($u);
        $registration = $this->externalId($u);

        /** @var User|null $user */
        $user = $bySubject[$gid] ?? null;
        $bound = false;
        if (! $user && $email !== '' && isset($pendingByEmail[$email])) {
            $user = $pendingByEmail[$email]; // conta cadastrada pelo administrador: ativa com o id do Google
            $bound = true;
        }
        if (! $user) {
            if ($email === '') {
                $this->s['totals']['skipped']++;

                return;
            }
            if (User::whereRaw('LOWER(email) = ?', [$email])->where('auth_source', '!=', User::SOURCE_GOOGLE)->exists()) {
                $this->recordError('user', $gid, 'email_in_use', 'O e-mail já pertence a uma conta de outra origem; não há fusão por e-mail.');

                return;
            }
            if ($suspended && ! $cfg['includeSuspended']) {
                $this->s['totals']['excluded']++;

                return;
            }
            $user = new User([
                'auth_source' => User::SOURCE_GOOGLE, 'idp_subject' => $gid, 'idp_tenant' => substr((string) strrchr($email, '@'), 1), 'is_active' => ! $suspended,
                'token_roles' => [], 'token_groups' => [], 'directory_roles' => [], 'directory_groups' => [], 'roles' => [], 'groups' => [],
                'manual_roles' => User::defaultManualRoles(),
            ]);
        }
        $tracked = ['name', 'email', 'upn', 'department', 'area', 'registration_number', 'account_enabled'];
        $before = $user->exists ? $user->only($tracked) : null;
        $user->fill(['name' => $name, 'email' => $email, 'upn' => $email, 'department' => $department, 'area' => $department, 'user_type' => 'Member', 'account_enabled' => ! $suspended]);
        if ($registration !== null) {
            $user->registration_number = $registration;
        }
        $user->auth_source = User::SOURCE_GOOGLE;
        $user->idp_subject = $gid;
        $user->idp_tenant ??= substr((string) strrchr($email, '@'), 1);
        $user->directory_synced_at = now();

        if (! $user->exists) {
            $user->recomputeEffectiveAccess();
            $user->save();
            $localIds[$gid] = $user->id;
            $this->s['totals']['created']++;
            $this->sample('create', 'user', $user->name, $user->email);
            AuditLogger::record('directory.user_created', 'user', $user->id, ['userType' => 'Member', 'enabled' => $user->is_active, 'provider' => AuthMethods::GOOGLE], context: ['object_name' => $user->name]);
            $affected[$user->id] = true;

            return;
        }
        $localIds[$gid] = $user->id;
        if ($suspended) {
            $disable[$gid] = 'directory_disabled';
        } elseif ($user->is_active === false && str_starts_with((string) $user->disabled_reason, 'directory_')) {
            $user->is_active = true;
            $user->disabled_reason = null;
            $user->disabled_at = null;
            $this->s['totals']['reenabled']++;
            $affected[$user->id] = true;
        }
        if ($bound || $before !== $user->only($tracked) || $user->isDirty('is_active')) {
            $this->s['totals']['updated']++;
            $this->sample('update', 'user', $user->name, $user->email);
        } else {
            $this->s['totals']['unchanged']++;
        }
        $user->save();
    }

    /** @param array<string,true> $desired id local => true */
    private function syncMemberships(DirectoryGroup $group, array $desired, array &$affected): void
    {
        $existing = DirectoryMembership::where('directory_group_id', $group->id)->get()->keyBy('user_id');
        foreach ($desired as $userId => $_) {
            $m = $existing[$userId] ?? null;
            if (! $m) {
                DirectoryMembership::create(['directory_group_id' => $group->id, 'user_id' => $userId, 'source' => 'google', 'synced_at' => now()]);
                $this->s['totals']['memberships_added']++;
                $affected[$userId] = true;
            } elseif ($m->removed_at !== null) {
                $m->forceFill(['removed_at' => null, 'synced_at' => now()])->save();
                $this->s['totals']['memberships_added']++;
                $affected[$userId] = true;
            } else {
                $m->forceFill(['synced_at' => now()])->save();
            }
        }
        foreach ($existing as $userId => $m) {
            if (! isset($desired[$userId]) && $m->removed_at === null) {
                $m->forceFill(['removed_at' => now(), 'synced_at' => now()])->save();
                $this->s['totals']['memberships_removed']++;
                $affected[$userId] = true;
            }
        }
    }

    /**
     * Gestor pelo e-mail em relations[type=manager], só entre contas Google já conhecidas; nunca por texto livre.
     *
     * @param  list<int|string>  $candidates
     * @param  array<string,array<string,mixed>>  $users
     * @param  array<string,string>  $localIds
     * @param  array<string,string>  $emailToId
     */
    private function resolveManagers(array $candidates, array $users, array $localIds, array $emailToId): void
    {
        foreach ($candidates as $gid) {
            $uid = $localIds[(string) $gid] ?? null;
            if (! $uid) {
                continue;
            }
            $managerEmail = null;
            foreach ((array) ($users[$gid]['relations'] ?? []) as $r) {
                if (mb_strtolower((string) ($r['type'] ?? '')) === 'manager' && ! empty($r['value'])) {
                    $managerEmail = mb_strtolower((string) $r['value']);
                    break;
                }
            }
            $managerId = $managerEmail !== null ? ($emailToId[$managerEmail] ?? null) : null;
            if ($managerId === $uid) {
                $managerId = null;
            }
            $query = User::where('id', $uid);
            if ($managerId === null) {
                $query->whereNotNull('manager_user_id')->update(['manager_user_id' => null]);
            } else {
                $query->where(fn ($q) => $q->whereNull('manager_user_id')->orWhere('manager_user_id', '!=', $managerId))->update(['manager_user_id' => $managerId]);
            }
        }
    }

    /** @param array<string,mixed> $u */
    private function primaryOrg(array $u): ?string
    {
        $orgs = (array) ($u['organizations'] ?? []);
        foreach ($orgs as $o) {
            if (! empty($o['primary']) && ! empty($o['department'])) {
                return mb_substr((string) $o['department'], 0, 200);
            }
        }
        foreach ($orgs as $o) {
            if (! empty($o['department'])) {
                return mb_substr((string) $o['department'], 0, 200);
            }
        }

        return null;
    }

    /** Matrícula = externalIds do tipo "organization" (padrão do Admin Console para ID de funcionário). */
    private function externalId(array $u): ?string
    {
        foreach ((array) ($u['externalIds'] ?? []) as $e) {
            if (mb_strtolower((string) ($e['type'] ?? '')) === 'organization' && ! empty($e['value'])) {
                return mb_substr((string) $e['value'], 0, 100);
            }
        }

        return null;
    }

    private function exceedsThreshold(int $count, int $base): bool
    {
        $ratio = (float) config('bpm.directory.max_removal_ratio', 0.3);

        return $count > 10 && $base > 0 && ($count / $base) > $ratio;
    }

    /**
     * Recalcula papéis/grupos vindos do diretório pelos mapeamentos explícitos (negar por padrão).
     *
     * @param  list<string>|null  $userIds  null = todos os usuários Google
     */
    public function recomputeRoles(?array $userIds = null): int
    {
        return $this->recomputeRolesFor($userIds);
    }

    /** @param list<string>|null $userIds */
    private function recomputeRolesFor(?array $userIds): int
    {
        $mappings = DirectoryRoleMapping::where('enabled', true)->get()->groupBy(fn ($m) => mb_strtolower($m->entra_group_id));
        $validRoles = array_values((array) config('bpm.roles'));
        $privileged = (array) config('bpm.privileged_roles');
        $validGroups = BpmGroup::pluck('key')->all();
        $query = User::query()->where('auth_source', User::SOURCE_GOOGLE)->whereNotNull('idp_subject');
        if ($userIds !== null) {
            if ($userIds === []) {
                return 0;
            }
            $query->whereIn('id', $userIds);
        }
        $changed = 0;
        foreach ($query->get() as $user) {
            $groupIds = DirectoryMembership::query()
                ->join('directory_group', 'directory_group.id', '=', 'directory_membership.directory_group_id')
                ->where('directory_membership.user_id', $user->id)->whereNull('directory_membership.removed_at')->whereNull('directory_group.removed_at')
                ->pluck('directory_group.object_id')->map(fn ($v) => mb_strtolower((string) $v))->all();
            $roles = [];
            $groups = [];
            foreach ($groupIds as $gid) {
                foreach ($mappings[$gid] ?? [] as $mapping) {
                    if ($mapping->tmsa_group_key && in_array($mapping->tmsa_group_key, $validGroups, true)) {
                        $groups[] = $mapping->tmsa_group_key;
                    }
                    foreach ((array) $mapping->tmsa_roles as $role) {
                        if (in_array($role, $validRoles, true) && (! in_array($role, $privileged, true) || $mapping->privileged)) {
                            $roles[] = $role;
                        }
                    }
                }
            }
            $roles = array_values(array_unique($roles));
            $groups = array_values(array_unique($groups));
            sort($roles);
            sort($groups);
            if (['roles' => $user->directory_roles ?? [], 'groups' => $user->directory_groups ?? []] === ['roles' => $roles, 'groups' => $groups] && $user->directory_roles !== null) {
                continue;
            }
            $effectiveBefore = ['roles' => $user->roles ?? [], 'groups' => $user->groups ?? []];
            $user->directory_roles = $roles;
            $user->directory_groups = $groups;
            $user->token_roles ??= [];
            $user->token_groups ??= [];
            $user->recomputeEffectiveAccess();
            $user->save();
            $effectiveAfter = ['roles' => $user->roles, 'groups' => $user->groups];
            if ($effectiveBefore !== $effectiveAfter) {
                $changed++;
                if (isset($this->s['totals'])) {
                    $this->s['totals']['roles_changed']++;
                    $this->sample('roles', 'user', $user->name, $user->email, $effectiveAfter);
                }
                AuditLogger::record('directory.user_roles_changed', 'user', $user->id, ['source' => 'directory', 'provider' => AuthMethods::GOOGLE], diff: AuditDiff::between($effectiveBefore, $effectiveAfter), context: ['object_name' => $user->name]);
            }
        }

        return $changed;
    }

    // ------------------------------------------------------------------ apoio

    private function recordError(string $type, ?string $id, string $code, string $message): void
    {
        $this->s['errors'][] = ['type' => $type, 'id' => $id, 'code' => $code, 'message' => $message];
        $this->s['totals']['errors']++;
        if ($this->s['totals']['errors'] <= 20) {
            $this->log('warning', 'record_error', "Erro no registro ($type): $message", ['code' => $code, 'id' => $id]);
        }
    }

    /** @param array<string,mixed> $data */
    private function log(string $level, string $step, string $message, array $data = []): void
    {
        if (! isset($this->s['log']) || count($this->s['log']) >= 400) {
            return;
        }
        $this->s['log'][] = array_filter([
            'at' => now()->toIso8601String(),
            'ms' => (int) round((microtime(true) - (float) ($this->s['started'] ?? microtime(true))) * 1000),
            'level' => $level, 'step' => $step, 'message' => mb_substr($message, 0, 500),
            'data' => $data ? Masker::mask($data) : null,
        ], fn ($v) => $v !== null);
    }

    /** @param array<string,mixed>|null $extra */
    private function sample(string $action, string $type, string $label, ?string $email, ?array $extra = null): void
    {
        if (! ($this->s['preview'] ?? false) || count($this->s['sample']) >= 100) {
            return;
        }
        $this->s['sample'][] = array_filter(['action' => $action, 'type' => $type, 'label' => $label, 'hint' => Masker::emailHint($email), 'access' => $extra], fn ($v) => $v !== null);
    }

    /** Estado resumido para a tela. */
    public function overview(): array
    {
        $cfg = $this->config();
        $runs = fn () => DirectorySyncRun::whereIn('transport', self::TRANSPORTS)->where('mode', '!=', 'preview');
        $last = $runs()->latest('created_at')->first();
        $lastOk = $runs()->whereIn('status', [DirectorySyncRun::COMPLETED, DirectorySyncRun::PARTIAL])->latest('finished_at')->first();
        $alerts = [];
        if ($cfg['enabled'] && (! $lastOk || $lastOk->finished_at?->lt(now()->subHours((int) $cfg['staleAfterHours'])))) {
            $alerts[] = ['code' => 'stale', 'message' => 'Nenhuma importação concluída nas últimas '.$cfg['staleAfterHours'].' horas.'];
        }
        if ($last && in_array($last->error_code, ['credential_invalid', 'credential_missing', 'delegation_missing', 'admin_invalid', 'scope_missing', 'not_authorized', 'api_disabled', 'removal_threshold'], true)) {
            $alerts[] = ['code' => $last->error_code, 'message' => (string) $last->error_message];
        }
        $next = null;
        if ($cfg['enabled'] && $cfg['scheduleMinutes'] > 0) {
            $base = $last instanceof DirectorySyncRun && $last->finished_at !== null ? $last->finished_at : now();
            $next = $base->copy()->addMinutes((int) $cfg['scheduleMinutes'])->toIso8601String();
        }
        $tenant = $this->tenantKey($cfg);

        return [
            'lastSuccessAt' => $lastOk?->finished_at?->toIso8601String(),
            'nextRunAt' => $next,
            'alerts' => $alerts,
            'counts' => [
                'users' => User::where('auth_source', User::SOURCE_GOOGLE)->whereNotNull('directory_synced_at')->count(),
                'activeUsers' => User::where('auth_source', User::SOURCE_GOOGLE)->whereNotNull('directory_synced_at')->where('is_active', true)->count(),
                'groups' => DirectoryGroup::where('entra_tenant_id', $tenant)->whereNull('removed_at')->count(),
                'memberships' => DirectoryMembership::whereNull('removed_at')->whereIn('directory_group_id', DirectoryGroup::where('entra_tenant_id', $tenant)->pluck('id'))->count(),
            ],
        ];
    }

    /** Chamado pelo agendador: dispara se a periodicidade venceu (só com o Google como provedor). */
    public function runIfDue(): ?DirectorySyncRun
    {
        if (AuthMethods::identityProvider() !== AuthMethods::GOOGLE) {
            return null;
        }
        $cfg = $this->config();
        if (! $cfg['enabled'] || (int) $cfg['scheduleMinutes'] <= 0 || $this->type()->missing($cfg)) {
            return null;
        }
        $last = DirectorySyncRun::whereIn('transport', self::TRANSPORTS)->where('mode', '!=', 'preview')->latest('created_at')->first();
        if ($last && ($last->isActive() || $last->created_at?->gt(now()->subMinutes((int) $cfg['scheduleMinutes'])))) {
            return null;
        }

        return $this->request('full', 'schedule', null);
    }
}
