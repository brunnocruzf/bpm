<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstanceComment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public $timestamps = false;

    protected $table = 'instance_comment';

    protected $fillable = [
        'process_instance_id', 'author_id', 'author_name', 'body', 'mentioned_user_ids', 'attachment_ids',
        'created_at', 'hidden_at', 'hidden_by', 'hidden_by_name', 'hidden_reason',
    ];

    protected function casts(): array
    {
        return [
            'mentioned_user_ids' => 'array',
            'attachment_ids' => 'array',
            'created_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ProcessInstance, $this> */
    public function instance(): BelongsTo
    {
        return $this->belongsTo(ProcessInstance::class, 'process_instance_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
