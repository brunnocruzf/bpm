<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * M16: um envio de um agendamento.
 *
 * @property string $id
 * @property string $report_schedule_id
 * @property Carbon $scheduled_for
 * @property Carbon $period_from
 * @property Carbon $period_to
 * @property list<array<string,mixed>> $recipients
 * @property Carbon|null $finished_at
 */
class ReportScheduleRun extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'report_schedule_run';

    protected $fillable = ['report_schedule_id', 'scheduled_for', 'period_from', 'period_to', 'recipients', 'finished_at'];

    protected function casts(): array
    {
        return ['scheduled_for' => 'datetime', 'period_from' => 'date', 'period_to' => 'date', 'recipients' => 'array', 'finished_at' => 'datetime'];
    }

    /** @return BelongsTo<ReportSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ReportSchedule::class, 'report_schedule_id');
    }
}
