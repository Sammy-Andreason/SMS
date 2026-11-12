<?php

declare(strict_types=1);

namespace App\Platform\Identity;

enum IdentifierType: string
{
    case Email = 'email';
    case Phone = 'phone';
}
