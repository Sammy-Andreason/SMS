<?php

declare(strict_types=1);

namespace App\Modules\Fees;

use App\Platform\Settings\Settings;

/**
 * How far a student who leaves is charged (pilot plan F3.1; spec 7; setting `fees.leaver.charged_through`): through
 * the month they leave (D22, the default), or through the last month of the half-year they leave in (R34, R35). The
 * half-years are the year's half-yearly calendar rows; a leaving day none holds is charged by the month rule.
 */
enum LeaverChargedThrough: string
{
    public const string SETTING = 'fees.leaver.charged_through';

    case Month = 'month';
    case HalfYear = 'half_year';

    /** The school's rule, as its setting holds it now. */
    public static function current(): self
    {
        return self::from(app(Settings::class)->string(self::SETTING));
    }
}
