<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Evento do histórico de um rascunho (ADR-0024).
 *
 * @property string $id
 * @property string $definition_version_id
 * @property int $seq
 * @property Carbon $at
 * @property string|null $user_id
 * @property string $area
 * @property string $kind
 * @property string|null $target_key
 * @property string|null $target_label
 * @property string $summary
 * @property list<string> $touches
 * @property array<string,mixed>|null $before
 * @property array<string,mixed>|null $after
 * @property string|null $reverts_event_id
 * @property string|null $undone_by_event_id
 * @property array<string,mixed>|null $context
 */
class DefinitionVersionEvent extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const AREA_STAGE = 'stage';

    public const AREA_FORM = 'form';

    public const AREA_DIAGRAM = 'diagram';

    /** Documentação geral do fluxo (N37). */
    public const AREA_DOC = 'doc';

    /** Documentação de um elemento do diagrama (N37). */
    public const AREA_ELEMENTS = 'elems';

    public const AREA_EDIT = 'edit';

    public const AREA_HISTORY = 'history';

    /** Alterações aplicadas pelo agente de BPMN (ADR-0030): um evento só por proposta aplicada. */
    public const AREA_AGENT = 'agent';

    /** Áreas em que há alteração do rascunho, e portanto Desfazer. */
    public const CHANGE_AREAS = [self::AREA_STAGE, self::AREA_FORM, self::AREA_DIAGRAM, self::AREA_DOC, self::AREA_ELEMENTS, self::AREA_AGENT];

    public $timestamps = false;

    protected $table = 'definition_version_event';

    protected $fillable = [
        'definition_version_id', 'seq', 'at', 'user_id', 'area', 'kind', 'target_key', 'target_label', 'summary',
        'touches', 'before', 'after', 'reverts_event_id', 'undone_by_event_id', 'context',
    ];

    protected function casts(): array
    {
        return ['at' => 'datetime', 'touches' => 'array', 'before' => 'array', 'after' => 'array', 'context' => 'array'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** O evento mudou o estado do rascunho (e portanto entra no "voltar a um ponto"). */
    public function changesState(): bool
    {
        return $this->before !== null || $this->after !== null;
    }
}
