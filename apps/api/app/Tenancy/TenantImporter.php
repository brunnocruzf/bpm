<?php

namespace App\Tenancy;

use App\Models\Tenant;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Restauração de UM tenant a partir de uma exportação (ADR-0050, MT-14), sem tocar nos outros: confere o manifesto e o hash de cada arquivo,
 * carrega na ordem do plano (colunas de ciclo entram vazias e são preenchidas no fim), copia os blobs e reconcilia as contagens. Linhas que já
 * existem (mesmo id) são mantidas: o audit_event é append-only e nunca é apagado, então a restauração com `replace` limpa as demais tabelas do
 * tenant antes. Só mexe em linhas com o tenant_id do pacote. Leitura e escrita direta de tabelas de tenant: arquivo revisado no lint.
 */
final class TenantImporter
{
    private const KEEP_ON_REPLACE = ['audit_event'];

    /**
     * @return array{tenantId: string, tables: array<string, array{expected: int, inserted: int, present: int}>, blobs: int, problems: list<string>}
     */
    public function import(string $dir, bool $replace = false, bool $createTenant = false): array
    {
        $manifest = $this->readManifest($dir);
        $tenantId = (string) $manifest['tenant']['id'];
        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            if (! $createTenant) {
                throw new RuntimeException('O tenant do pacote não existe neste ambiente (use createTenant para recriá-lo).');
            }
            $tenant = new Tenant;
            $tenant->forceFill(['id' => $tenantId, 'slug' => $manifest['tenant']['slug'], 'name' => $manifest['tenant']['name'], 'status' => Tenant::STATUS_SUSPENDED, 'strategy' => 'shared'])->save();
        }
        $this->verify($dir, $manifest);

