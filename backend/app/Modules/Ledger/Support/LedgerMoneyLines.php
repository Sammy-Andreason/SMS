<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Queries\MoneyLineReads;
use App\Platform\Database\IdChunks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

/** MoneyLines from the journals (Queries\MoneyLineReads). */
final readonly class LedgerMoneyLines implements MoneyLines
{
    public function on(string $accountId, ?CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = Str::isUuid($accountId) ? MoneyLineReads::on($accountId, $from, $to) : [];
        // Asked only when nothing came back: lines can be read only on a money account.
        if ($lines === [] && (! Str::isUuid($accountId) || ! MoneyLineReads::isMoneyAccount($accountId))) {
            throw new LogicException('Money lines are read on a money account only.');
        }

        return $lines;
    }

    public function byIds(array $lineIds): array
    {
        $lines = [];
        foreach (IdChunks::of(array_values(array_filter($lineIds, Str::isUuid(...)))) as $chunk) {
            foreach (MoneyLineReads::byIds($chunk) as $line) {
                $lines[$line->id] = $line;
            }
        }

        return $lines;
    }
}
