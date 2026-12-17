<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DraftEditWatch extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'draft_edit_watch';

    protected $fillable = ['definition_version_id', 'user_id'];
}
