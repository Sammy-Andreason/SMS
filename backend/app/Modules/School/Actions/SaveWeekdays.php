<?php

declare(strict_types=1);

namespace App\Modules\School\Actions;

use App\Modules\School\Weekday;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;

/**
 * Saves the days of the week the school teaches (the `school.weekdays` setting; one list for students and staff).
 * Needs the setting's permission, school.calendar.manage, asked first so a refused caller learns nothing of its
 * input. Refused on `weekdays`: none ticked (weekdays_required), or a value that is not a Weekday or is given twice
 * (weekdays_invalid). Stored in week order, Monday first. Audited through the settings.
 */
final readonly class SaveWeekdays
{
    public const string SETTING = 'school.weekdays';

    public function __construct(private SaveSetting $save) {}

    /**
     * @param  list<string>  $days
     */
    public function handle(array $days): void
    {
        $this->save->authorize([self::SETTING]);

        if ($days === []) {
            throw new FieldError('weekdays', 'school.calendar.weekdays_required');
        }

        $known = array_column(Weekday::cases(), 'value');
        if (array_diff($days, $known) !== [] || count(array_unique($days)) !== count($days)) {
            throw new FieldError('weekdays', 'school.calendar.weekdays_invalid');
        }

        $this->save->handle(self::SETTING, array_values(array_intersect($known, $days)));
    }
}
