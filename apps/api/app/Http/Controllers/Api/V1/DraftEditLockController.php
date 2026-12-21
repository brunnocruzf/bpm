<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\DraftEditLocks;
use App\Identity\UserPhotoService;
use App\Models\DefinitionVersionEvent;
use App\Models\DraftEditLock;
use App\Models\ProcessDefinitionVersion;
use App\Models\User;
use App\Models\UserPhoto;
use App\Support\ApiProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Edição exclusiva do rascunho: tomar, renovar, liberar e consultar (ADR-0024). */
class DraftEditLockController extends ApiController
{
    public function __construct(protected readonly DraftEditLocks $locks) {}

    protected function version(string $key, string $v): ProcessDefinitionVersion
    {
        if (! $this->canReadDefinitions()) {
            throw ApiProblem::forbidden();
        }

        return $this->findVersion($this->findCatalog($key, $this->catalogKind()), $v);
    }

    public static function sessionHeader(Request $request): ?string
    {
        $id = trim((string) $request->header('X-Edit-Session', ''));

        return preg_match('/^[A-Za-z0-9\-_:.]{8,64}$/', $id) ? $id : null;
    }

    /** GET .../edit-lock — só lê (o front consulta a cada 20 s no modo somente leitura). */
    public function show(Request $request, string $key, string $v): JsonResponse
    {
        $version = $this->version($key, $v);

        return response()->json(['edit' => $this->locks->state($version, $this->user(), self::sessionHeader($request))]);
    }

    /** POST .../edit-lock — toma a edição; `takeover` assume de outra aba ou pessoa. */
    public function acquire(Request $request, string $key, string $v): JsonResponse
    {
        $version = $this->version($key, $v);
        $data = $request->validate([
            'sessionId' => ['required', 'string', 'regex:/^[A-Za-z0-9\-_:.]{8,64}$/'],
            'takeover' => ['nullable', 'boolean'],
            'resumeSessionId' => ['nullable', 'string', 'regex:/^[A-Za-z0-9\-_:.]{8,64}$/'],
        ]);
        $this->locks->acquire($version, $this->user(), $data['sessionId'], (bool) ($data['takeover'] ?? false), $data['resumeSessionId'] ?? null);

        return response()->json(['edit' => $this->locks->state($version, $this->user(), $data['sessionId'])]);
    }

    /** POST .../edit-lock/renew — atividade da aba; chamada no máximo uma vez por minuto pelo front. */
    public function renew(Request $request, string $key, string $v): JsonResponse
    {
        $version = $this->version($key, $v);
        $data = $request->validate(['sessionId' => ['required', 'string', 'regex:/^[A-Za-z0-9\-_:.]{8,64}$/']]);
        $this->locks->renew($version, $this->user(), $data['sessionId']);

        return response()->json(['edit' => $this->locks->state($version, $this->user(), $data['sessionId'])]);
    }

    /** DELETE .../edit-lock — "Liberar edição": o dono libera de qualquer aba; de outra pessoa, ignora. */
    public function destroy(Request $request, string $key, string $v): Response
    {
        $this->locks->release($this->version($key, $v), $this->user(), self::sessionHeader($request), byOwner: true);

        return response()->noContent();
    }

    public function watch(Request $request, string $key, string $v): Response
    {
        $version = $this->version($key, $v);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $data['enabled'] ? $this->locks->watch($version, $this->user()) : $this->locks->unwatch($version, $this->user());

        return response()->noContent();
    }

    /** POST .../edit-lock/release — o mesmo, com o sessionId no corpo (navigator.sendBeacon ao fechar a aba). */
    public function release(Request $request, string $key, string $v): Response
    {
        $version = $this->version($key, $v);
        $data = $request->validate(['sessionId' => ['required', 'string', 'regex:/^[A-Za-z0-9\-_:.]{8,64}$/'], 'deferred' => ['nullable', 'boolean']]);
        $this->locks->release($version, $this->user(), $data['sessionId'], (bool) ($data['deferred'] ?? false));

        return response()->noContent();
    }

    /**
     * GET .../people/{userId}/photo — foto de quem aparece neste rascunho (quem está com a edição ou autor de um evento
     * do histórico), para quem lê definições. Fora disso, 404: não vira consulta livre de fotos.
     */
    public function photo(Request $request, string $key, string $v, string $userId, UserPhotoService $photos): Response
    {
        $version = $this->version($key, $v);
        $appears = DraftEditLock::whereKey($version->id)->where('user_id', $userId)->exists()
            || DefinitionVersionEvent::where('definition_version_id', $version->id)->where('user_id', $userId)->exists();
        $user = $appears ? User::find($userId) : null;
        $photo = $user ? UserPhoto::where('user_id', $user->id)->first() : null;
        if (! $photo || $user->is_active === false || ! $photos->enabled() || ! ($file = $photos->contents($photo))) {
            throw ApiProblem::notFound('Foto não encontrada.');
        }
        $etag = '"'.$photo->version().'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'", 'Content-Disposition' => 'inline'];
        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response($file['bytes'], 200, [...$headers, 'Content-Type' => $file['contentType']]);
    }
}
