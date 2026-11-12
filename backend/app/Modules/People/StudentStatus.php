<?php

declare(strict_types=1);

namespace App\Modules\People;

enum StudentStatus: string
{
    case Active = 'active';
    case Left = 'left';
}
