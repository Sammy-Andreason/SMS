<?php

declare(strict_types=1);

namespace App\Modules\Discipline;

/** How serious a discipline note is. A serious one is also told to the principals. */
enum Severity: string
{
    case Minor = 'minor';
    case Serious = 'serious';

    public function label(): string
    {
        return (string) __('discipline.severity.'.$this->value);
    }
}
