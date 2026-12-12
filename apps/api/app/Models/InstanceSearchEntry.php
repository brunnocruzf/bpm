<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * M11: onde a busca global acha uma solicitação (protocolo, solicitante ou campo pesquisável).
 *
 * @property string $id
 * @property string $process_instance_id
 * @property string $kind
 * @property string $field_key
 * @property string|null $label
 * @property string $value
 * @property string $normalized
 * @property string|null $stage_key etapa restrita (ADR-0029) em que o campo foi preenchido; nula nas demais
 */
class InstanceSearchEntry extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'instance_search';

    protected $fillable = ['process_instance_id', 'kind', 'field_key', 'label', 'value', 'normalized', 'stage_key'];
}
