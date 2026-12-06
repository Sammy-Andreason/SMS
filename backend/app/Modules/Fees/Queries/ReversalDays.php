<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Ledger\Contracts\SourceJournals;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The day the books date each void of a source (a payment's, a paid refund's: their `voided` reversal journal, the
 * original's day while its month was open, else the day voided; SourceJournals::journals), the one statement of it
 * for the statement and the reports (C14 simplify #2). Where the books give no reversal day, the school's day of the
 * void is used and $warning logged (C12 review M10).
 */
final class ReversalDays
{
    public const string WARNING = 'A fee report found no reversal journal for a void; it is dated the day voided.';

    /**
     * @param  array<string, CarbonImmutable>  $voidedAt  source id => when it was voided
     * @return array<string, CarbonImmutable> source id => the reversal's day (a calendar day)
     */
    public static function of(string $sourceType, array $voidedAt, string $warning = self::WARNING): array
    {
        if ($voidedAt === []) {
            return [];
        }
        $clock = app(SchoolClock::class);
        $dates = app(SourceJournals::class)->journals($sourceType, array_map(strval(...), array_keys($voidedAt)), 'voided');

        $days = [];
        foreach ($voidedAt as $id => $at) {
            $day = ($dates[$id] ?? null)?->entryDate;
            if ($day === null) {
                Log::warning($warning, ['source_type' => $sourceType, 'source_id' => $id]);
                $day = $clock->local($at);
            }
            $days[$id] = CarbonImmutable::parse($day->toDateString());
        }

        return $days;
    }
}
