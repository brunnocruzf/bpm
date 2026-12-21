<?php

namespace App\Models;

use App\Support\ApiProblem;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Fluxo exibido no catálogo. Contém versões; cada versão contém etapas.
 *
 * @property string $id
 * @property string $key
 * @property string $kind process | documentation (imutável)
 * @property string $name
 * @property string $category
 * @property string|null $description
 * @property string|null $icon identificador Lucide da lista fixa de App\Flow\FlowIcons
 * @property Carbon|null $archived_at
 * @property string|null $archived_by
 * @property string|null $archived_by_name
 * @property string $status
 * @property string|null $instance_prefix nulo em documento
 * @property array<int,string>|null $initiator_groups
 * @property string|null $current_published_version_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property bool $requester_can_cancel
 * @property string|null $calendar_id
 * @property string|null $tour_owner_id exemplo do tour (ADR-0031): fluxo oculto, visível só ao dono
 */
class ProcessCatalog extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'process_catalog';

    /** Fluxo executável (padrão). */
    public const KIND_PROCESS = 'process';

    /** Documento de processo (N37): só desenho e documentação; nunca publica, implanta nem recebe solicitação. */
    public const KIND_DOCUMENTATION = 'documentation';

    protected $attributes = ['kind' => self::KIND_PROCESS];

    protected $fillable = ['key', 'kind', 'name', 'category', 'description', 'icon', 'status', 'instance_prefix', 'initiator_groups', 'current_published_version_id', 'created_by', 'requester_can_cancel', 'calendar_id', 'tour_owner_id'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'initiator_groups' => 'array', 'requester_can_cancel' => 'boolean', 'block_publish_on_failing_scenarios' => 'boolean'];
    }

    /**
     * Só fluxos de verdade: o exemplo do tour (tour_owner_id) fica fora de listas, Áreas, filtros e contadores.
     *
     * @param  Builder<ProcessCatalog>  $query
     */
    public function scopeRegular(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('tour_owner_id'))->where($query->qualifyColumn('kind'), self::KIND_PROCESS);
    }

    /**
     * Tudo o que o catálogo lista como item (fluxos e documentos), sem o exemplo do tour. Só para o que precisa dos
     * dois (áreas e seus contadores): qualquer lista de execução usa `regular()`.
     *
     * @param  Builder<ProcessCatalog>  $query
     */
    public function scopeListed(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('tour_owner_id'));
    }

    /**
     * @param  Builder<ProcessCatalog>  $query
     */
    public function scopeDocuments(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('tour_owner_id'))->where($query->qualifyColumn('kind'), self::KIND_DOCUMENTATION);
    }

    public function isDocumentation(): bool
    {
        return $this->kind === self::KIND_DOCUMENTATION;
    }

    /** O tipo nasce com o item e nunca muda: trocar de tipo misturaria regras de execução e documentação. */
    protected function setKindAttribute(mixed $value): void
    {
        if (! in_array($value, [self::KIND_PROCESS, self::KIND_DOCUMENTATION], true)) {
            throw ApiProblem::validation(['kind' => ['Tipo de fluxo inválido.']]);
        }
        if ($this->exists && $this->getOriginal('kind') !== $value) {
            throw ApiProblem::conflict('O tipo do fluxo não pode ser alterado depois da criação.', 'flow_kind_immutable');
        }
        $this->attributes['kind'] = $value;
    }

    /** Defesa em profundidade (N37): publicar, testar, exportar pacote e abrir solicitação são só de fluxo executável. */
    public function assertExecutable(string $action): void
    {
        if ($this->isDocumentation()) {
            throw ApiProblem::conflict("Documentação de processo não pode {$action}: ela só descreve o fluxo e passa por revisão.", 'flow_is_documentation');
        }
    }

    /** O exemplo do tour é de uma pessoa só: para as demais o fluxo não existe (404). */
    public function assertVisibleTo(User $user): void
    {
        if ($this->tour_owner_id !== null && $this->tour_owner_id !== $user->id) {
            throw ApiProblem::notFound('Fluxo não encontrado.');
        }
    }

    public function isTourExample(): bool
    {
        return $this->tour_owner_id !== null;
    }

    /** @return HasMany<ProcessDefinitionVersion, $this> */
    public function versions(): HasMany
    {
        // a cópia oculta do "Testar rascunho" (status test) nunca aparece como versão do fluxo
        return $this->hasMany(ProcessDefinitionVersion::class, 'catalog_id')->where('status', '!=', ProcessDefinitionVersion::STATUS_TEST)->orderBy('version');
    }

    /** @return BelongsTo<ProcessDefinitionVersion, $this> */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(ProcessDefinitionVersion::class, 'current_published_version_id');
    }

    /** @return BelongsTo<BusinessCalendar, $this> */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(BusinessCalendar::class, 'calendar_id');
    }

    public function assertAcceptsRequests(): void
    {
        if ($this->isDocumentation()) {
            throw ApiProblem::conflict('Documentação de processo não recebe solicitações: ela só descreve o fluxo.', 'flow_is_documentation');
        }
        if ($this->status === 'archived') {
            throw ApiProblem::conflict('Este fluxo está arquivado e não aceita novas solicitações. Peça a um administrador para desarquivá-lo.', 'flow_archived');
        }
    }

    public function latestVersion(): ?ProcessDefinitionVersion
    {
        return $this->versions()->reorder('version', 'desc')->first();
    }

    public function draftVersion(): ?ProcessDefinitionVersion
    {
        return $this->versions()->where('status', ProcessDefinitionVersion::STATUS_DRAFT)->reorder('version', 'desc')->first();
    }
}
