<?php

namespace App\Models;

use App\Support\ApiProblem;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Retrato imutável de uma revisão de documento de processo (N37, Back-end 2).
 * Depois de criada, só `status` e `superseded_by` podem mudar; o conteúdo e o hash nunca são alterados.
 *
 * @property string $id
 * @property string $catalog_id
 * @property int $number
 * @property string $status pending | current | returned | withdrawn | superseded
 * @property string $title
 * @property string $area
 * @property string|null $author_id
 * @property string $author_name
 * @property string $reviewer_type user | group
 * @property string $reviewer_id
 * @property string $reviewer_name
 * @property string $xml
 * @property array<string,mixed> $profile
 * @property array<string,array<string,mixed>> $elements
 * @property string $hash
 * @property int|null $superseded_by
 * @property Carbon $requested_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read FlowDocReview|null $review
 */
class FlowDocRevision extends Model
{
    use BelongsToTenant, HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_CURRENT = 'current';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_SUPERSEDED = 'superseded';

    public const APPROVED_STATUSES = [self::STATUS_CURRENT, self::STATUS_SUPERSEDED];

    private const IMMUTABLE = [
        'catalog_id',
        'number',
        'title',
        'area',
        'author_id',
        'author_name',
        'reviewer_type',
        'reviewer_id',
        'reviewer_name',
        'xml',
        'profile',
        'elements',
        'hash',
        'requested_at',
    ];

    protected $table = 'flow_doc_revision';

    protected $fillable = [
        'catalog_id',
        'number',
        'status',
        'title',
        'area',
        'author_id',
        'author_name',
        'reviewer_type',
        'reviewer_id',
        'reviewer_name',
        'xml',
        'profile',
        'elements',
        'hash',
        'superseded_by',
        'requested_at',
    ];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'profile' => 'array',
            'elements' => 'array',
            'superseded_by' => 'integer',
            'requested_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $revision) {
            foreach (self::IMMUTABLE as $column) {
                if ($revision->isDirty($column)) {
                    throw ApiProblem::conflict('Revisões de documento são imutáveis depois de fechadas.', 'revision_immutable');
                }
            }
        });
    }

    /** @return BelongsTo<ProcessCatalog, $this> */
    public function catalog(): BelongsTo
    {
        return $this->belongsTo(ProcessCatalog::class, 'catalog_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return HasOne<FlowDocReview, $this> */
    public function review(): HasOne
    {
        return $this->hasOne(FlowDocReview::class, 'revision_id');
    }

    public function isApproved(): bool
    {
        return in_array($this->status, self::APPROVED_STATUSES, true);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
