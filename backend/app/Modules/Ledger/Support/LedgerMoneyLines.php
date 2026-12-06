<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Queries\MoneyLineReads;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

/** MoneyLines from the journals (Queries\MoneyLineReads). */
final readonly class LedgerMoneyLines implements MoneyLines
{
    public function on(string $accountId, ?CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (! Str::isUuid($accountId) || ! MoneyLineReads::isMoneyAccount($accountId)) {
            throw new LogicException('Money lines are read on a money account only.');
        }

        return MoneyLineReads::on($accountId, $from, $to);
    }

    public function byIds(array $lineIds): array
    {
        $ids = array_values(array_unique(array_filter($lineIds, Str::isUuid(...))));
        $lines = [];
        foreach ($ids === [] ? [] : MoneyLineReads::byIds($ids) as $line) {
            $lines[$line->id] = $line;
        }

        return $lines;
    }
}
