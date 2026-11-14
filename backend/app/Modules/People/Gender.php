<?php

declare(strict_types=1);

namespace App\Modules\People;

enum Gender: string
{
    case Male = 'male';
    case Female = 'female';
    case Other = 'other';

    public function label(): string
    {
        return __('people.students.gender.'.$this->value);
    }
}
