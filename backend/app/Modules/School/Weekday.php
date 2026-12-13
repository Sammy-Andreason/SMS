<?php

declare(strict_types=1);

namespace App\Modules\School;

use Carbon\CarbonInterface;

/**
 * A day of the week, Monday first. The school's teaching days are a list of these (the `school.weekdays` setting,
 * one for students and staff). At the module root: any module that declares `school` may read it.
 */
enum Weekday: string
{
    case Mon = 'mon';
    case Tue = 'tue';
    case Wed = 'wed';
    case Thu = 'thu';
    case Fri = 'fri';
    case Sat = 'sat';
    case Sun = 'sun';

    /** The weekday $date falls on. */
    public static function of(CarbonInterface $date): self
    {
        return self::cases()[$date->dayOfWeekIso - 1];
    }
}
