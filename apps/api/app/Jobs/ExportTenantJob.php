<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Models\TenantExport;
use App\Support\Masker;
use App\Tenancy\TenantExporter;
use App\Tenancy\TenantImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\File;
use Throwable;

/** Gera o pacote de exportação de um tenant (ADR-0050): exporta, verifica o manifesto, compacta e remove o diretório de trabalho. */
class ExportTenantJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public string $exportId) {}

    public function handle(TenantExporter $exporter, TenantImporter $importer): void
    {
        $export = TenantExport::query()->findOrFail($this->exportId);
        $export->forceFill(['status' => 'running', 'started_at' => now()])->save();
        $dir = storage_path('app/private/tenant-exports/'.$export->id);
        try {
            $tenant = Tenant::query()->findOrFail($export->tenant_id);
            $manifest = $exporter->export($tenant, $dir, $export->profile === 'restore');
            $importer->verify($dir, $manifest);
            $zip = $exporter->zip($dir);
            $export->forceFill(['status' => 'completed', 'path' => $zip['path'], 'sha256' => $zip['sha256'], 'bytes' => $zip['bytes'], 'total_rows' => $manifest['totalRows'], 'blobs' => $manifest['blobs']['count'],
                'verified_at' => now(), 'finished_at' => now(), 'error' => null])->save();
        } catch (Throwable $e) {
            $export->forceFill(['status' => 'failed', 'finished_at' => now(), 'error' => mb_substr(Masker::error($e), 0, 1000)])->save();
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
