<?php

declare(strict_types=1);

namespace App\Platform\Numbering;

use App\Platform\Database\Transactions;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Gapless document numbers per school, per counter (`fees.receipt`) and per scope (the financial year), D28.
 *
 * next() runs in the transaction that saves the document, so the number and the document commit together: a rollback
 * gives the number back. The counter row stays locked until that transaction ends, so callers of one counter queue
 * behind each other; take the number last, just before the document's insert (the fees design's §5.5 lock order).
 */
final readonly class Numbering
{
    /**
     * One statement: the first use creates the counter having handed out 1; any later one (or a caller that lost the
     * race to create it, once the winner commits) locks the row and takes its next value.
     *
     * @internal public for the concurrency test, whose second process runs this very statement
     */
    public const string NEXT = <<<'SQL'
        insert into document_counters as c (id, school_id, counter_key, scope, next_value, created_at, updated_at)
        values (?, ?, ?, ?, 2, now(), now())
        on conflict (school_id, counter_key, scope)
        do update set next_value = c.next_value + 1, updated_at = now()
        returning next_value - 1
        SQL;

    public function __construct(private CurrentSchool $school, private Settings $settings) {}

    public function next(string $counterKey, string $scope): int
    {
        if ($counterKey === '' || $scope === '') {
            throw new LogicException('Numbering::next() needs a counter key and a scope.');
        }

        Transactions::requireTransaction("Numbering::next() for [{$counterKey}]");

        $number = DB::scalar(self::NEXT, [(string) Str::uuid7(), $this->school->require()->id, $counterKey, $scope]);

        return is_int($number) ? $number : throw new LogicException("The counter [{$counterKey}] for [{$scope}] gave no number.");
    }

    /**
     * next() for $counterKey in $scope (a financial year's name), formatted with the pattern held in the setting
     * $formatSettingKey ({FY} is $scope): the one recipe of every numbered document (journals, receipts, vouchers).
     */
    public function formatted(string $counterKey, string $formatSettingKey, string $scope): DocumentNumber
    {
        $sequence = $this->next($counterKey, $scope);

        return new DocumentNumber($sequence, NumberFormat::apply($this->settings->string($formatSettingKey), $sequence, ['FY' => $scope]));
    }

    /**
     * How many numbers $counterKey has handed out in $scope (a financial year): its last number, nothing when none.
     * A plain read, no lock: what a register proves itself whole against (C14), since a number is never given twice
     * and a rollback gives it back.
     */
    public function issued(string $counterKey, string $scope): int
    {
        $next = DB::table('document_counters')->where('counter_key', $counterKey)->where('scope', $scope)->value('next_value');

        return is_int($next) ? $next - 1 : 0;
    }

    /**
     * The scopes (financial years) $counterKey has handed out numbers in, in their order (a plain read).
     *
     * @return list<string>
     */
    public function scopes(string $counterKey): array
    {
        return array_values(array_filter(DB::table('document_counters')->where('counter_key', $counterKey)->orderBy('scope')->pluck('scope')->all(), is_string(...)));
    }
}
