<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** @property array<string, string> $filters */
class UserView extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'user_view';

    protected $fillable = ['user_id', 'screen', 'name', 'filters', 'is_default'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'is_default' => 'boolean'];
    }
}