        return app(TenantContext::class)->runAs($tenant, function () use ($dir, $manifest, $tenant, $replace) {
            $plan = TenantDataPlan::build();
            $report = ['tenantId' => $tenant->id, 'tables' => [], 'blobs' => 0, 'problems' => []];
            DB::transaction(function () use ($dir, $manifest, $tenant, $replace, $plan, &$report) {
                if ($replace) {
                    $this->wipe($tenant, $plan);
                }
                foreach ($manifest['order'] as $table) {
                    $report['tables'][$table] = $this->load($dir, $table, (array) ($plan['deferred'][$table] ?? []), (int) $manifest['tables'][$table]['rows'], $tenant->id);
                }
                foreach ($manifest['order'] as $table) {
                    if (! empty($plan['deferred'][$table])) {
                        $this->patchDeferred($dir, $table, (array) $plan['deferred'][$table]);
                    }
                }
            });
            $report['blobs'] = $this->restoreBlobs($dir);
            foreach ($report['tables'] as $table => $r) {
                if ($r['present'] < $r['expected']) {
                    $report['problems'][] = "{$table}: esperadas {$r['expected']} linhas, presentes {$r['present']}";
                }
            }
            AuditLogger::record('tenant.imported', 'tenant', $tenant->id, ['rows' => array_sum(array_column($report['tables'], 'inserted')), 'blobs' => $report['blobs'], 'replace' => $replace], context: ['object_name' => $tenant->name]);

            return $report;
        });
    }

    /**
     * Exclusão definitiva dos DADOS do tenant (todas as tabelas de tenant menos o audit_event, que é append-only) e dos blobs dele. As linhas de
     * tenant e tenant_domain ficam. Só chamar com as travas do TenantAdmin (arquivado, exportação verificada, dois operadores).
     *
     * @return array{rows: int, blobs: int}
     */
    public function purge(Tenant $tenant): array
    {
        return app(TenantContext::class)->runAs($tenant, function () use ($tenant) {
            $plan = TenantDataPlan::build();
            $blobs = [];
            foreach (['attachment', 'branding_asset', 'doc_asset', 'user_photo'] as $table) {
                foreach (DB::table($table)->where('tenant_id', $tenant->id)->whereNotNull('object_key')->get(['disk', 'object_key']) as $row) {
                    $blobs[] = [(string) $row->disk, (string) $row->object_key];
                }
            }
            $rows = 0;
            foreach ($plan['order'] as $table) {
                if (! in_array($table, self::KEEP_ON_REPLACE, true)) {
                    $rows += DB::table($table)->where('tenant_id', $tenant->id)->count();
                }
            }
            DB::transaction(fn () => $this->wipe($tenant, $plan));
            foreach ($blobs as [$disk, $key]) {
                try {
                    Storage::disk($disk)->delete($key);
                } catch (\Throwable) {
                    // objeto já ausente: o objetivo é não deixar o dado do tenant
                }
            }

            return ['rows' => $rows, 'blobs' => count($blobs)];
        });
    }

    /** @return array<string, mixed> */
    public function readManifest(string $dir): array
    {
        $file = rtrim($dir, '/').'/manifest.json';
        if (! is_file($file)) {
            throw new RuntimeException('manifest.json não encontrado no pacote.');
        }
        $manifest = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (($manifest['format'] ?? null) !== TenantExporter::FORMAT) {
            throw new RuntimeException('Formato de pacote desconhecido.');
        }

        return $manifest;
    }

    /** Confere o hash de cada arquivo do manifesto. @param array<string, mixed> $manifest */
    public function verify(string $dir, array $manifest): void
    {
        foreach ($manifest['tables'] as $table => $info) {
            $file = rtrim($dir, '/').'/'.$info['file'];
            if (! is_file($file) || hash_file('sha256', $file) !== $info['sha256']) {
                throw new RuntimeException("Pacote corrompido ou alterado: {$table}.");
            }
        }
        $engine = rtrim($dir, '/').'/'.$manifest['engine']['file'];
        if (! is_file($engine) || hash_file('sha256', $engine) !== $manifest['engine']['sha256']) {
            throw new RuntimeException('Pacote corrompido ou alterado: engine.');
        }
        $expected = hash('sha256', implode('', array_column($manifest['tables'], 'sha256')).$manifest['engine']['sha256']);
        if ($expected !== ($manifest['manifestSha256'] ?? null)) {
            throw new RuntimeException('Hash do manifesto não confere.');
        }
    }

    /** @param array{order: list<string>, deferred: array<string, list<string>>} $plan */
    private function wipe(Tenant $tenant, array $plan): void
    {
        foreach ($plan['deferred'] as $table => $cols) {
            DB::table($table)->where('tenant_id', $tenant->id)->update(array_fill_keys($cols, null));
        }
        foreach (array_reverse($plan['order']) as $table) {
            if (! in_array($table, self::KEEP_ON_REPLACE, true)) {
                DB::table($table)->where('tenant_id', $tenant->id)->delete();
            }
        }
    }

    /** @param list<string> $deferred @return array{expected: int, inserted: int, present: int} */
    private function load(string $dir, string $table, array $deferred, int $expected, string $tenantId): array
    {
        $inserted = 0;
        /** @var list<array<string, mixed>> $batch */
        $batch = [];
        $flush = function () use (&$batch, &$inserted, $table) {
            if ($batch !== []) {
                $inserted += (int) DB::table($table)->insertOrIgnore($batch);
                $batch = [];
            }
        };
        foreach ($this->lines(rtrim($dir, '/')."/data/{$table}.ndjson") as $row) {
            foreach ($deferred as $col) {
                $row[$col] = null;
            }
            $row['tenant_id'] = $tenantId;
            $batch[] = $row;
            if (count($batch) >= 200) {
                $flush();
            }
        }
        $flush();

        return ['expected' => $expected, 'inserted' => $inserted, 'present' => (int) DB::table($table)->where('tenant_id', $tenantId)->count()];
    }

    /** @param list<string> $cols */
    private function patchDeferred(string $dir, string $table, array $cols): void
    {
        foreach ($this->lines(rtrim($dir, '/')."/data/{$table}.ndjson") as $row) {
            $values = array_intersect_key($row, array_flip($cols));
            if (isset($row['id']) && array_filter($values, fn ($v) => $v !== null) !== []) {
                DB::table($table)->where('id', $row['id'])->update($values);
            }
        }
    }

    private function restoreBlobs(string $dir): int
    {
        $base = rtrim($dir, '/').'/blobs';
        if (! is_dir($base)) {
            return 0;
        }
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
            [$disk, $key] = explode('/', $relative, 2) + [1 => null];
            if ($key === null) {
                continue;
            }
            $stream = fopen($file->getPathname(), 'rb');
            Storage::disk($disk)->put($key, $stream);
            fclose($stream);
            $count++;
        }

        return $count;
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function lines(string $file): \Generator
    {
        $handle = fopen($file, 'rb');
        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line !== '') {
                yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        }
        fclose($handle);
    }
}
