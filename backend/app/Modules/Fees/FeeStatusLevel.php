<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * A level of fee status (design 7.1; simplify C12 #12): the whole school (a row per class), a class (a row per
 * section), a section (a row per student). What each row names, and how the level is labelled.
 */
enum FeeStatusLevel: string
{
    case School = 'school';
    case SchoolClass = 'class';
    case Section = 'section';

    public function label(): string
    {
        return match ($this) {
            self::School => (string) __('fees.status.level.school'),
            self::SchoolClass => (string) __('fees.status.level.class'),
            self::Section => (string) __('fees.status.level.section'),
        };
    }

    /** The heading of the column that names each row. */
    public function nameColumn(): string
    {
        return match ($this) {
            self::School => (string) __('fees.status.column.class'),
            self::SchoolClass => (string) __('fees.status.column.section'),
            self::Section => (string) __('fees.status.column.student'),
        };
    }
}
