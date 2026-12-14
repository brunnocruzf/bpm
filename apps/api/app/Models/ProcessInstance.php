<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $number
 * @property string $status
 * @property array<string,mixed> $data
 * @property string $catalog_id
 * @property string $definition_version_id
 * @property string|null $engine_process_instance_id
 * @property string $requester_id
 * @property string $requester_name
 * @property string|null $requester_area
 * @property string|null $result
 * @property string|null $end_stage_key
 * @property Carbon $started_at
 * @property Carbon|null $due_at
 * @property Carbon|null $ended_at
 * @property Carbon|null $synced_at
 * @property bool $is_test
 * @property Carbon|null $cancel_requested_at
 * @property string|null $cancelled_by
 * @property string|null $cancel_reason
 * @property Carbon|null $cancelled_at
 */
class ProcessInstance extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const STARTING = 'starting';

    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const ERROR = 'error';

    protected $table = 'process_instance';

    protected $fillable = [
        'catalog_id', 'definition_version_id', 'number', 'sequence_year', 'sequence_value', 'engine_process_instance_id',
        'requester_id', 'requester_name', 'requester_area', 'status', 'result', 'end_stage_key', 'data',
        'started_at', 'due_at', 'ended_at', 'synced_at', 'is_test', 'cancel_requested_at', 'cancelled_by', 'cancel_reason', 'cancelled_at',
    ];

    /**
     * Só solicitações reais: as do "Testar rascunho" (is_test) ficam fora de /tasks, relatórios, monitor, catálogo e busca.
     *
     * @param  Builder<ProcessInstance>  $query
     */
    public function scopeReal(Builder $query): void
    {
        $query->where($query->qualifyColumn('is_test'), false);
    }

    /**
     * Solicitações do exemplo do tour da própria pessoa (ADR-0031): is_test, mas visíveis ao dono em Minhas tarefas e Acompanhar.
     *
     * @param  Builder<ProcessInstance>  $query
     */
    public function scopeOwnTour(Builder $query, User $user): void
    {
        $query->where($query->qualifyColumn('is_test'), true)
            ->whereIn($query->qualifyColumn('catalog_id'), ProcessCatalog::where('tour_owner_id', $user->id)->select('id'));
    }

    /**
     * Reais mais as de exemplo do próprio dono: só para as listas dele (nunca para métricas, relatórios, Desempenho ou busca).
     *
     * @param  Builder<ProcessInstance>  $query
     */
    public function scopeRealOrOwnTour(Builder $query, User $user): void
    {
        $query->where(fn ($q) => $q->real()->orWhere(fn ($t) => $t->ownTour($user)));
    }

    protected function casts(): array
    {
        return [
            'is_test' => 'boolean',
            'data' => 'array',
            'started_at' => 'datetime',
            'due_at' => 'datetime',
            'ended_at' => 'datetime',
            'synced_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ProcessCatalog, $this> */
    public function catalog(): BelongsTo
    {
        return $this->belongsTo(ProcessCatalog::class, 'catalog_id');
    }

    /** @return BelongsTo<ProcessDefinitionVersion, $this> */
    public function definitionVersion(): BelongsTo
    {
        return $this->belongsTo(ProcessDefinitionVersion::class, 'definition_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /** @return HasMany<TaskProjection, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(TaskProjection::class, 'process_instance_id')->orderBy('created_at');
    }

    /** @return HasMany<FormSubmission, $this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(FormSubmission::class, 'process_instance_id')->orderBy('created_at');
    }

    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'process_instance_id');
    }

    /** @return HasMany<SupplierAction, $this> */
    public function supplierActions(): HasMany
    {
        return $this->hasMany(SupplierAction::class, 'process_instance_id')->orderBy('position');
    }
}
