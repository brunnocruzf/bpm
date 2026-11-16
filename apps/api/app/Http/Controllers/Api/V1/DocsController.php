<?php

namespace App\Http\Controllers\Api\V1;

use App\Docs\DocAssetService;
use App\Docs\DocsService;
use App\Http\Controllers\Controller;
use App\Models\DocAsset;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Base de conhecimento: leitura PÚBLICA (sem login). Nenhuma rota daqui devolve rascunho, histórico ou dados de pessoas
 * além do nome de quem editou por último. Respostas com ETag; páginas revalidam sempre, home e busca guardam 30 s.
 */
class DocsController extends Controller
{
    public function __construct(private readonly DocsService $docs) {}

    public function home(Request $request): JsonResponse|Response
    {
        return $this->cached($request, $this->docs->home(), 'public, max-age=30');
    }

    public function search(Request $request): JsonResponse|Response
    {
        $collection = $request->query('collection');

        return $this->cached($request, $this->docs->search((string) $request->query('q', ''), is_string($collection) ? $collection : null), 'public, max-age=30');
    }

    public function collection(Request $request, string $collection): JsonResponse|Response
    {
        return $this->cached($request, $this->docs->collectionView($collection), 'public, max-age=0, must-revalidate');
    }

    public function page(Request $request, string $collection, string $slug): JsonResponse|Response
    {
        return $this->cached($request, $this->docs->pageView($collection, $slug), 'public, max-age=0, must-revalidate');
    }

    public function asset(string $id): Response
    {
        $asset = DocAsset::find($id) ?? throw new ApiProblem(404, 'Não encontrado', 'Imagem não encontrada.', 'docs_not_found');
        if ($asset->av_status === 'infected' || (config('bpm.attachments.scan_policy', 'optional') !== 'optional' && $asset->av_status !== 'clean')) {
            throw new ApiProblem(404, 'Não encontrado', 'Imagem não encontrada.', 'docs_not_found');
        }
        $bytes = app(DocAssetService::class)->contents($asset) ?? throw new ApiProblem(404, 'Não encontrado', 'Imagem não encontrada.', 'docs_not_found');

        return response($bytes, 200, [
            'Content-Type' => $asset->content_type,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
            'Content-Disposition' => 'inline',
        ]);
    }

    /** @param  array<string,mixed>  $payload */
    private function cached(Request $request, array $payload, string $cacheControl): JsonResponse|Response
    {
        $etag = '"'.md5((string) json_encode($payload)).'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => $cacheControl];
        if (in_array($etag, array_map('trim', explode(',', (string) $request->header('If-None-Match'))), true)) {
            return response('', 304, $headers);
        }

        return response()->json($payload, 200, $headers);
    }
}
