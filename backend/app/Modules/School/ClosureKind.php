<?php

declare(strict_types=1);

namespace App\Modules\School;

/**
 * What a school closure is: a holiday (usually one day) or a break (several). Both close the school alike; the kind
 * is how the calendar names it. At the module root: any module that declares `school` may read it.
 */
enum ClosureKind: string
{
    case Holiday = 'holiday';
    case Break = 'break';
}
