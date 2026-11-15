<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use LogicException;

/**
 * A journal of Nu. 1 on the first day of a new factory period, of that period's year, with no lines (tests only:
 * code posts through the Poster). Its deferred balance check refuses it at commit until two lines that add up are
 * written; tests that keep it never commit.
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

    /** The period the journal is made in (its id, as the factory resolved it). */
    private static function period(mixed $id): FiscalPeriod
    {
        return FiscalPeriod::query()->whereKey(is_string($id) ? $id : throw new LogicException('A journal names its period by id.'))->firstOrFail();
    }
}
