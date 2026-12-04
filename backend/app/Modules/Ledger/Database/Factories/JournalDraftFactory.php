<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A manual journal draft of Nu. 1,000 dated 15 January 2027, with no lines, still a draft (tests only).
 *
 * @extends Factory<JournalDraft>
 */
class JournalDraftFactory extends Factory
{
    protected $model = JournalDraft::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'entry_date' => '2027-01-15',
            'description' => 'A manual journal',
            'total_amount' => Money::ngultrum(1_000),
            'status' => JournalDraftStatus::Draft,
        ];
    }
}
