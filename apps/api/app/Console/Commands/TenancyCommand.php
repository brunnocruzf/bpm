<?php

namespace App\Console\Commands;

use App\Audit\AuditContext;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Support\AuditLogger;
use App\Tenancy\BootGuard;
use App\Tenancy\FlowableRedeploy;
use App\Tenancy\HostNormalizer;
use App\Tenancy\TenancyBoot;
use App\Tenancy\TenancyConfig;
use App\Tenancy\TenantRls;
use App\Tenancy\TenantTables;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multiempresa (roadmap docs/multi-tenancy). Não liga nada: só cadastra o tenant legado e mostra o estado.
 *   bpm:tenancy status                      → modo, estratégia e violações das guardas de boot
 *   bpm:tenancy bootstrap [--host=...]      → cria (idempotente) o tenant da organização desta instância e, opcionalmente, o domínio primário
 */
class TenancyCommand extends Command
{
    protected $signature = 'bpm:tenancy
        {action=status : status | bootstrap | reconcile | flowable-redeploy | verify-fks | rls-status | rls-enforce | rls-release}
        {--host= : Domínio primário do tenant legado (bootstrap)}
        {--apply : flowable-redeploy e rls-enforce/rls-release: executa de verdade (sem isto só mostra o plano)}';

    protected $description = 'Estado da multiempresa e cadastro do tenant legado (não liga a multiempresa)';

    private const ACTOR = 'console (bpm:tenancy)';

    public function handle(): int
    {
        return match ((string) $this->argument('action')) {
            'status' => $this->status(),
            'bootstrap' => AuditContext::as(self::ACTOR, fn () => $this->bootstrap()),
            'reconcile' => TenantRls::withoutRls('reconciliação do cadastro entre tenants', fn () => $this->reconcile()),
            'verify-fks' => $this->verifyForeignKeys(),
            'rls-status' => $this->rlsStatus(),
            'rls-enforce' => $this->rlsForce(true),
            'rls-release' => $this->rlsForce(false),
            'flowable-redeploy' => AuditContext::as(self::ACTOR, fn () => $this->flowableRedeploy()),
            default => $this->invalidAction(),
        };
    }

    private function status(): int
    {
        $config = TenancyConfig::fromConfig();
        $hasTables = Schema::hasTable('tenant');
        $tenants = $hasTables ? Tenant::query()->where('status', '!=', Tenant::STATUS_ARCHIVED)->count() : null;
        $legacy = $hasTables && $config->legacyKey !== '' ? Tenant::query()->where('slug', $config->legacyKey)->exists() : null;

        $this->line('Multiempresa: '.($config->enabled ? 'LIGADA' : 'desligada (modo legado)'));
        $this->line('Estratégia: '.$config->strategy.' · resolução: '.$config->resolutionMode);
        $this->line('Tenants ativos: '.($tenants ?? 'tabela ainda não migrada'));
        $this->line('Fundação de dados (tenant_id obrigatório): '.$this->yesNo(TenancyBoot::DATA_FOUNDATION_READY, 'pronta', 'pendente (Fase 2)'));
        $this->line('RLS vale para este papel: '.$this->yesNo(TenantRls::enforced(), 'sim', 'não (bpm:tenancy rls-status)'));
        $this->line('Proxies confiáveis: '.($config->trustsAnyProxy() ? '* (qualquer um)' : 'lista explícita'));

        $violations = BootGuard::violations($config, TenancyBoot::DATA_FOUNDATION_READY, $config->enabled && $config->strategy === 'shared+rls' && TenantRls::enforced(), $tenants, $legacy);
        foreach ($violations as $violation) {
            $this->warn($violation);
        }

        return $violations === [] ? self::SUCCESS : self::FAILURE;
    }

