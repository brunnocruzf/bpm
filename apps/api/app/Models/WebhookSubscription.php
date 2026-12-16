<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use App\Tenancy\BelongsToTenant;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $url
 * @property string $secret_ref
 * @property list<string> $events
 * @property list<string> $flow_ids
 * @property bool $enabled
 */
class WebhookSubscription extends Model
{
    use HasUuids;
    use BelongsToTenant;

    public const EVENTS = ['instance.started', 'stage.completed', 'instance.completed', 'instance.cancelled', 'task.overdue'];

    protected $table = 'webhook_subscription';

    protected $guarded = ['id'];

    protected $hidden = ['secret_ref'];

    protected function casts(): array
    {
        return ['events' => 'array', 'flow_ids' => 'array', 'enabled' => 'boolean'];
    }
}
