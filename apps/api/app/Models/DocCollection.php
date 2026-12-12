<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Documentação da Base de conhecimento (coleção de páginas), ex.: integracoes, regras-de-decisao.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $description
 * @property string $icon
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DocCollection extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'doc_collection';

    protected $fillable = ['slug', 'name', 'description', 'icon', 'position'];

    /** @return HasMany<DocPage, $this> */
    public function pages(): HasMany
    {
        return $this->hasMany(DocPage::class, 'collection_id');
    }
}
