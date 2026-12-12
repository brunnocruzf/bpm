<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * M16: agendamento de relatório operacional.
 *
 * @property string $id
 * @property string $name
 * @property string $report_type
 * @property string $format
 * @property string|null $flow_key
 * @property string $period
 * @property string $frequency
 * @property int|null $weekday
 * @property int|null $month_day
 * @property string $time
 * @property list<string> $recipient_ids
 * @property string $status
 * @property Carbon|null $next_run_at
 * @property Carbon|null $last_run_at
 * @property string $created_by
 * @property string $created_by_name
 */
class ReportSchedule extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const PERIODS = [
        'previous_week' => 'semana anterior',
        'previous_month' => 'mês anterior',
        'last_7_days' => 'últimos 7 dias',
        'last_30_days' => 'últimos 30 dias',
    ];

    protected $table = 'report_schedule';

    protected $fillable = ['name', 'report_type', 'format', 'flow_key', 'period', 'frequency', 'weekday', 'month_day', 'time', 'recipient_ids', 'status', 'next_run_at', 'last_run_at', 'created_by', 'created_by_name'];

    protected function casts(): array
    {
        return ['recipient_ids' => 'array', 'next_run_at' => 'datetime', 'last_run_at' => 'datetime', 'weekday' => 'integer', 'month_day' => 'integer'];
    }

    /** @return HasMany<ReportScheduleRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(ReportScheduleRun::class);
    }
}
