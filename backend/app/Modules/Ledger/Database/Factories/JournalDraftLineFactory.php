<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A debit of Nu. 1 on a new postable account, as line 1 of a new draft (tests only; give line_no for a second line).
 *
 * @extends Factory<JournalDraftLine>
 */
class JournalDraftLineFactory extends Factory
{
    protected $model = JournalDraftLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journal_draft_id' => JournalDraft::factory(),
            'line_no' => 1,
            'account_id' => LedgerAccount::factory(),
            'debit_amount' => Money::chhetrum(100),
            'credit_amount' => Money::zero(),
            'party_kind' => null,
            'party_id' => null,
            'memo' => null,
        ];
    }
}
