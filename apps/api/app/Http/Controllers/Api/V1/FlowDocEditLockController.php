<?php

namespace App\Http\Controllers\Api\V1;

use App\FlowDoc\FlowDocAccess;
use App\Models\ProcessCatalog;
use App\Models\ProcessDefinitionVersion;

/** A mesma edição exclusiva do editor executável, aplicada ao único rascunho do documento. */
class FlowDocEditLockController extends DraftEditLockController
{
    protected function catalogKind(): string
    {
        return ProcessCatalog::KIND_DOCUMENTATION;
    }

    protected function version(string $key, string $v): ProcessDefinitionVersion
    {
        $catalog = $this->findCatalog($key, $this->catalogKind());
        app(FlowDocAccess::class)->assertCanSeeDraft($this->user(), $catalog);

        return $this->findVersion($catalog, $v);
    }
}
