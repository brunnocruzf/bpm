<?php

namespace App\Http\Controllers\Api\V1;

use App\Authorization\Permissions;
use App\Docs\DocAssetService;
use App\Docs\DocsService;
use App\Http\Controllers\Controller;
use App\Models\DocCollection;
use App\Models\User;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/**
 * Base de conhecimento: escrita. Toda rota confere a permissão docs.manage (só Bpm.Admin; Bpm.ProcessAdmin recebe 403).
 */
class DocsAdminController extends Controller
{
    public const ABILITY = 'docs.manage';

    public function __construct(private readonly DocsService $docs, private readonly DocAssetService $assets) {}

    private function admin(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User || ! Permissions::allows($user, self::ABILITY)) {
            throw ApiProblem::forbidden('Só quem tem o papel Admin edita a Base de conhecimento.', 'docs_forbidden');
        }

        return $user;
    }

    // documentações

    public function createCollection(Request $request): JsonResponse
    {
        $c = $this->docs->createCollection($request->all(), $this->admin($request));

        return response()->json($this->collectionData($c), 201);
    }

    public function updateCollection(Request $request, string $collection): JsonResponse
    {
        [$c, $warnings] = $this->docs->updateCollection($collection, $request->all(), $this->admin($request));

        return response()->json($this->collectionData($c) + ['warnings' => $warnings]);
    }

    public function deleteCollection(Request $request, string $collection): Response
    {
        $this->docs->deleteCollection($collection, $this->admin($request));

        return response()->noContent();
    }

    // páginas

    public function createPage(Request $request, string $collection): JsonResponse
    {
        $page = $this->docs->createPage($collection, $request->all(), $this->admin($request));

        return response()->json($this->docs->pageData($page), 201);
    }

    public function movePage(Request $request, string $collection, string $slug): JsonResponse
    {
        [$page, $warnings] = $this->docs->movePage($collection, $slug, $request->all(), $this->admin($request));

        return response()->json($this->docs->pageData($page->fresh() ?? $page) + ['warnings' => $warnings]);
    }

    public function deletePage(Request $request, string $collection, string $slug): JsonResponse
    {
        return response()->json(['warnings' => $this->docs->deletePage($collection, $slug, $this->admin($request))]);
    }

    // rascunho e publicação

    public function draft(Request $request, string $collection, string $slug): JsonResponse
    {
        return response()->json($this->docs->draft($collection, $slug, $this->admin($request)));
    }

    public function saveDraft(Request $request, string $collection, string $slug): JsonResponse
    {
        return response()->json(['updatedAt' => $this->docs->saveDraft($collection, $slug, $request->all(), $this->admin($request))]);
    }

    public function discardDraft(Request $request, string $collection, string $slug): Response
    {
        $this->docs->discardDraft($collection, $slug, $this->admin($request));

        return response()->noContent();
    }

    public function publish(Request $request, string $collection, string $slug): JsonResponse
    {
        [$page, $warnings] = $this->docs->publish($collection, $slug, $request->all(), $this->admin($request));

        return response()->json($this->docs->pageData($page->fresh() ?? $page) + ['warnings' => $warnings]);
    }

    public function versions(Request $request, string $collection, string $slug): JsonResponse
    {
        $this->admin($request);
        $before = $request->query('before');

        return response()->json($this->docs->versions($collection, $slug, (int) $request->query('limit', 50), is_numeric($before) ? (int) $before : null));
    }

    public function version(Request $request, string $collection, string $slug, int $n): JsonResponse
    {
        $this->admin($request);

        return response()->json($this->docs->version($collection, $slug, $n));
    }

    public function restore(Request $request, string $collection, string $slug, int $n): JsonResponse
    {
        [$page, $warnings] = $this->docs->restore($collection, $slug, $n, $request->all(), $this->admin($request));

        return response()->json($this->docs->pageData($page->fresh() ?? $page) + ['warnings' => $warnings]);
    }

    // imagens e atalhos

    public function uploadAsset(Request $request): JsonResponse
    {
        $user = $this->admin($request);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ApiProblem::validation(['file' => ['Envie uma imagem PNG ou JPEG.']]);
        }
        $asset = $this->assets->upload($file, $user);

        return response()->json(['id' => $asset->id, 'url' => '/api/v1/docs/assets/'.$asset->id, 'width' => $asset->width, 'height' => $asset->height, 'size' => $asset->size], 201);
    }

    public function saveShortcuts(Request $request): JsonResponse
    {
        return response()->json(['items' => $this->docs->saveShortcuts($request->all(), $this->admin($request))]);
    }

    /** @return array<string,mixed> */
    private function collectionData(DocCollection $c): array
    {
        return ['slug' => $c->slug, 'name' => $c->name, 'description' => $c->description, 'icon' => $c->icon, 'position' => $c->position];
    }
}
