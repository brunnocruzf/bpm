<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/** @property array<int,int> $weekdays @property array<int,array{start:string,end:string}> $windows @property-read Collection<int,BusinessCalendarHoliday> $holidays */
class BusinessCalendar extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'business_calendar';

    protected $fillable = ['name', 'timezone', 'weekdays', 'windows', 'is_default', 'created_by'];

    protected function casts(): array
    {
        return ['weekdays' => 'array', 'windows' => 'array', 'is_default' => 'boolean'];
    }

    /** @return HasMany<BusinessCalendarHoliday, $this> */
    public function holidays(): HasMany
    {
        return $this->hasMany(BusinessCalendarHoliday::class, 'business_calendar_id')->orderBy('date');
    }
}
