<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Documentação do fluxo de um documento de processo (N37): objetivo, escopo, sistemas, riscos, glossário
 * e regras de acesso Opção B (dono, editores, revisores e grupos de leitura).
 *
 * @property string $id
 * @property string $catalog_id
 * @property string|null $owner_id
 * @property list<string> $editors
 * @property list<array{type:string,id:string}> $reviewers
 * @property bool $readers_restricted
 * @property list<string> $reader_groups
 * @property array<string,mixed> $data
 * @property string|null $code
 * @property string|null $tags_text
 */
class FlowDocProfile extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'flow_doc_profile';

    protected $fillable = [
        'catalog_id',
        'owner_id',
        'editors',
        'reviewers',
        'readers_restricted',
        'reader_groups',
        'data',
        'code',
        'tags_text',
    ];

    protected $attributes = [
        'editors' => '[]',
        'reviewers' => '[]',
        'readers_restricted' => false,
        'reader_groups' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'editors' => 'array',
            'reviewers' => 'array',
            'readers_restricted' => 'boolean',
            'reader_groups' => 'array',
            'data' => 'array',
        ];
    }

    /** @return BelongsTo<ProcessCatalog, $this> */
    public function catalog(): BelongsTo
    {
        return $this->belongsTo(ProcessCatalog::class, 'catalog_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }
}
