<?php

declare(strict_types=1);

namespace App\Modules\Leave;

/**
 * What a leave ledger line is (T18, T19): a year's grant (positive, from its opening); days taken by an approved
 * request (negative); days carried forward at a year's opening (negative in the closing year, positive in the new
 * one); an adjustment by hand with its note (either sign); days that lapse, at a year's opening or when a request held
 * back in a closed year is rejected or cancelled (negative).
 */
enum LedgerKind: string
{
    case Grant = 'grant';
    case Taken = 'taken';
    case CarryForward = 'carry_forward';
    case Adjust = 'adjust';
    case Lapse = 'lapse';
}
