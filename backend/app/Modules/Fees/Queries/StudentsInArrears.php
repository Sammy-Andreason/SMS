<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\RefundStatus;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\Fees\Support\ReminderSettings;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The students in arrears for the overdue reminders (design 9.2, D30; C13), read when asked, so a payment recorded
 * that morning is seen: each with what is overdue and the oldest overdue charge's due day, which the steps count
 * from.
 *
 * Overdue is fee status's rule (C12 carry; ChargeStatus, and Outstanding::overdue(), the one SQL of it, with the same
 * grace days): owed above nothing on a charge whose due day plus the grace days is before today, owed being
 * Outstanding::owed()'s one statement. Unlike fee status, four things are left out:
 *
 * - a charge with a cancellation or write-off request waiting for the principal (design 9.2, plan N3: it may not be
 *   owed at all);
 * - unless the school asked for them (`fees.opening_arrears_reminders`, D53), an opening balance's charge (C15);
 * - a student waiting to be settled (NeedsAttention::awaitingSettlement(): a leaver to settle, or months away to
 *   settle; review I2, ruled on the owner's behalf), whose charges the settlement will cancel in part. Once settled,
 *   what is still owed for the months attended is reminded;
 * - a student with payment proof waiting for accounts (a waiting claim; Phase F review I1, P104): the family has paid,
 *   by their word, and is not told to pay until accounts reject the proof. False proof pauses the reminders only until
 *   then. No reminder row is written, so the step is owed again on the first run after the claim is checked.
 *
 * What is left is net of the advance the student may still use (review I1): a student it covers is not in arrears.
 *
 * RemindersTest pins the rule against ChargeStatus.
 */
final class StudentsInArrears
{
    /**
     * In student id order; with $studentIds, only theirs.
     *
     * @param  list<string>|null  $studentIds
     * @return array<string, array{amount: Money, since: CarbonImmutable}> student id => what is overdue, and since when
     */
    public static function on(CarbonImmutable $today, ?array $studentIds = null): array
    {
        return array_map(fn (array $row): array => ['amount' => $row['amount'], 'since' => $row['since']], self::withReminders($today, $studentIds));
    }

    /**
     * on(), each with what its reminders so far say (the sender's and the preview's one read, review M7: the reminders
     * are read only for these students, by the unique index): the day of the last reminder that took a step for
     * this oldest due day, the day of the last reminder that told the family (an SMS sent, or a notice by the app:
     * ReminderOutcome::told()) for any charge, and whether a reminder was written today.
     * $waiting is who waits to be settled (NeedsAttention::awaitingSettlement()), when the caller read it already: a
     * run reads it once and passes it to each student's re-read (C13 review N2); null reads it here.
     *
     * @param  list<string>|null  $studentIds
     * @param  list<string>|null  $waiting
     * @return array<string, array{amount: Money, since: CarbonImmutable, lastTaken: CarbonImmutable|null, lastSent: CarbonImmutable|null, doneToday: bool}>
     */
    public static function withReminders(CarbonImmutable $today, ?array $studentIds = null, ?array $waiting = null): array
    {
        [$takingIn, $taking] = self::outcomesIn(ReminderOutcome::taking());
        [$toldIn, $told] = self::outcomesIn(ReminderOutcome::told());
        $day = $today->toDateString();

        $rows = DB::query()->fromSub(self::arrears($today, $studentIds), 'a')
            ->selectRaw('a.student_id, a.amount, a.since')
            ->selectRaw("(select max(r.reminder_date)::text from fee_reminders r where r.student_id = a.student_id and r.oldest_due_on = a.since::date and r.outcome in ({$takingIn})) as last_taken", $taking)
            ->selectRaw("(select max(r.reminder_date)::text from fee_reminders r where r.student_id = a.student_id and r.outcome in ({$toldIn})) as last_sent", $told)
            ->selectRaw('exists (select 1 from fee_reminders r where r.student_id = a.student_id and r.reminder_date = ?) as done_today', [$day])
            ->whereNotExists(fn (QueryBuilder $claim) => $claim->selectRaw('1')->from('fee_payment_claims')
                ->whereColumn('fee_payment_claims.student_id', 'a.student_id')
                ->where('fee_payment_claims.status', ClaimStatus::Waiting->value))
            ->orderBy('a.student_id')->get();

        $waiting = $rows->isEmpty() ? [] : array_flip($waiting ?? NeedsAttention::awaitingSettlement($studentIds));
        $arrears = [];
        foreach ($rows as $row) {
            /** @var object{student_id: string, amount: int|string, since: string, last_taken: string|null, last_sent: string|null, done_today: bool} $row */
            if (isset($waiting[$row->student_id])) {
                continue;
            }
            // The cast is for the type alone: the bigint column is read as an int already.
            $arrears[$row->student_id] = [
                'amount' => Money::chhetrum((int) $row->amount), // @pest-mutate-ignore: RemoveIntegerCast
                'since' => CarbonImmutable::parse($row->since),
                'lastTaken' => $row->last_taken === null ? null : CarbonImmutable::parse($row->last_taken),
                'lastSent' => $row->last_sent === null ? null : CarbonImmutable::parse($row->last_sent),
                'doneToday' => $row->done_today,
            ];
        }

        return $arrears;
    }

    /**
     * The placeholders of an `in (...)` of $outcomes (one or more), and the outcomes to bind (the query binds an enum
     * by its value).
     *
     * @param  list<ReminderOutcome>  $outcomes
     * @return array{literal-string, list<ReminderOutcome>}
     */
    private static function outcomesIn(array $outcomes): array
    {
        return [str_repeat('?, ', count($outcomes) - 1).'?', $outcomes];
    }

    /**
     * What each student owes overdue, and since when (`student_id`, `amount`, `since`), the exclusions applied but
     * those waiting to be settled: less the advance the student may still use (Outstanding::advanceByStudent() with
     * RefundStatus::holding(), so money asked back is not counted), a student it covers left out (phase C review I1:
     * a family is never texted for money the school holds; the advance itself is applied only by a clerk or the next
     * dues run). Since is the oldest overdue charge's due day all the same.
     *
     * @param  list<string>|null  $studentIds
     */
    private static function arrears(CarbonImmutable $today, ?array $studentIds): QueryBuilder
    {
        $opening = app(ReminderSettings::class)->openingArrears();
        [$overdue, $bindings] = Outstanding::overdue('fee_charges', app(Settings::class)->int('fees.grace_days'), $today);

        $charges = Outstanding::owed($studentIds)->addSelect('fee_charges.student_id', 'fee_charges.due_on')
            ->when($studentIds !== null, fn ($rows) => $rows->whereIn('fee_charges.student_id', $studentIds ?? []))
            ->whereRaw($overdue, $bindings)
            ->whereNotExists(fn (QueryBuilder $request) => $request->selectRaw('1')->from('fee_adjustment_requests')
                ->whereColumn('fee_adjustment_requests.fee_charge_id', 'fee_charges.id')
                ->where('fee_adjustment_requests.status', AdjustmentRequestStatus::Submitted->value))
            ->when(! $opening, fn ($rows) => $rows->where('fee_charges.source', '!=', ChargeSource::Opening->value));

        $overdueOf = DB::query()->fromSub($charges, 'o')->where('owed', '>', 0)
            ->selectRaw('student_id, sum(owed)::bigint as amount, min(due_on)::text as since')
            ->groupBy('student_id');
        $usable = Outstanding::advanceByStudent(RefundStatus::holding())
            ->when($studentIds !== null, fn ($lines) => $lines->whereIn('fee_payment_lines.student_id', $studentIds ?? []));

        return DB::query()->fromSub($overdueOf, 'g')->leftJoinSub($usable, 'v', 'v.student_id', '=', 'g.student_id')
            ->selectRaw('g.student_id, (g.amount - coalesce(v.amount, 0))::bigint as amount, g.since')
            ->whereRaw('g.amount - coalesce(v.amount, 0) > 0');
    }
}