    private function bootstrap(): int
    {
        if (! Schema::hasTable('tenant')) {
            $this->error('Rode as migrações antes (php artisan migrate).');

            return self::FAILURE;
        }
        $slug = strtolower(trim((string) config('bpm.organization.key')));
        $name = (string) config('bpm.organization.name');
        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $slug) !== 1) {
            $this->error('BPM_ORGANIZATION_KEY não serve como slug de tenant.');

            return self::FAILURE;
        }
        $host = null;
        if (($raw = (string) $this->option('host')) !== '') {
            $host = HostNormalizer::normalize($raw);
            if ($host === null) {
                $this->error('Host inválido.');

                return self::FAILURE;
            }
        }

        DB::transaction(function () use ($slug, $name, $host) {
            $tenant = Tenant::query()->whereRaw('lower(slug) = ?', [$slug])->first();
            if ($tenant === null) {
                $tenant = Tenant::create(['slug' => $slug, 'name' => $name, 'status' => Tenant::STATUS_ACTIVE, 'strategy' => 'shared']);
                AuditLogger::record('tenant.created', 'tenant', $tenant->id, ['slug' => $slug, 'legacy' => true]);
                $this->info("Tenant legado criado: {$slug}.");
            } else {
                $this->line("Tenant legado já existe: {$slug}.");
            }
            if ($host !== null && ! $tenant->domains()->whereRaw('lower(hostname) = ?', [$host])->exists()) {
                $hasPrimary = $tenant->domains()->where('is_primary', true)->exists();
                $tenant->domains()->create(['hostname' => $host, 'is_primary' => ! $hasPrimary, 'status' => TenantDomain::STATUS_ACTIVE, 'verified_at' => now()]);
                AuditLogger::record('tenant.domain_added', 'tenant', $tenant->id, ['hostname' => $host]);
                $this->info("Domínio cadastrado: {$host}.");
            }
        });

        return self::SUCCESS;
    }

    /** Relatório de reconciliação (roadmap, passo 4): por tabela de negócio, linhas totais, sem tenant e com tenant inexistente. */
    private function reconcile(): int
    {
        if (! Schema::hasTable('tenant')) {
            $this->error('Rode as migrações antes (php artisan migrate).');

            return self::FAILURE;
        }
        $bad = 0;
        $total = 0;
        foreach (TenantTables::owned() as $table) {
            if (! Schema::hasColumn($table, 'tenant_id')) {
                $this->warn("{$table}: sem tenant_id");
                $bad++;

                continue;
            }
            $rows = DB::table($table)->count();
            $null = DB::table($table)->whereNull('tenant_id')->count();
            $orphan = DB::table($table)->whereNotNull('tenant_id')->whereNotIn('tenant_id', DB::table('tenant')->select('id'))->count();
            $total += $rows;
            if ($null > 0 || $orphan > 0) {
                $this->warn("{$table}: {$rows} linhas, {$null} sem tenant, {$orphan} com tenant inexistente");
                $bad++;
            }
        }
        $this->line(count(TenantTables::owned()).' tabelas de negócio, '.$total.' linhas, '.$bad.' com problema.');

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** D6: reimplanta com o tenantId as definições ativas do tenant legado. Sem --apply só mostra o plano. */
    private function flowableRedeploy(): int
    {
        $slug = strtolower(trim((string) config('bpm.organization.key')));
        $tenant = Schema::hasTable('tenant') ? Tenant::query()->whereRaw('lower(slug) = ?', [$slug])->first() : null;
        if ($tenant === null) {
            $this->error('Tenant legado não encontrado (rode a migração e bpm:tenancy bootstrap).');

            return self::FAILURE;
        }
        $service = app(FlowableRedeploy::class);
        $apply = (bool) $this->option('apply');
        $rows = $apply ? $service->apply($tenant) : $service->plan($tenant);
        foreach ($rows as $row) {
            $this->line(sprintf('%-40s v%-3s %-20s em andamento: %d%s', $row['catalogKey'], $row['version'], $row['state'], $row['runningInstances'], isset($row['result']) ? '  → '.$row['result'] : ''));
        }
        $failed = count(array_filter($rows, fn ($r) => ($r['result'] ?? null) === 'failed'));
        $this->line(count($rows).' definição(ões) ativa(s) '.($apply ? 'processada(s)' : 'no plano (nada foi alterado; use --apply)').($failed > 0 ? ", {$failed} falhou" : '').'.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Guarda estrutural (PostgreSQL): toda FK simples entre tabelas de tenant precisa de uma FK composta (tenant_id, coluna) gêmea. */
    private function verifyForeignKeys(): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->line('Verificação das FKs compostas só no PostgreSQL (o SQLite não adiciona FK por ALTER).');

            return self::SUCCESS;
        }
        $global = "'".implode("','", TenantTables::GLOBAL)."'";
        $missing = DB::select("
            select c.conrelid::regclass::text as child, ca.attname as col, c.confrelid::regclass::text as parent
            from pg_constraint c
            join pg_attribute ca on ca.attrelid = c.conrelid and ca.attnum = c.conkey[1]
            join pg_attribute pa on pa.attrelid = c.confrelid and pa.attnum = c.confkey[1]
            where c.contype = 'f' and array_length(c.conkey, 1) = 1 and pa.attname = 'id' and c.connamespace = current_schema()::regnamespace
              and c.conrelid::regclass::text not in ({$global}) and c.confrelid::regclass::text not in ({$global})
              and not exists (
                select 1 from pg_constraint t where t.contype = 'f' and t.conrelid = c.conrelid and t.confrelid = c.confrelid
                  and array_length(t.conkey, 1) = 2 and t.conkey[2] = c.conkey[1]
              )
        ");
        foreach ($missing as $row) {
            $this->warn("{$row->child}.{$row->col} → {$row->parent}: sem FK composta (tenant_id, {$row->col})");
        }
        $this->line(count($missing).' relação(ões) sem FK composta.');

        return $missing === [] ? self::SUCCESS : self::FAILURE;
    }

    /** Estado do RLS e do papel do banco (PostgreSQL). Não revela dados. */
    private function rlsStatus(): int
    {
        $s = TenantRls::status();
        if (! $s['supported']) {
            $this->line('RLS só existe no PostgreSQL.');

            return self::SUCCESS;
        }
        $this->line("Papel do banco: {$s['role']} · superusuário: ".$this->yesNo($s['superuser'], 'SIM', 'não').' · BYPASSRLS: '.$this->yesNo($s['bypassrls'], 'SIM', 'não'));
        $this->line("Tabelas de tenant: {$s['tables']} · com política: {$s['withPolicy']} · com FORCE: {$s['forced']} · de que o papel é dono: {$s['ownerOfTables']}");
        foreach ($s['missing'] as $table) {
            $this->warn("{$table}: sem a política tenant_isolation");
        }
        $enforced = TenantRls::enforced();
        $this->line('RLS vale para este papel (guarda G6): '.$this->yesNo($enforced, 'SIM', 'NÃO'));
        if (! $enforced) {
            if ($s['superuser'] || $s['bypassrls']) {
                $this->warn('O papel ignora o RLS (superusuário ou BYPASSRLS): use um papel comum para a aplicação.');
            } elseif ($s['ownerOfTables'] > $s['forced']) {
                $this->warn('O papel é dono de tabelas sem FORCE ROW LEVEL SECURITY: o dono ignora a política. Rode: bpm:tenancy rls-enforce --apply.');
            }
        }

        return self::SUCCESS;
    }

    /** FORCE ROW LEVEL SECURITY nas tabelas de tenant (o dono também passa a ser filtrado). Sem --apply só mostra o plano. */
    private function rlsForce(bool $force): int
    {
        $s = TenantRls::status();
        if (! $s['supported']) {
            $this->line('RLS só existe no PostgreSQL.');

            return self::SUCCESS;
        }
        if ($s['missing'] !== []) {
            $this->error('Faltam políticas em '.count($s['missing']).' tabela(s); rode as migrações antes.');

            return self::FAILURE;
        }
        $tables = array_map(fn ($r) => (string) $r->relname, DB::select("select c.relname from pg_class c where c.relkind = 'r' and c.relnamespace = current_schema()::regnamespace and exists (select 1 from pg_policy p where p.polrelid = c.oid and p.polname = ?) order by 1", [TenantRls::POLICY]));
        $verb = $force ? 'FORCE' : 'NO FORCE';
        if (! $this->option('apply')) {
            $this->line(count($tables)." tabela(s) receberiam {$verb} ROW LEVEL SECURITY (nada foi alterado; use --apply).");
            if ($force) {
                $this->warn('Ativar o FORCE só faz sentido com a multiempresa ligada em shared+rls: a aplicação precisa informar app.tenant_id em toda conexão.');
            }

            return self::SUCCESS;
        }
        foreach ($tables as $table) {
            DB::statement("ALTER TABLE \"{$table}\" {$verb} ROW LEVEL SECURITY");
        }
        $this->info(count($tables)." tabela(s) com {$verb} ROW LEVEL SECURITY.");

        return self::SUCCESS;
    }

    private function yesNo(bool $value, string $yes, string $no): string
    {
        return $value ? $yes : $no;
    }

    private function invalidAction(): int
    {
        $this->error('Ação inválida. Use: status | bootstrap | reconcile | flowable-redeploy | verify-fks | rls-status | rls-enforce | rls-release.');

        return self::INVALID;
    }
}
