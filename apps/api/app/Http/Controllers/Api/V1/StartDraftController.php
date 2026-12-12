<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\FlowGraph;
use App\Models\Attachment;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;
use App\Models\StartDraft;
use App\Runtime\Access;
use App\Support\ApiProblem;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StartDraftController extends ApiController
{
    public function show(string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key);
        $this->assertCanStart($catalog);
        $version = $catalog->publishedVersion ?? throw ApiProblem::conflict('Este fluxo ainda não possui versão publicada.', 'not_published');
        $draft = StartDraft::where('user_id', $this->user()->id)->where('catalog_id', $catalog->id)->first();
        if ($draft && $draft->expires_at->isPast()) {
            $draft->delete();
            $draft = null;
        }
        $fields = $this->fieldKeys($version);
        $data = $draft ? array_intersect_key($draft->data, array_flip($fields)) : [];

        return response()->json(['draft' => $draft ? [
            'flowKey' => $catalog->key,
            'version' => (int) $draft->definitionVersion->version,
            'currentVersion' => (int) $version->version,
            'versionChanged' => $draft->definition_version_id !== $version->id,
            'droppedFields' => array_values(array_diff(array_keys($draft->data), $fields)),
            'data' => (object) $data,
            'savedAt' => $draft->saved_at->toIso8601String(),
            'expiresAt' => $draft->expires_at->toIso8601String(),
        ] : null]);
    }

    public function save(Request $request, string $key): JsonResponse
    {
        $validated = $request->validate(['data' => ['required', 'array']]);
        $catalog = $this->findCatalog($key);
        $this->assertCanStart($catalog);
        $version = $catalog->publishedVersion ?? throw ApiProblem::conflict('Este fluxo ainda não possui versão publicada.', 'not_published');
        $fields = $this->fieldKeys($version);
        $data = array_intersect_key($validated['data'], array_flip($fields));
        $draft = DB::transaction(function () use ($catalog, $version, $data, $request) {
            $locked = ProcessCatalog::whereKey($catalog->id)->lockForUpdate()->firstOrFail();
            $this->assertCanStart($locked);
            $draft = StartDraft::query()->where('user_id', $this->user()->id)->where('catalog_id', $catalog->id)->lockForUpdate()->first();
            if (! $draft) {
                $draft = new StartDraft(['user_id' => $this->user()->id, 'catalog_id' => $catalog->id]);
            }
            $draft->definition_version_id = $version->id;
            $draft->data = $data;
            $draft->saved_at = now();
            $draft->expires_at = now()->addDays(30);
            $draft->save();

            $ids = $this->attachmentIds($data);
            Attachment::where('uploader_id', $this->user()->id)->whereNull('process_instance_id')->where(function ($q) use ($draft) {
                $q->whereNull('start_draft_id')->orWhere('start_draft_id', $draft->id);
            })->whereNotIn('id', $ids ?: ['00000000-0000-0000-0000-000000000000'])->update(['start_draft_id' => $draft->id]);
            Attachment::where('start_draft_id', $draft->id)->whereNotIn('id', $ids ?: ['00000000-0000-0000-0000-000000000000'])->update(['start_draft_id' => null]);
            AuditLogger::record('start_draft.saved', 'start_draft', $draft->id, ['automatic' => $request->boolean('auto')], context: ['flow_key' => $catalog->key, 'object_name' => $catalog->name]);

            return $draft;
        });

        return response()->json(['draft' => [
            'flowKey' => $catalog->key, 'version' => (int) $version->version, 'currentVersion' => (int) $version->version,
            'versionChanged' => false, 'droppedFields' => [], 'data' => (object) $data,
            'savedAt' => $draft->saved_at->toIso8601String(), 'expiresAt' => $draft->expires_at->toIso8601String(),
        ]]);
    }

    public function destroy(string $key): Response
    {
        $catalog = $this->findCatalog($key);
        $this->assertCanStart($catalog);
        StartDraft::where('user_id', $this->user()->id)->where('catalog_id', $catalog->id)->delete();

        return response()->noContent();
    }

    private function assertCanStart(ProcessCatalog $catalog): void
    {
        $catalog->assertAcceptsRequests();
        if (! Access::canStart($this->user(), $catalog)) {
            throw ApiProblem::forbidden('Você não pode iniciar este fluxo.');
        }
    }

    /** @return list<string> */
    private function fieldKeys(ProcessDefinitionVersion $version): array
    {
        $form = FlowGraph::load($version)->openingStage()?->form;
        $keys = [];
        $walk = function (mixed $node) use (&$walk, &$keys): void {
            if (! is_array($node)) {
                return;
            }
            if (isset($node['key']) && is_string($node['key'])) {
                $keys[] = $node['key'];
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        if ($form) {
            $walk($form->schema['components'] ?? []);
        }

        return array_values(array_unique($keys));
    }

    /** @param array<string,mixed> $data @return list<string> */
    private function attachmentIds(array $data): array
    {
        $ids = [];
        array_walk_recursive($data, function ($value, $key) use (&$ids) {
            if ($key === 'attachmentId' && is_string($value) && Str::isUuid($value)) {
                $ids[] = $value;
            }
        });

        return array_values(array_unique($ids));
    }
}
