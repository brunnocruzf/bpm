<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Rascunho de uma página para uma pessoa (nunca é lido por outra).
 *
 * @property string $id
 * @property string $page_id
 * @property string $user_id
 * @property int $base_version
 * @property string $title
 * @property string $body
 * @property Carbon|null $updated_at
 */
class DocPageDraft extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'doc_page_draft';

    protected $fillable = ['page_id', 'user_id', 'base_version', 'title', 'body'];
}
