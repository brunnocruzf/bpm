<?php

namespace App\Runtime;

use App\Models\BusinessCalendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class BusinessTimeCalculator
{
    public function dueAt(CarbonInterface $start, int $value, string $unit, BusinessCalendar $calendar): CarbonImmutable
    {
        $cursor = CarbonImmutable::instance($start)->setTimezone($calendar->timezone);
        if ($unit === 'business_days') {
            $remainingDays = $value;
            for ($i = 0; $i < 3660 && $remainingDays > 0; $i++) {
                $cursor = $cursor->addDay();
                if ($this->isWorkingDay($cursor, $calendar)) {
                    $remainingDays--;
                }
            }

            return $this->nextOpenTime($cursor, $calendar)->utc();
        }

        $seconds = $value * 3600;
        for ($i = 0; $i < 36600 && $seconds > 0; $i++) {
            if (! $this->isWorkingDay($cursor, $calendar)) {
                $cursor = $cursor->startOfDay()->addDay();

                continue;
            }
            foreach ($this->windows($calendar) as $window) {
                $opens = $cursor->startOfDay()->setTimeFromTimeString($window['start']);
                $closes = $cursor->startOfDay()->setTimeFromTimeString($window['end']);
                if ($cursor->greaterThanOrEqualTo($closes)) {
                    continue;
                }
                if ($cursor->lessThan($opens)) {
                    $cursor = $opens;
                }
                $available = (int) $cursor->diffInSeconds($closes, false);
                if ($available <= 0) {
                    continue;
                }
                if ($seconds <= $available) {
                    return $cursor->addSeconds($seconds)->utc();
                }
                $seconds -= $available;
                $cursor = $closes;
            }
            $cursor = $cursor->startOfDay()->addDay();
        }

        return $cursor->utc();
    }

    private function nextOpenTime(CarbonImmutable $cursor, BusinessCalendar $calendar): CarbonImmutable
    {
        for ($i = 0; $i < 3660; $i++) {
            if ($this->isWorkingDay($cursor, $calendar)) {
                foreach ($this->windows($calendar) as $window) {
                    $opens = $cursor->startOfDay()->setTimeFromTimeString($window['start']);
                    $closes = $cursor->startOfDay()->setTimeFromTimeString($window['end']);
                    if ($cursor->lessThan($opens)) {
                        return $opens;
                    }
                    if ($cursor->lessThan($closes)) {
                        return $cursor;
                    }
                }
            }
            $cursor = $cursor->startOfDay()->addDay();
        }

        return $cursor;
    }

    private function isWorkingDay(CarbonImmutable $date, BusinessCalendar $calendar): bool
    {
        if (! in_array($date->isoWeekday(), array_map('intval', $calendar->weekdays ?? []), true)) {
            return false;
        }
        $dateKey = $date->format('Y-m-d');
        $monthDay = $date->format('m-d');

        return ! $calendar->holidays->contains(fn ($holiday) => $holiday->kind === 'fixed'
            ? $holiday->date->format('Y-m-d') === $dateKey
            : $holiday->date->format('m-d') === $monthDay);
    }

    /** @return array<int,array{start:string,end:string}> */
    private function windows(BusinessCalendar $calendar): array
    {
        $windows = $calendar->getAttribute('windows');

        return is_array($windows) ? $windows : [];
    }
}
