<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A debit of Nu. 1 on a new postable account, in a new factory journal (tests only). Each line made takes the next
 * line number, so two lines of one journal never clash.
 *
 * @extends Factory<JournalLine>
 */
class JournalLineFactory extends Factory
{
    protected $model = JournalLine::class;

    private static int $nextLineNo = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journal_id' => Journal::factory(),
            'line_no' => self::$nextLineNo++,
            'account_id' => LedgerAccount::factory(),
            'debit_amount' => Money::chhetrum(100),
            'credit_amount' => Money::zero(),
            'party_kind' => null,
            'party_id' => null,
            'memo' => null,
        ];
    }
}
