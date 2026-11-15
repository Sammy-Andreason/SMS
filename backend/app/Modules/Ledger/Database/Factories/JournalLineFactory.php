<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

/**
 * A debit of Nu. 1 on a new postable account, in a new factory journal, numbered after its journal's last line
 * (tests only): after the larger of the last one stored and the last one this factory handed out, so a batch made
 * at once (count(2), whose lines are all numbered before any is saved) never clashes.
 *
 * @extends Factory<JournalLine>
 */
class JournalLineFactory extends Factory
{
    protected $model = JournalLine::class;

    /** @var array<string, int> journal id => the last line number handed out for it */
    private static array $lastLineNo = [];

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journal_id' => Journal::factory(),
            'line_no' => fn (array $attributes): int => self::nextLineNo($attributes['journal_id']),
            'account_id' => LedgerAccount::factory(),
            'debit_amount' => Money::chhetrum(100),
            'credit_amount' => Money::zero(),
            'party_kind' => null,
            'party_id' => null,
            'memo' => null,
        ];
    }

    private static function nextLineNo(mixed $journalId): int
    {
        $key = is_string($journalId) ? $journalId : throw new LogicException('A line names its journal by id.');
        $stored = JournalLine::query()->where('journal_id', $key)->max('line_no');

        return self::$lastLineNo[$key] = max(is_numeric($stored) ? (int) $stored : 0, self::$lastLineNo[$key] ?? 0) + 1;
    }
}
