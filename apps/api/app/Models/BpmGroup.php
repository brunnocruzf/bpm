<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Grupo/raia interno. Arquivado (archived_at) só sai dos seletores: use selectable() onde alguém ESCOLHE um
 * grupo; nunca filtre arquivados em membros, atribuição, login, sincronização ou histórico.
 *
 * @property string $id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property string|null $entra_group_id
 * @property string|null $email
 * @property Carbon|null $archived_at
 * @property string|null $archived_by
 * @property string|null $archived_by_name
 * @property string|null $archived_name nome do grupo na hora do arquivamento (estável; renomear depois não muda os registros)
 */
class BpmGroup extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'bpm_groups';

    protected $fillable = ['key', 'name', 'description', 'entra_group_id', 'email', 'archived_at', 'archived_by', 'archived_name'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    /**
     * Grupos que podem ser escolhidos de novo (seletores e validação de nova escolha).
     *
     * @param  Builder<BpmGroup>  $query
     */
    public function scopeSelectable(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** Chaves arquivadas entre as informadas. @param list<string> $keys @return list<string> */
    public static function archivedAmong(array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys, fn ($k) => is_string($k) && $k !== '')));

        return $keys === [] ? [] : self::whereIn('key', $keys)->whereNotNull('archived_at')->pluck('key')->all();
    }
}
