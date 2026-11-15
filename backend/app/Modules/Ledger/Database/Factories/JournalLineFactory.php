<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A debit of Nu. 1 on a new postable account, in a new factory journal, numbered after its journal's last line
 * (tests only).
 *
 * @extends Factory<JournalLine>
 */
class JournalLineFactory extends Factory
{
    protected $model = JournalLine::class;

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
        $last = JournalLine::query()->where('journal_id', $journalId)->max('line_no');

        return (is_numeric($last) ? (int) $last : 0) + 1;
    }
}
