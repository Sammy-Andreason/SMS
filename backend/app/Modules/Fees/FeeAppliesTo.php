<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Who a fee head is charged to (design 3.2): every enrolment, or only those the office assigns it to (`selected`:
 * hostel and mess for boarders, D9; no boarder flag on the student).
 */
enum FeeAppliesTo: string
{
    case All = 'all';
    case Selected = 'selected';
}
