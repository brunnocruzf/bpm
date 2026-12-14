<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Página da Base de conhecimento: o texto atual em Markdown e o número da versão publicada.
 *
 * @property string $id
 * @property string $collection_id
 * @property string $slug
 * @property string|null $previous_slug
 * @property string $title
 * @property string $group_name
 * @property int $position
 * @property string $body
 * @property int $version
 * @property string|null $source_hash
 * @property string|null $edited_by
 * @property string|null $edited_by_name
 * @property Carbon|null $edited_at
 */
class DocPage extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'doc_page';

    protected $fillable = ['collection_id', 'slug', 'previous_slug', 'title', 'group_name', 'position', 'body', 'version', 'source_hash', 'edited_by', 'edited_by_name', 'edited_at'];

    protected function casts(): array
    {
        return ['edited_at' => 'datetime', 'version' => 'integer', 'position' => 'integer'];
    }

    /** @return BelongsTo<DocCollection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(DocCollection::class, 'collection_id');
    }

    /** @return HasMany<DocPageVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(DocPageVersion::class, 'page_id')->orderByDesc('version');
    }
}
