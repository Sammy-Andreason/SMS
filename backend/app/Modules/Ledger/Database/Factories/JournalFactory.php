<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A journal of Nu. 1 with no lines, on the first day of a new factory period (or of forPeriod()'s), of that period's
 * year (tests only: code posts through the Poster). Its deferred balance check refuses it at commit until two lines
 * that add up are written; tests that keep it never commit.
 *
 * @extends Factory<Journal>
 */
class JournalFactory extends Factory
{
    protected $model = Journal::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journal_no' => 'JV-T-'.Str::upper(Str::random(10)),
            'fiscal_period_id' => FiscalPeriod::factory(),
            'fiscal_year_id' => fn (array $attributes): string => self::period($attributes['fiscal_period_id'])->fiscal_year_id,
            'entry_date' => fn (array $attributes): string => self::period($attributes['fiscal_period_id'])->starts_on->toDateString(),
            'kind' => JournalKind::Normal,
            'description' => 'A factory journal',
            'source_type' => 'tests.factory',
            'source_id' => (string) Str::uuid7(),
            'source_event' => 'recorded',
            'reverses_journal_id' => null,
            'total_amount' => Money::chhetrum(100),
            'posted_at' => now(),
            'posted_by_user_id' => null,
            'payload_hash' => hash('sha256', Str::random(16)),
        ];
    }

    /** In $period, of its year, dated its first day. */
    public function forPeriod(FiscalPeriod $period): static
    {
        return $this->state([
            'fiscal_period_id' => $period->id,
            'fiscal_year_id' => $period->fiscal_year_id,
            'entry_date' => $period->starts_on->toDateString(),
        ]);
    }

    private static function period(mixed $id): FiscalPeriod
    {
        return FiscalPeriod::query()->whereKey($id)->firstOrFail();
    }
}
