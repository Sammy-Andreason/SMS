<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * The undertaking's enrolment period (design 3.5, D7): what the office agreed the student is billed for. The months
 * themselves are the fee enrolment's billing_from to billing_to; the kind names them. A term-only student is charged
 * only for that term's months, at the monthly price. not_billed keeps the fee enrolment (for locking and opening
 * arrears, R5) but generation charges it nothing.
 */
enum PeriodKind: string
{
    case FullYear = 'full_year';
    case FirstTerm = 'first_term';
    case SecondTerm = 'second_term';
    case Custom = 'custom';
    case NotBilled = 'not_billed';
}
