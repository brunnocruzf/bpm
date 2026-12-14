<?php

namespace App\Tenancy;

use App\Engine\FlowableRestClient;
use App\Models\Tenant;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Exportação lógica de UM tenant (ADR-0050, MT-13/14): SQL filtrado por tenant_id, em NDJSON, na ordem de dependência do TenantDataPlan, mais os
 * blobs (anexos, identidade visual, base de conhecimento, fotos), um resumo do Flowable por tenantId e um manifesto com hash de cada arquivo.
 * Dois perfis: "entrega" (vai para o cliente: SEM segredos, credenciais locais, tokens e sessões) e "restauração" (backup interno: tudo).
 * É a base do backup e da restauração por tenant sem tocar nos outros. Leitura de uma tabela de tenant por consulta direta: arquivo revisado no lint.
 */
final class TenantExporter
{
    public const FORMAT = 'bpm-tenant-export/1';

    /** Fora do pacote de ENTREGA ao cliente: segredos e credenciais não saem da plataforma. */
    public const DELIVERY_EXCLUDED = ['secret_entry', 'local_credentials', 'local_identity_token', 'auth_sessions'];

    /** Tabelas com o objeto guardado em disco (colunas disk e object_key). */
    private const BLOB_TABLES = ['attachment', 'branding_asset', 'doc_asset', 'user_photo'];

    public function __construct(private readonly FlowableRestClient $engine) {}

    /** @return array<string, mixed> manifesto */
    public function export(Tenant $tenant, string $dir, bool $includeSecrets = false): array
    {
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Não foi possível criar o diretório de exportação.');
        }
        mkdir($dir.'/data', 0700, true);

        return app(TenantContext::class)->runAs($tenant, function () use ($tenant, $dir, $includeSecrets) {
            $plan = TenantDataPlan::build();
            $tables = [];
            $blobs = ['count' => 0, 'bytes' => 0, 'missing' => []];
            foreach ($plan['order'] as $table) {
                if (! $includeSecrets && in_array($table, self::DELIVERY_EXCLUDED, true)) {
                    continue;
                }
                $file = "data/{$table}.ndjson";
                $handle = fopen("{$dir}/{$file}", 'wb');
                $rows = 0;
                foreach (DB::table($table)->where('tenant_id', $tenant->id)->cursor() as $row) {
                    fwrite($handle, json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                    $rows++;
                    if (in_array($table, self::BLOB_TABLES, true)) {
                        $this->copyBlob($dir, (array) $row, $blobs);
                    }
                }
                fclose($handle);
                $tables[$table] = ['rows' => $rows, 'file' => $file, 'sha256' => hash_file('sha256', "{$dir}/{$file}")];
            }
            $engine = $this->engineSummary();
            file_put_contents("{$dir}/engine.json", json_encode($engine, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            $manifest = [
                'format' => self::FORMAT, 'createdAt' => now('UTC')->toIso8601String(), 'profile' => $includeSecrets ? 'restore' : 'delivery',
                'tenant' => ['id' => $tenant->id, 'slug' => $tenant->slug, 'name' => $tenant->name, 'status' => $tenant->status],
                'order' => array_keys($tables), 'deferred' => $plan['deferred'], 'tables' => $tables, 'blobs' => $blobs,
                'engine' => ['file' => 'engine.json', 'sha256' => hash_file('sha256', "{$dir}/engine.json"), 'deployments' => count($engine['deployments']), 'instances' => $engine['instances']['total']],
                'totalRows' => array_sum(array_column($tables, 'rows')),
            ];
            $manifest['manifestSha256'] = hash('sha256', implode('', array_column($tables, 'sha256')).$manifest['engine']['sha256']);
            file_put_contents("{$dir}/manifest.json", json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            AuditLogger::record('tenant.exported', 'tenant', $tenant->id, ['profile' => $manifest['profile'], 'rows' => $manifest['totalRows'], 'blobs' => $blobs['count']], context: ['object_name' => $tenant->name]);

            return $manifest;
        });
    }

    /** Compacta o diretório em um .zip ao lado dele e devolve [caminho, sha256, bytes]. @return array{path: string, sha256: string, bytes: int} */
    public function zip(string $dir): array
    {
        $path = rtrim($dir, '/').'.zip';
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Não foi possível criar o arquivo .zip.');
        }
        $base = strlen(rtrim($dir, '/')) + 1;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $zip->addFile($file->getPathname(), str_replace('\\', '/', substr($file->getPathname(), $base)));
        }
        $zip->close();

        return ['path' => $path, 'sha256' => (string) hash_file('sha256', $path), 'bytes' => (int) filesize($path)];
    }

    /** @param array<string, mixed> $row @param array{count: int, bytes: int, missing: list<string>} $blobs */
    private function copyBlob(string $dir, array $row, array &$blobs): void
    {
        $disk = (string) ($row['disk'] ?? '');
        $key = (string) ($row['object_key'] ?? '');
        if ($disk === '' || $key === '') {
            return;
        }
        try {
            $stream = Storage::disk($disk)->readStream($key);
            if (! is_resource($stream)) {
                $blobs['missing'][] = "{$disk}:{$key}";

                return;
            }
            $target = "{$dir}/blobs/{$disk}/{$key}";
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0700, true);
            }
            $out = fopen($target, 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);
            $blobs['count']++;
            $blobs['bytes'] += (int) filesize($target);
        } catch (Throwable) {
            $blobs['missing'][] = "{$disk}:{$key}";
        }
    }

    /** @return array{deployments: list<array<string, mixed>>, instances: array{total: int, sample: list<array<string, mixed>>}, note: string} */
    private function engineSummary(): array
    {
        try {
            $client = $this->engine;
            $deployments = $client->listDeployments();
            $instances = $client->historicInstances(0, 200);
        } catch (Throwable $e) {
            return ['deployments' => [], 'instances' => ['total' => 0, 'sample' => []], 'note' => 'Flowable indisponível na exportação: '.$e->getMessage()];
        }

        return ['deployments' => $deployments, 'instances' => $instances,
            'note' => 'Resumo do Flowable por tenantId (deployments e as primeiras instâncias). O histórico completo do engine fica no banco do Flowable; a restauração refaz o deploy das definições (bpm:tenancy flowable-redeploy) e não recria instâncias antigas.'];
    }
}
