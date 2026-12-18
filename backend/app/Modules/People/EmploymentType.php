<?php

declare(strict_types=1);

namespace App\Modules\People;

/** How a staff member is employed (ruling T6): optional, as staff saved before Stage 2 have none. */
enum EmploymentType: string
{
    case Permanent = 'permanent';
    case Contract = 'contract';
    case PartTime = 'part_time';
    case Visiting = 'visiting';

    public function label(): string
    {
        return __('people.staff.employment_type.'.$this->value);
    }

    /**
     * Every case, labelled, as a form's select offers them.
     *
     * @return array<string, string> value => label
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $type) {
            $options[$type->value] = $type->label();
        }

        return $options;
    }
}
