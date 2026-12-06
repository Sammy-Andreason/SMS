<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Banking\Calculation\LineHash;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Parsers\ParsedStatement;
use App\Modules\Banking\Queries\StatementLines;

/**
 * A statement's lines against what the bank account already holds (ImportStatement): each line's hash
 * (Calculation\LineHash), the hashes already imported, and how many of the rest are dated inside a period an earlier
 * statement of the account covers (review I2: a line that looks new there may be one already imported, read
 * differently because the format or the bank's text changed). Read when made; under the bank's details row lock
 * when the import writes.
 */
final readonly class ReadLines
{
    /** @var list<string> */
    public array $hashes;

    /** @var array<string, true> */
    public array $known;

    /** @var list<array{string, string}> each earlier statement's first and last day, Y-m-d */
    private array $periods;

    public function __construct(private ParsedStatement $statement, BankAccount $bank)
    {
        $this->hashes = LineHash::all($statement->lines);
        $this->known = StatementLines::known($bank->id, $this->hashes);
        $this->periods = array_values(BankStatement::query()->where('bank_account_id', $bank->id)->get(['period_from', 'period_to'])
            ->map(fn (BankStatement $s): array => [$s->period_from->toDateString(), $s->period_to->toDateString()])->all());
    }

    /** How many new lines are dated inside a period an earlier statement already covers. */
    public function overlap(): int
    {
        $count = 0;
        foreach ($this->statement->lines as $i => $line) {
            if (isset($this->known[$this->hashes[$i]])) {
                continue;
            }
            $day = $line->date->toDateString();
            foreach ($this->periods as [$from, $to]) {
                if ($day >= $from && $day <= $to) {
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }
}
