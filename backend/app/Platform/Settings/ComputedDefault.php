<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Tenancy\Models\School;

/** A setting default worked out from the school when read; a manifest names one as its `default`. */
enum ComputedDefault: string
{
    /** The first 20 characters of the school's name (the receipt's short name, D29). */
    case SchoolShortName = 'school_short_name';

    public function valueFor(School $school): string
    {
        return match ($this) {
            self::SchoolShortName => mb_substr($school->name, 0, 20),
        };
    }
}
