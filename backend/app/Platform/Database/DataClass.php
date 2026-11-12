<?php

declare(strict_types=1);

namespace App\Platform\Database;

enum DataClass: string
{
    case Fact = 'fact';
    case Master = 'master';
    case Config = 'config';
    case Draft = 'draft';
}
