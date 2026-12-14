<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** @property Carbon $date @property string $kind @property string $name */
class BusinessCalendarHoliday extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'business_calendar_holiday';

    protected $fillable = ['business_calendar_id', 'date', 'kind', 'name'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    /** @return BelongsTo<BusinessCalendar, $this> */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(BusinessCalendar::class, 'business_calendar_id');
    }
}
