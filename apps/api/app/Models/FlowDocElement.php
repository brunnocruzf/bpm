<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Documentação de um elemento do diagrama (por `element_id`). Com `orphaned_at`, o elemento saiu do desenho.
 *
 * @property string $id
 * @property string $catalog_id
 * @property string $element_id
 * @property array<string,mixed> $data
 * @property array<string,mixed> $meta name, type, kind, lane do último desenho em que o elemento existiu
 * @property Carbon|null $orphaned_at
 */
class FlowDocElement extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'flow_doc_element';

    protected $fillable = ['catalog_id', 'element_id', 'data', 'meta', 'orphaned_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'meta' => 'array', 'orphaned_at' => 'datetime'];
    }
}
