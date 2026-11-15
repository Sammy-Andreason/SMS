<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * How a fee head is charged (design 3.2): `plan` is priced per month and billed by the student's plan (tuition,
 * hostel, mess); `once_per_year` once an academic year, with the first instalment (development); `once_on_admission`
 * once in a student's life at the school, on the first enrolment (admission, D10); `ad_hoc` never generated, added
 * by hand or by another module (enrichment, miscellaneous, the opening balance).
 */
enum FeeBasis: string
{
    case Plan = 'plan';
    case OncePerYear = 'once_per_year';
    case OnceOnAdmission = 'once_on_admission';
    case AdHoc = 'ad_hoc';
}
