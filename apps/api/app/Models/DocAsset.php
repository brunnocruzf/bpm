<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Imagem (PNG ou JPEG) da Base de conhecimento.
 *
 * @property string $id
 * @property string $disk
 * @property string $object_key
 * @property string $content_type
 * @property int $size
 * @property int $width
 * @property int $height
 * @property string $sha256
 * @property string|null $source
 * @property string $av_status
 * @property Carbon $created_at
 */
class DocAsset extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'doc_asset';

    protected $fillable = ['disk', 'object_key', 'content_type', 'size', 'width', 'height', 'sha256', 'source', 'av_status', 'created_by', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'size' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }
}
