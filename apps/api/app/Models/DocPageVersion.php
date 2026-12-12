<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Versão publicada (imutável) de uma página.
 *
 * @property string $id
 * @property string $page_id
 * @property int $version
 * @property string $title
 * @property string $body
 * @property string|null $note
 * @property bool $imported
 * @property string|null $author_id
 * @property string|null $author_name
 * @property Carbon $created_at
 */
class DocPageVersion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'doc_page_version';

    protected $fillable = ['page_id', 'version', 'title', 'body', 'note', 'imported', 'author_id', 'author_name', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'imported' => 'boolean', 'version' => 'integer'];
    }
}
