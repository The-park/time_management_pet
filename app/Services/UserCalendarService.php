<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Normalizes the application's legacy wall-time timestamps for calendar math.
 * TimeBlock dates are stored as user-local wall time in UTC-looking columns;
 * these values are calendar labels, not instants to convert a second time.
 */
class UserCalendarService
{
    public function now(User $user, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $timezone = $user->timezone ?: config('app.timezone', 'UTC');
        $zoned = ($now ?? CarbonImmutable::now($timezone))->setTimezone($timezone);

        return CarbonImmutable::createFromFormat(
            'Y-m-d H:i:s.u',
            $zoned->format('Y-m-d H:i:s.u'),
            'UTC',
        );
    }

    public function day(string $date, bool $endOfDay = false): CarbonImmutable
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->startOfDay();
        return $endOfDay ? $day->endOfDay() : $day;
    }
}
