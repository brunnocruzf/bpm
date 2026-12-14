<?php

namespace App\Http\Controllers\Api\V1;

use App\Packages\Bpmpkg\PackageExporter;
use App\Packages\Bpmpkg\PackageFormat;
use App\Packages\Bpmpkg\PackageImporter;
use App\Packages\Bpmpkg\PackageReader;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/** N06: exportar uma versão como pacote .bpmpkg e importar um pacote como rascunho (conferência antes, nunca publica). */
class PackageController extends ApiController
{
    /** Exportar: quem lê definições. */
    public function export(string $key, string $v, PackageExporter $exporter): Response
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }
        $version = $this->findVersion($this->findCatalog($key), $v);
        $package = $exporter->export($version, $this->user());

        return response($package['bytes'], 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$package['fileName'].'"',
            'X-Package-Hash' => $package['hash'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Conferência: analisa o arquivo sem gravar nada. */
    public function preview(Request $request, PackageReader $reader, PackageImporter $importer): JsonResponse
    {
        $this->assertCanImport();

        return response()->json($importer->preview($reader->read($this->file($request))));
    }

    /** Confirmação: cria um rascunho (fluxo novo ou nova versão de fluxo existente) com as resoluções escolhidas. */
    public function apply(Request $request, PackageReader $reader, PackageImporter $importer): JsonResponse
    {
        $this->assertCanImport();
        $data = $request->validate([
            'resolutions' => ['nullable', 'string', 'max:65536'],
            'target' => ['required', 'string', 'max:2048'],
            'expectedHash' => ['nullable', 'string', 'size:64'],
            'sessionId' => ['nullable', 'string', 'regex:/^[A-Za-z0-9\-_:.]{8,64}$/'],
        ]);
        $resolutions = $this->json($data['resolutions'] ?? '{}', 'resolutions');
        $target = $this->json($data['target'], 'target');
        $pkg = $reader->read($this->file($request));
        if (isset($data['expectedHash']) && ! hash_equals($data['expectedHash'], (string) $pkg['manifest']['hash'])) {
            throw ApiProblem::conflict('O arquivo enviado não é o mesmo que foi conferido. Envie o pacote de novo para conferir.', 'package_changed');
        }

        return response()->json($importer->apply($pkg, $resolutions, $target, $this->user(), $data['sessionId'] ?? null), 201);
    }

    private function assertCanImport(): void
    {
        if (! $this->user()->hasRole('designer', 'admin')) {
            throw PackageFormat::importForbidden();
        }
    }

    private function file(Request $request): UploadedFile
    {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw PackageFormat::notAPackage();
        }

        return $file;
    }

    /** @return array<string,mixed> */
    private function json(string $raw, string $field): array
    {
        $value = json_decode($raw, true);
        if (! is_array($value)) {
            throw ApiProblem::validation([$field => ['Informe um objeto JSON válido.']]);
        }

        return $value;
    }
}
