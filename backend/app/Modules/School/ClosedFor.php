<?php

declare(strict_types=1);

namespace App\Modules\School;

/**
 * Who a school closure is for (staff working calendar, design 2026-12-18): everyone is off (a public holiday), or
 * students only (a break, exam marking days: staff who work during student breaks still come in). Either way it is no
 * school day. At the module root: any module that declares `school` may read it.
 */
enum ClosedFor: string
{
    case Everyone = 'everyone';
    case Students = 'students';
}
