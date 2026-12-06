<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\PettyCashRowKind;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One row of a petty cash float's book (PettyCashReads::book()): what it is, its day, its voucher (none for other
 * entries), what it changed the float by (signed: a voucher is negative) and the float's balance after it.
 */
final readonly class PettyCashBookRow
{
    public function __construct(
        public PettyCashRowKind $kind,
        public CarbonImmutable $date,
        public ?PettyCashVoucher $voucher,
        public Money $change,
        public Money $balance,
    ) {}
}
