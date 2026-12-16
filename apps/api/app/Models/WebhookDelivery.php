<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use App\Tenancy\BelongsToTenant;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $subscription_id
 * @property string $catalog_id
 * @property string $event
 * @property string $destination
 * @property string $body
 * @property string $status
 * @property int $attempts
 * @property int|null $http_status
 * @property string|null $lease
 * @property Carbon $available_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WebhookDelivery extends Model
{
    use HasUuids;
    use BelongsToTenant;

    protected $table = 'webhook_delivery';

    protected $guarded = ['id'];

    protected $hidden = ['body', 'lease', 'destination'];

    protected function casts(): array
    {
        return ['available_at' => 'datetime'];
    }
}
