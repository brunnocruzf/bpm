<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Atalho da home da Base de conhecimento: "quem sou" levando a uma página.
 *
 * @property string $id
 * @property int $position
 * @property string $label
 * @property string $page_id
 */
class DocShortcut extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'doc_shortcut';

    protected $fillable = ['position', 'label', 'page_id'];

    /** @return BelongsTo<DocPage, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(DocPage::class, 'page_id');
    }
}
