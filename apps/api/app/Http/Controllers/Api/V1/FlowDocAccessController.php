<?php

namespace App\Http\Controllers\Api\V1;

use App\Flow\DraftEditLocks;
use App\FlowDoc\FlowDocAccessService;
use App\FlowDoc\FlowDocService;
use App\Models\ProcessCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Controle de acesso (Opção B — D4) dos fluxos de documentação (N37, Back-end 2). */
class FlowDocAccessController extends ApiController
{
    public function __construct(
        private readonly FlowDocAccessService $access,
        private readonly FlowDocService $docs,
        private readonly DraftEditLocks $locks,
    ) {}

    public function show(string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);

        return response()->json(['access' => $this->access->show($catalog, $this->user())]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $catalog = $this->findCatalog($key, ProcessCatalog::KIND_DOCUMENTATION);
        $payload = [];
        foreach (['ownerId', 'editors', 'reviewers', 'readers'] as $field) {
            if ($request->exists($field)) {
                $payload[$field] = $request->input($field);
            }
        }
        $user = $this->user();
        $access = $this->access->update($catalog, $payload, $user);
        $fresh = $catalog->fresh();
        $editing = $this->locks->draftEditors([$fresh->id], $user)[$fresh->id] ?? null;
        $pinned = DB::table('user_pinned_flows')->where('user_id', $user->id)->where('catalog_id', $fresh->id)->exists();

        return response()->json([
            'access' => $access,
            'flow' => $this->docs->item($fresh, $user, editing: $editing, pinned: $pinned),
        ]);
    }
}
