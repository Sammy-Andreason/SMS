<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/** The shapes of AccountFilter: which live postable accounts it lets through. */
enum AccountFilterKind
{
    case Any;
    case Type;
    case Purchase;
    case Counter;
}
