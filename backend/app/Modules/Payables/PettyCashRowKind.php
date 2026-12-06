<?php

declare(strict_types=1);

namespace App\Modules\Payables;

/** What a row of a petty cash float's book is (Queries\PettyCashBookRow). */
enum PettyCashRowKind: string
{
    /** A voucher: its amount out of the float, on its entry date. */
    case Voucher = 'voucher';

    /** A voucher's void: its amount back, on its reversal's date. */
    case Void = 'void';

    /** What moved the float on a day besides its vouchers and voids: a top-up, a journal, the opening figures. */
    case Other = 'other';
}
